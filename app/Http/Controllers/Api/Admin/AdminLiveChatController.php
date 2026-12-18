<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LiveChatAgent;
use App\Models\LiveChatBan;
use App\Models\LiveChatConversation;
use App\Models\LiveChatNote;
use App\Models\LiveChatQuickReply;
use App\Models\LiveChatQuickReplyCategory;
use App\Models\LiveChatTranscript;
use App\Models\User;
use App\Services\AdminFormOptions;
use App\Services\LiveChatRules;
use App\Services\LiveChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Admin > Live Chat page and its popups (Ban User, Add Admin Note, Email Transcript, Manage Quick Replies,
 * Reassign / Transfer Chat, Edit Customer). Everything is stored in the live_chat_* tables.
 */
class AdminLiveChatController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Polled every few seconds by the admin Live Chat page: the viewer is an online agent, and the
        // settings rules run (end idle chats, reassign unanswered ones, daily summary).
        LiveChatRules::heartbeat($request->user());
        LiveChatRules::housekeep();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', 'all');
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        // A chat appears once the customer wrote in it. The automatic welcome message alone does not count:
        // before, every page visit made a "Website Visitor" chat stuck in Waiting.
        $base = LiveChatConversation::query()->whereNotNull('last_message_at')
            ->whereHas('messages', fn ($m) => $m->where('sender', 'visitor'));
        $stats = [
            'onlineNow' => (clone $base)->where('status', '!=', 'resolved')->where('last_seen_at', '>', now()->subSeconds(LiveChatConversation::ONLINE_SECONDS))->count(),
            'activeChats' => (clone $base)->where('status', 'active')->count(),
            'waiting' => (clone $base)->where('status', 'waiting')->count(),
            'resolved' => (clone $base)->where('status', 'resolved')->count(),
            'onlineAgents' => LiveChatRules::onlineAgents()->count(),
        ];

        $rows = (clone $base)
            ->when(in_array($status, LiveChatConversation::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search, $like) {
                $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
                $q->where(fn ($w) => $w->where('visitor_name', $like, $term)->orWhere('visitor_email', $like, $term)
                    ->orWhere('last_message', $like, $term)->orWhere('visitor_phone', $like, $term));
            })
            ->orderByDesc('last_message_at')->limit(300)->get();

        return response()->json(['success' => true, 'data' => [
            'stats' => $stats,
            'conversations' => $rows->map(fn ($c) => LiveChatService::summary($c))->values(),
        ]]);
    }

    public function show($id): JsonResponse
    {
        $c = $this->find($id);

        return response()->json(['success' => true, 'data' => $this->full($c)]);
    }

    public function read($id): JsonResponse
    {
        $c = $this->find($id);
        $c->messages()->where('sender', 'visitor')->whereNull('read_at')->update(['read_at' => now()]);
        $c->forceFill(['unread_count' => 0])->save();

        return response()->json(['success' => true]);
    }

    public function send(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $request->validate(['text' => 'nullable|string|max:5000', 'type' => 'nullable|string|max:20', 'imageUrl' => 'nullable|string', 'fileData' => 'nullable|array']);
        if (! trim((string) $request->input('text')) && ! $request->filled('imageUrl') && ! $request->filled('fileData')) {
            return response()->json(['success' => false, 'message' => 'Type a message first.'], 422);
        }
        $user = $request->user();
        $msg = LiveChatService::addMessage($c, 'agent', $request->only(['text', 'type', 'imageUrl', 'fileData', 'id']), $user);
        $c->messages()->where('sender', 'visitor')->whereNull('read_at')->update(['read_at' => now()]);
        $c->forceFill(['unread_count' => 0])->save();

        return response()->json(['success' => true, 'data' => LiveChatService::message($msg)]);
    }

    public function typing(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $c->forceFill(['agent_typing_at' => $request->boolean('typing') ? now() : null])->saveQuietly();

        return response()->json(['success' => true]);
    }

    public function end(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        if ($c->status === 'resolved') {
            return response()->json(['success' => false, 'message' => 'This chat has already ended.'], 422);
        }
        $name = $this->actor($request);
        $c->forceFill(['status' => 'resolved', 'ended_at' => now(), 'ended_by' => $name, 'unread_count' => 0, 'agent_typing_at' => null])->save();
        LiveChatService::addMessage($c, 'system', ['text' => "Chat ended by {$name}.", 'type' => 'system'], null, 'System');
        LiveChatRules::sendEndTranscripts($c->fresh());

        return response()->json(['success' => true, 'message' => 'Chat ended.', 'data' => $this->full($c->fresh())]);
    }

    /** Reassign (another agent) and Transfer Chat (department and/or agent). */
    public function assign(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $data = $request->validate([
            'agent_id' => 'nullable|integer',
            'department' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:1000',
        ]);
        $agent = ! empty($data['agent_id']) ? User::query()->find($data['agent_id']) : null;
        if (! empty($data['agent_id']) && ! $agent) {
            return response()->json(['success' => false, 'message' => 'That agent no longer exists.'], 422);
        }
        $department = trim((string) ($data['department'] ?? ''));
        if (! $agent && $department === '') {
            return response()->json(['success' => false, 'message' => 'Choose an agent or a department.'], 422);
        }

        $parts = [];
        if ($agent) {
            $c->agent_id = $agent->id;
            $c->agent_name = $agent->name;
            $c->assigned_at = now();
            $parts[] = $agent->name;
        }
        if ($department !== '') {
            $c->department = $department;
            $parts[] = "the {$department} department";
        }
        $c->save();
        $text = 'Chat transferred to ' . implode(' in ', $parts) . ' by ' . $this->actor($request) . '.';
        LiveChatService::addMessage($c, 'system', ['text' => $text, 'type' => 'system'], null, 'System');
        if (! empty($data['note'])) {
            $this->addNote($c, $request, 'Transfer', 'Normal', e($data['note']));
        }
        // Chat Transfer Alert: the new agent, or everyone who gets chat alerts when only the department changed.
        LiveChatRules::alert('chatTransferAlert', $c, 'Live chat transferred to you', $text, $agent ? collect([$agent]) : null);

        return response()->json(['success' => true, 'message' => $text, 'data' => $this->full($c->fresh())]);
    }

    public function updateCustomer(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'nullable|email|max:190',
            'phone' => 'nullable|string|max:60',
            'location' => 'nullable|string|max:190',
        ]);
        $c->fill([
            'visitor_name' => trim($data['name']),
            'visitor_email' => isset($data['email']) ? strtolower(trim($data['email'])) : null,
            'visitor_phone' => $data['phone'] ?? null,
            'visitor_location' => $data['location'] ?? null,
        ]);
        if ($c->isDirty('visitor_email')) {
            $c->user_id = null;
        }
        LiveChatService::linkUser($c);
        $c->save();

        return response()->json(['success' => true, 'message' => 'Customer details saved.', 'data' => $this->full($c->fresh())]);
    }

    public function storeNote(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $data = $request->validate([
            'note_type' => 'required|string|max:120',
            'priority' => 'required|string|max:60',
            'body' => 'required|string|max:20000',
        ], ['body.required' => 'Write the note first.']);
        $body = self::cleanHtml($data['body']);
        $plain = trim(html_entity_decode(strip_tags($body)));
        if ($plain === '') {
            return response()->json(['success' => false, 'message' => 'Write the note first.'], 422);
        }
        if (mb_strlen($plain) > 2000) {
            return response()->json(['success' => false, 'message' => 'Notes can be at most 2,000 characters.'], 422);
        }
        $this->addNote($c, $request, $data['note_type'], $data['priority'], $body);

        return response()->json(['success' => true, 'message' => 'Note added.', 'data' => $this->full($c->fresh())], 201);
    }

    public function ban(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $data = $request->validate([
            'reason' => 'required|string|max:190',
            'description' => 'required|string|min:1|max:500',
            'ban_type' => 'required|string|max:60',
        ], ['reason.required' => 'Select a ban reason.', 'description.required' => 'Enter details for the ban.']);
        if ($this->activeBan($c)) {
            return response()->json(['success' => false, 'message' => 'This user is already banned.'], 422);
        }
        $user = $request->user();
        $name = $this->actor($request);
        LiveChatBan::create([
            'conversation_id' => $c->id,
            'visitor_email' => $c->visitor_email,
            'ip_address' => $c->ip_address,
            'visitor_token' => $c->visitor_token,
            'reason' => $data['reason'],
            'description' => trim($data['description']),
            'ban_type' => $data['ban_type'],
            'expires_at' => LiveChatService::banExpiry($data['ban_type']),
            'issued_by_id' => $user?->id,
            'issued_by' => $name,
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ]);
        $c->forceFill(['status' => 'resolved', 'ended_at' => $c->ended_at ?? now(), 'ended_by' => $c->ended_by ?? $name, 'unread_count' => 0])->save();
        LiveChatService::addMessage($c, 'system', ['text' => 'This chat has been closed by support.', 'type' => 'system'], null, 'System');

        return response()->json(['success' => true, 'message' => ($c->visitor_name ?: 'The visitor') . ' has been banned from Live Chat.', 'data' => $this->full($c->fresh())]);
    }

    public function unban(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        $ban = $this->activeBan($c);
        if (! $ban) {
            return response()->json(['success' => false, 'message' => 'This user is not banned.'], 422);
        }
        LiveChatBan::query()->inForce()->where(function ($q) use ($c) {
            $q->where('conversation_id', $c->id);
            if ($c->visitor_email) {
                $q->orWhereRaw('LOWER(visitor_email) = ?', [strtolower($c->visitor_email)]);
            }
            if ($c->ip_address) {
                $q->orWhere('ip_address', $c->ip_address);
            }
            $q->orWhere('visitor_token', $c->visitor_token);
        })->update(['lifted_at' => now(), 'lifted_by' => $this->actor($request)]);

        return response()->json(['success' => true, 'message' => 'Ban lifted. The visitor can chat again.', 'data' => $this->full($c->fresh())]);
    }

    public function transcript(Request $request, $id): JsonResponse
    {
        $c = $this->find($id);
        if (! LiveChatRules::on('enableTranscripts')) {
            return response()->json(['success' => false, 'message' => 'Chat transcripts are turned off in Live Chat Settings.'], 422);
        }
        $data = $request->validate([
            'to' => 'required|email|max:190',
            'subject' => 'required|string|max:190',
            'message' => 'nullable|string|max:5000',
            'pdf' => 'nullable|string',      // base64 PDF made in the browser
        ], ['to.required' => 'Enter the email address.', 'to.email' => 'Enter a valid email address.']);
        $pdf = null;
        if (! empty($data['pdf'])) {
            $pdf = base64_decode(preg_replace('#^data:application/pdf;base64,#', '', $data['pdf']), true);
            if ($pdf === false || ! str_starts_with($pdf, '%PDF') || strlen($pdf) > 8 * 1024 * 1024) {
                return response()->json(['success' => false, 'message' => 'The PDF transcript could not be attached.'], 422);
            }
        }

        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#0B1536">'
            . nl2br(e((string) ($data['message'] ?? ''))) . '<hr style="border:none;border-top:1px solid #e5e7eb;margin:18px 0">'
            . '<p style="font-weight:bold;margin:0 0 8px">Chat Transcript – ' . e($c->created_at?->format('M j, Y \a\t g:i A')) . '</p>';
        foreach ($c->messages()->whereIn('sender', ['visitor', 'agent', 'bot'])->get() as $m) {
            $who = e($m->sender_name ?: ($m->sender === 'visitor' ? 'Customer' : 'Mecarvi Support'));
            $text = $m->type === 'text' || $m->type === 'system' ? nl2br(e((string) $m->body)) : e(LiveChatService::preview($m));
            $html .= '<p style="margin:0 0 10px"><b>' . $who . '</b> <span style="color:#6b7280">' . e($m->created_at?->format('g:i A')) . '</span><br>' . $text . '</p>';
        }
        $html .= '</div>';

        $name = $this->actor($request);
        try {
            Mail::send([], [], function ($m) use ($data, $html, $pdf, $c) {
                $m->to($data['to'])->subject($data['subject'])->html($html);
                if ($pdf) {
                    $m->attachData($pdf, 'chat-transcript-' . $c->public_id . '.pdf', ['mime' => 'application/pdf']);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('Live chat transcript email failed', ['chat' => $c->id, 'error' => $e->getMessage()]);
            LiveChatTranscript::create(['conversation_id' => $c->id, 'to_email' => $data['to'], 'subject' => $data['subject'], 'with_pdf' => (bool) $pdf, 'sent_by' => $name, 'status' => 'failed']);

            return response()->json(['success' => false, 'message' => 'The email could not be sent. Check the mail settings and try again.'], 502);
        }
        LiveChatTranscript::create(['conversation_id' => $c->id, 'to_email' => $data['to'], 'subject' => $data['subject'], 'with_pdf' => (bool) $pdf, 'sent_by' => $name, 'status' => 'sent']);

        return response()->json(['success' => true, 'message' => "Transcript emailed to {$data['to']}."]);
    }

    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $agents = User::query()
            ->where(fn ($q) => $q->whereNotIn('role', ['customer', 'business', 'user'])->orWhereNotNull('staff_id'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
            ->orderBy('name')->limit(300)->get(['id', 'name', 'email', 'role', 'job_title', 'department']);

        return response()->json(['success' => true, 'data' => [
            'departments' => AdminFormOptions::names('live_chat_departments'),
            'ban_reasons' => AdminFormOptions::names('live_chat_ban_reasons'),
            'ban_types' => AdminFormOptions::names('live_chat_ban_types'),
            'note_types' => AdminFormOptions::names('live_chat_note_types'),
            'note_priorities' => AdminFormOptions::names('live_chat_note_priorities'),
            'agents' => $agents->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'title' => $u->job_title ?: Str::headline((string) $u->role), 'department' => $u->department])->values(),
            'me' => $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->job_title ?: Str::headline((string) $user->role)] : null,
        ]]);
    }

    public function quickReplies(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->quickReplyTree()]);
    }

    /** Manage Quick Replies "Save Changes": the whole list of categories and replies, in order. */
    public function saveQuickReplies(Request $request): JsonResponse
    {
        $data = $request->validate([
            'categories' => 'present|array|max:50',
            'categories.*.id' => 'nullable|integer',
            'categories.*.name' => 'required|string|max:120',
            'categories.*.icon' => 'nullable|string|max:40',
            'categories.*.replies' => 'present|array|max:100',
            'categories.*.replies.*.id' => 'nullable|integer',
            'categories.*.replies.*.message' => 'required|string|max:2000',
        ], [
            'categories.*.name.required' => 'Every category needs a name.',
            'categories.*.replies.*.message.required' => 'A quick reply cannot be empty.',
        ]);

        DB::transaction(function () use ($data) {
            $keepCats = [];
            foreach ($data['categories'] as $i => $cat) {
                $row = ! empty($cat['id']) ? LiveChatQuickReplyCategory::find($cat['id']) : null;
                $row ??= new LiveChatQuickReplyCategory();
                $row->fill(['name' => trim($cat['name']), 'icon' => $cat['icon'] ?? $row->icon ?? 'message', 'sort_order' => $i + 1])->save();
                $keepCats[] = $row->id;
                $keepReplies = [];
                foreach ($cat['replies'] as $j => $r) {
                    $reply = ! empty($r['id']) ? LiveChatQuickReply::where('category_id', $row->id)->find($r['id']) : null;
                    $reply ??= new LiveChatQuickReply(['category_id' => $row->id]);
                    $reply->fill(['message' => trim($r['message']), 'sort_order' => $j + 1])->save();
                    $keepReplies[] = $reply->id;
                }
                LiveChatQuickReply::where('category_id', $row->id)->whereNotIn('id', $keepReplies ?: [0])->delete();
            }
            LiveChatQuickReplyCategory::query()->whereNotIn('id', $keepCats ?: [0])->delete();
        });

        return response()->json(['success' => true, 'message' => 'Quick replies saved.', 'data' => $this->quickReplyTree()]);
    }

    /** Live Chat Settings > Manage Agents: staff who answer chats, with who is online now. */
    public function agents(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->agentRows()]);
    }

    public function saveAgents(Request $request): JsonResponse
    {
        $data = $request->validate(['agent_ids' => 'present|array', 'agent_ids.*' => 'integer']);
        $ids = array_values(array_unique(array_map('intval', $data['agent_ids'])));
        if (! $ids) {
            return response()->json(['success' => false, 'message' => 'Pick at least one agent.'], 422);
        }
        DB::transaction(function () use ($ids) {
            LiveChatAgent::query()->whereNotIn('user_id', $ids)->update(['enabled' => false]);
            foreach (User::query()->whereIn('id', $ids)->pluck('id') as $uid) {
                LiveChatAgent::query()->updateOrCreate(['user_id' => $uid], ['enabled' => true]);
            }
        });

        return response()->json(['success' => true, 'message' => 'Chat agents saved.', 'data' => $this->agentRows()]);
    }

    private function agentRows(): array
    {
        $agents = LiveChatAgent::query()->get()->keyBy('user_id');
        $staff = User::query()
            ->where(fn ($q) => $q->whereNotIn('role', ['customer', 'business', 'user'])->orWhereNotNull('staff_id'))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
            ->orderBy('name')->limit(300)->get(['id', 'name', 'email', 'role', 'job_title']);

        return $staff->map(function ($u) use ($agents) {
            $a = $agents->get($u->id);

            return [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'title' => $u->job_title ?: Str::headline((string) $u->role),
                'enabled' => (bool) $a?->enabled, 'online' => (bool) $a?->isOnline(),
                'openChats' => LiveChatConversation::query()->where('agent_id', $u->id)->where('status', '!=', 'resolved')->count(),
            ];
        })->values()->all();
    }

    /** Live Chat Settings page: every saved setting (with defaults) + agents online now. */
    public function settings(): JsonResponse
    {
        return response()->json(['status' => 'success', 'success' => true, 'data' => LiveChatRules::config() + ['onlineAgentsCount' => LiveChatRules::onlineAgents()->count()]]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $settings = $request->input('settings', $request->except(['settings']));
        if (! is_array($settings)) {
            return response()->json(['success' => false, 'message' => 'Invalid settings.'], 422);
        }

        return response()->json(['status' => 'success', 'success' => true, 'message' => 'Live chat settings updated successfully', 'data' => LiveChatService::saveSettings($settings) + ['onlineAgentsCount' => LiveChatRules::onlineAgents()->count()]]);
    }

    private function quickReplyTree(): array
    {
        return LiveChatQuickReplyCategory::query()->with('replies')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'icon' => $c->icon,
                'replies' => $c->replies->map(fn ($r) => ['id' => $r->id, 'message' => $r->message])->values(),
            ])->values()->all();
    }

    private function full(LiveChatConversation $c): array
    {
        [$device, $browser] = LiveChatService::device($c->user_agent);
        $ban = $this->activeBan($c);
        $messages = $c->messages()->get();
        $first = $messages->first(fn ($m) => $m->sender === 'visitor') ?? $messages->first();
        $last = $messages->last();

        return LiveChatService::summary($c) + [
            'messages' => $messages->map(fn ($m) => LiveChatService::message($m))->values(),
            'notes' => $c->notes()->get()->map(fn (LiveChatNote $n) => [
                'id' => $n->id, 'noteType' => $n->note_type, 'priority' => $n->priority, 'body' => $n->body,
                'authorName' => $n->author_name ?: 'Admin', 'authorRole' => $n->author_role, 'createdAt' => $n->created_at?->toIso8601String(),
            ])->values(),
            'ipAddress' => $c->ip_address,
            'device' => $device,
            'browser' => $browser,
            'chatStartedAt' => ($first?->created_at ?? $c->created_at)?->toIso8601String(),
            'durationSeconds' => $first && $last ? max(0, $last->created_at->getTimestamp() - $first->created_at->getTimestamp()) : 0,
            'endedBy' => $c->ended_by,
            'ban' => $ban ? [
                'reason' => $ban->reason, 'description' => $ban->description, 'banType' => $ban->ban_type,
                'issuedBy' => $ban->issued_by, 'createdAt' => $ban->created_at?->toIso8601String(), 'expiresAt' => $ban->expires_at?->toIso8601String(),
            ] : null,
            'transcripts' => LiveChatTranscript::where('conversation_id', $c->id)->latest('id')->limit(5)->get()
                ->map(fn ($t) => ['to' => $t->to_email, 'status' => $t->status, 'sentBy' => $t->sent_by, 'createdAt' => $t->created_at?->toIso8601String()])->values(),
        ];
    }

    private function addNote(LiveChatConversation $c, Request $request, string $type, string $priority, string $html): void
    {
        $user = $request->user();
        $c->notes()->create([
            'note_type' => $type,
            'priority' => $priority,
            'body' => $html,
            'user_id' => $user?->id,
            'author_name' => $this->actor($request),
            'author_role' => $user ? ($user->job_title ?: Str::headline((string) $user->role)) : null,
        ]);
    }

    private function activeBan(LiveChatConversation $c): ?LiveChatBan
    {
        return LiveChatBan::query()->inForce()->where('conversation_id', $c->id)->latest('id')->first()
            ?? LiveChatBan::findFor($c->visitor_email, $c->ip_address, $c->visitor_token);
    }

    private function actor(Request $request): string
    {
        return $request->user()?->name ?: 'Admin';
    }

    private function find($id): LiveChatConversation
    {
        return LiveChatConversation::query()->where(is_numeric($id) ? 'id' : 'public_id', $id)->firstOrFail();
    }

    /** Keeps only the formatting the note editor makes (bold, italic, underline, lists, links). */
    private static function cleanHtml(string $html): string
    {
        $html = strip_tags($html, '<b><strong><i><em><u><ul><ol><li><a><br><p><div>');
        $html = preg_replace('/\s(on\w+|style|class)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace_callback('/<a\b[^>]*>/i', function ($m) {
            return preg_match('/href\s*=\s*("|\')(https?:\/\/[^"\']+|mailto:[^"\']+)\1/i', $m[0], $h)
                ? '<a href="' . e($h[2]) . '" target="_blank" rel="noopener noreferrer">'
                : '<a>';
        }, $html);

        return trim((string) $html);
    }
}
