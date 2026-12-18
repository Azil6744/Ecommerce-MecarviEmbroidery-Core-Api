<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LiveChatBan;
use App\Models\LiveChatConversation;
use App\Services\LiveChatRules;
use App\Services\LiveChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Website chat widget (public, no login). A browser can only read and write its own chat:
 * the first call returns a visitor_token that every later call must send back.
 *  - GET   /live-chat/settings
 *  - POST  /live-chat/visitor/conversations                       start / resume a chat (also the heartbeat)
 *  - GET   /live-chat/visitor/conversations/{publicId}?token=     messages + agent typing (polled)
 *  - POST  /live-chat/visitor/conversations/{publicId}/messages   send a message
 *  - PATCH /live-chat/visitor/conversations/{publicId}            name/email change, typing flag
 */
class LiveChatVisitorController extends Controller
{
    /** Widget settings + live state (mode, agents online). Internal alert/routing settings are not exposed. */
    public function settings(): JsonResponse
    {
        LiveChatRules::housekeep();

        return response()->json(['status' => 'success', 'data' => LiveChatRules::publicConfig()]);
    }

    /** Offline message form (shown when no agent is online / outside chat hours). Only the fields picked in Collect Information. */
    public function offline(Request $request): JsonResponse
    {
        if (LiveChatRules::mode() !== 'offline') {
            return response()->json(['status' => 'error', 'message' => 'Live chat is available right now. Please start a chat instead.'], 422);
        }
        $collect = (array) LiveChatRules::get('collectInformation');
        $rules = [];
        foreach (['name' => 'string|max:120', 'email' => 'email|max:190', 'phone' => 'string|max:60', 'subject' => 'string|max:190', 'message' => 'string|max:5000'] as $field => $rule) {
            if (! empty($collect[$field])) {
                $rules[$field] = ($field === 'phone' ? 'nullable|' : 'required|') . $rule;
            }
        }
        $data = $request->validate($rules, [
            'name.required' => 'Enter your name.', 'email.required' => 'Enter your email.', 'email.email' => 'Enter a valid email.',
            'subject.required' => 'Enter a subject.', 'message.required' => 'Enter your message.',
        ]);
        if (LiveChatBan::findFor($data['email'] ?? null, LiveChatService::visitorIp($request), null)) {
            return response()->json(['status' => 'error', 'banned' => true, 'message' => 'You can no longer send messages to support.'], 403);
        }

        $conv = new LiveChatConversation([
            'public_id' => 'cht-off-' . Str::lower(Str::random(12)),
            'visitor_token' => Str::random(48),
            'status' => 'waiting',
            'department' => 'Support',
            'is_offline' => true,
            'subject' => $data['subject'] ?? null,
        ]);
        $this->applyMeta($conv, ['visitorName' => $data['name'] ?? 'Website Visitor', 'visitorEmail' => $data['email'] ?? null, 'visitorPhone' => $data['phone'] ?? null]);
        $conv->ip_address = LiveChatService::visitorIp($request);
        $conv->user_agent = Str::limit((string) $request->header('X-Visitor-Agent', $request->userAgent()), 500, '');
        $conv->save();
        $text = trim(($conv->subject ? "Subject: {$conv->subject}\n" : '') . ($data['message'] ?? ''));
        LiveChatService::addMessage($conv, 'visitor', ['text' => $text !== '' ? $text : 'Offline message']);
        LiveChatService::addMessage($conv, 'system', ['text' => 'Offline message (left while no agent was online).', 'type' => 'system'], null, 'System');
        LiveChatRules::alert('offlineMessageAlert', $conv, 'New offline chat message', ($conv->visitor_name ?: 'A visitor') . ' left a message: ' . Str::limit($text, 160));

        return response()->json(['status' => 'success', 'message' => (string) LiveChatRules::get('offlineSuccessMessage')]);
    }

