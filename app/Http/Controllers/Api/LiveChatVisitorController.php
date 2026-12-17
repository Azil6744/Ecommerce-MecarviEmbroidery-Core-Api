<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LiveChatBan;
use App\Models\LiveChatConversation;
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
    public function settings(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => LiveChatService::settings()]);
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
            $settings = LiveChatService::settings();
            LiveChatService::addMessage($conv, 'bot', ['text' => $settings['welcomeMessage'] ?? 'Hi there! 👋 How can we help you today?'], null, $settings['chatHeaderText'] ?? 'Mecarvi Support');
        }

        return $this->reply($conv, true);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $conv = $this->owned($request, $publicId);
        if (! $conv) {
            return response()->json(['status' => 'error', 'message' => 'Chat not found.'], 404);
        }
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
        // The widget's automatic answers come in as "agent"; they are stored as bot messages, never as a real agent.
        $sender = ($message['sender'] ?? 'visitor') === 'visitor' ? 'visitor' : 'bot';
        if ($sender === 'bot') {
            $message = ['text' => $message['text'] ?? '', 'id' => $message['id'] ?? null];
        }
        $conv->last_seen_at = now();
        $msg = LiveChatService::addMessage($conv, $sender, $message, null, $sender === 'bot' ? (LiveChatService::settings()['chatHeaderText'] ?? 'Mecarvi Support') : null);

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
        if ($name !== '' && ($name !== 'Website Visitor' || ! $conv->visitor_name)) {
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