    /** Chat Rating: 1–5 stars after the chat ended. */
    public function rate(Request $request, string $publicId): JsonResponse
    {
        $conv = $this->owned($request, $publicId);
        if (! $conv) {
            return response()->json(['status' => 'error', 'message' => 'Chat not found.'], 404);
        }
        if (! LiveChatRules::on('chatRating')) {
            return response()->json(['status' => 'error', 'message' => 'Chat rating is turned off.'], 422);
        }
        if ($conv->status !== 'resolved') {
            return response()->json(['status' => 'error', 'message' => 'You can rate the chat after it ends.'], 422);
        }
        $data = $request->validate(['rating' => 'required|integer|min:1|max:5', 'comment' => 'nullable|string|max:1000']);
        $conv->forceFill(['rating' => $data['rating'], 'rating_comment' => $data['comment'] ?? null, 'rated_at' => now()])->save();
        LiveChatService::addMessage($conv, 'system', ['text' => "Customer rated this chat {$data['rating']}/5.", 'type' => 'system'], null, 'System');

        return $this->reply($conv);
    }

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'token' => 'nullable|string|max:80',
            'visitorName' => 'nullable|string|max:120',
            'visitorEmail' => 'nullable|email|max:190',
            'visitorPhone' => 'nullable|string|max:60',
            'visitorLocation' => 'nullable|string|max:190',
        ]);

        $conv = ! empty($data['id']) ? LiveChatConversation::where('public_id', $data['id'])->first() : null;
        if ($conv && ! hash_equals($conv->visitor_token, (string) ($data['token'] ?? ''))) {
            $conv = null;   // someone else's id (or a lost token): start a fresh chat
            $data['id'] = null;
        }

        if (! $conv) {
            $mode = LiveChatRules::mode();
            if (! in_array($mode, ['live', 'queue'], true)) {
                return response()->json(['status' => 'error', 'mode' => $mode, 'message' => 'Live chat is not available right now.'], 403);
            }
            // The customer's real name is always required, so support knows who is who.
            $name = trim((string) ($data['visitorName'] ?? ''));
            if ($name === '' || strcasecmp($name, 'Website Visitor') === 0) {
                return response()->json(['status' => 'error', 'needsName' => true, 'fields' => ['name' => true], 'message' => 'Please enter your name to start the chat.'], 422);
            }
            // Visitor Information: also ask the other fields picked in "Configure" before the chat starts.
            if (LiveChatRules::on('visitorInformation')) {
                $fields = (array) LiveChatRules::get('visitorFields');
                $name = trim((string) ($data['visitorName'] ?? ''));
                $email = trim((string) ($data['visitorEmail'] ?? ''));
                $phone = trim((string) ($data['visitorPhone'] ?? ''));
                $missing = (! empty($fields['name']) && ($name === '' || strcasecmp($name, 'Website Visitor') === 0))
                    || (! empty($fields['email']) && ($email === '' || $email === 'visitor@mecarvi.com'))
                    || (! empty($fields['phone']) && $phone === '');
                if ($missing) {
                    return response()->json(['status' => 'error', 'needsName' => true, 'fields' => $fields, 'message' => 'Please enter your details to start the chat.'], 422);
                }
            }
            $conv = new LiveChatConversation([
                'public_id' => $data['id'] ?? ('cht-vis-' . Str::lower(Str::random(12))),
                'visitor_token' => Str::random(48),
                'status' => 'waiting',
                'department' => 'Support',
            ]);
            if (LiveChatConversation::where('public_id', $conv->public_id)->exists()) {
                $conv->public_id = 'cht-vis-' . Str::lower(Str::random(12));
            }
        }

        $this->applyMeta($conv, $data);
        $conv->ip_address = LiveChatService::visitorIp($request);
        $conv->user_agent = Str::limit((string) $request->header('X-Visitor-Agent', $request->userAgent()), 500, '');
        $conv->last_seen_at = now();
        $isNew = ! $conv->exists;
        $conv->save();

        if ($isNew) {
            LiveChatService::addMessage($conv, 'bot', ['text' => (string) LiveChatRules::get('welcomeMessage')], null, (string) LiveChatRules::get('chatHeaderText'));
        }

        return $this->reply($conv, true);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $conv = $this->owned($request, $publicId);
        if (! $conv) {
            return response()->json(['status' => 'error', 'message' => 'Chat not found.'], 404);
        }
        LiveChatRules::housekeep();
        $conv->refresh();
        $conv->forceFill(['last_seen_at' => now()])->saveQuietly();
        if ($request->boolean('seen')) {
            // The chat window is open in the visitor's browser: support's messages have been seen.
            $conv->messages()->whereIn('sender', ['agent', 'bot'])->whereNull('read_at')->update(['read_at' => now()]);
        }

        return $this->reply($conv);
    }

    public function send(Request $request, string $publicId): JsonResponse
    {
        $conv = $this->owned($request, $publicId);
        if (! $conv) {
            return response()->json(['status' => 'error', 'message' => 'Chat not found.'], 404);
        }
        $request->validate(['message' => 'required|array', 'message.text' => 'nullable|string|max:5000', 'visitorMeta' => 'nullable|array']);

        if ($ban = LiveChatBan::findFor($conv->visitor_email, LiveChatService::visitorIp($request), $conv->visitor_token)) {
            return response()->json([
                'status' => 'error',
                'banned' => true,
                'message' => 'You can no longer send messages in this chat.' . ($ban->expires_at ? ' You can chat again after ' . $ban->expires_at->format('M j, Y g:i A') . '.' : ''),
            ], 403);
        }

        $this->applyMeta($conv, (array) $request->input('visitorMeta', []));
        $message = (array) $request->input('message');
        // Only the visitor writes through this route; automatic answers are made here from the saved Auto Replies.
        if (($message['sender'] ?? 'visitor') !== 'visitor') {
            return response()->json(['status' => 'error', 'message' => 'Not allowed.'], 403);
        }
        if ($error = LiveChatRules::uploadError($conv, $message)) {
            return response()->json(['status' => 'error', 'message' => $error], 422);
        }
        $firstMessage = ! $conv->messages()->where('sender', 'visitor')->exists();
        $conv->last_seen_at = now();
        $msg = LiveChatService::addMessage($conv, 'visitor', $message);
        $header = (string) LiveChatRules::get('chatHeaderText');

        if ($firstMessage) {
            // The chat "starts" with the customer's first message: greeting, assignment and the New Chat Alert.
            if (LiveChatRules::on('greetingMessage') && trim((string) LiveChatRules::get('greetingText')) !== '') {
                LiveChatService::addMessage($conv, 'bot', ['text' => trim((string) LiveChatRules::get('greetingText'))], null, $header);
            }
            LiveChatRules::autoAssign($conv);
            $conv->refresh();
            $assigned = $conv->agent_id ? \App\Models\User::query()->whereKey($conv->agent_id)->get() : null;
            LiveChatRules::alert('newChatAlert', $conv, 'New live chat', ($conv->visitor_name ?: 'A visitor') . ': ' . LiveChatService::preview($msg), $assigned);
        }
        if ($reply = LiveChatRules::autoReplyFor((string) ($message['text'] ?? ''))) {
            LiveChatService::addMessage($conv, 'bot', ['text' => $reply], null, $header);
        }

        return response()->json(['status' => 'success', 'data' => LiveChatService::message($msg)]);
    }

    public function update(Request $request, string $publicId): JsonResponse
    {
        $conv = $this->owned($request, $publicId);
        if (! $conv) {
            return response()->json(['status' => 'error', 'message' => 'Chat not found.'], 404);
        }
        $data = $request->validate([
            'visitorName' => 'nullable|string|max:120',
            'visitorEmail' => 'nullable|email|max:190',
            'typing' => 'nullable|boolean',
        ]);
        $this->applyMeta($conv, $data);
        if (array_key_exists('typing', $data)) {
            $conv->visitor_typing_at = $data['typing'] ? now() : null;
        }
        $conv->last_seen_at = now();
        $conv->save();

        return response()->json(['status' => 'success']);
    }

    private function owned(Request $request, string $publicId): ?LiveChatConversation
    {
        $token = (string) ($request->input('token') ?: $request->query('token') ?: $request->header('X-Chat-Token'));
        $conv = LiveChatConversation::where('public_id', $publicId)->first();

        return $conv && $token !== '' && hash_equals($conv->visitor_token, $token) ? $conv : null;
    }

    /** Name/email from the widget. Placeholder values ("Website Visitor", visitor@mecarvi.com) never overwrite real ones. */
    private function applyMeta(LiveChatConversation $conv, array $data): void
    {
        $name = trim((string) ($data['visitorName'] ?? ''));
        if ($name !== '' && strcasecmp($name, 'Website Visitor') !== 0) {
            $conv->visitor_name = $name;
        }
        $email = strtolower(trim((string) ($data['visitorEmail'] ?? '')));
        if ($email !== '' && $email !== 'visitor@mecarvi.com' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $conv->visitor_email = $email;
        }
        foreach (['visitorPhone' => 'visitor_phone', 'visitorLocation' => 'visitor_location'] as $in => $col) {
            $v = trim((string) ($data[$in] ?? ''));
            if ($v !== '' && ! $conv->{$col} && ! in_array($v, ['+1 (555) 019-2834', 'Website Online Visitor'], true)) {
                $conv->{$col} = $v;
            }
        }
        LiveChatService::linkUser($conv);
    }

    private function reply(LiveChatConversation $conv, bool $withToken = false): JsonResponse
    {
        $data = LiveChatService::forVisitor($conv->fresh());
        if ($withToken) {
            $data['token'] = $conv->visitor_token;
        }
        $data['banned'] = (bool) LiveChatBan::findFor($conv->visitor_email, $conv->ip_address, $conv->visitor_token);

        return response()->json(['status' => 'success', 'data' => $data]);
    }
}
