<?php

namespace App\Services;

use App\Models\LiveChatAgent;
use App\Models\LiveChatConversation;
use App\Models\LiveChatTranscript;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\SimpleTextPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Admin > Settings > Live Chat Settings, enforced. Every setting on that page is read here:
 * availability / business hours, agents online, auto accept + assignment, simultaneous chat limit, reassign timeout,
 * end after inactivity, greeting, visitor information, auto replies, typing / read receipts, rating, alerts,
 * transcripts, daily summary and upload limits. Defaults match DEFAULT_LIVE_CHAT_SETTINGS in the Web app.
 */
class LiveChatRules
{
    public const DEFAULTS = [
        'enableLiveChat' => true,
        'chatAvailability' => '24/7 (Always Available)',
        'businessHours' => ['days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '17:00', 'timezone' => 'America/New_York'],
        'chatOffline' => true,
        'offlineMessageForm' => true,
        'autoAcceptChats' => true,
        'endChatAfterInactivity' => '15 minutes',
        'multipleSimultaneousChats' => '3 Chats',
        'greetingMessage' => true,
        'greetingText' => 'Thanks for reaching out! An agent will be with you shortly.',
        'visitorInformation' => true,
        'visitorFields' => ['name' => true, 'email' => false, 'phone' => false],
        'autoReply' => true,
        'autoReplies' => [
            ['label' => 'Track my order', 'reply' => "Please share your order number and we'll look up its status for you."],
            ['label' => 'Product information', 'reply' => "Tell us which product you're interested in and we'll send you the details."],
            ['label' => 'Return & Refund', 'reply' => "Share your order number and the item you'd like to return, and we'll help you right away."],
            ['label' => 'Speak to an agent', 'reply' => 'Thanks! An agent will reply right here shortly.'],
        ],
        'chatAssignment' => true,
        'assignmentMethod' => 'Least Busy',
        'typingIndicator' => true,
        'readReceipts' => true,
        'chatRating' => true,
        'newChatAlert' => ['inApp' => true, 'email' => true, 'sound' => true],
        'chatTransferAlert' => ['inApp' => true, 'email' => true],
        'offlineMessageAlert' => ['inApp' => true, 'email' => true],
        'dailyChatSummary' => '08:00 AM',
        'primaryColor' => '#008080',
        'secondaryColor' => '#FF00A7',
        'chatPosition' => 'Bottom Right',
        'chatTheme' => 'Light',
        'welcomeMessage' => 'Hi there! 👋 How can we help you today?',
        'chatHeaderText' => 'Mecarvi Support',
        'agentNameFormat' => 'First Name Only',
        'timeFormat' => '12 Hour (AM/PM)',
        'dateFormat' => 'May 25, 2024',
        'agentAvailability' => true,
        'reassignTimeout' => '30 seconds',
        'offlineAgentBehavior' => 'Show Offline Form',
        'enableTranscripts' => true,
        'transcriptEmailToCustomer' => true,
        'transcriptEmailToAgent' => true,
        'includeInTranscript' => ['chatMessages' => true, 'visitorInformation' => true, 'agentInformation' => true, 'systemNotes' => true],
        'transcriptFormat' => 'HTML (Formatted)',
        'offlineMessage' => true,
        'collectInformation' => ['name' => true, 'email' => true, 'phone' => true, 'subject' => true, 'message' => true],
        'offlineSuccessMessage' => 'Thank you! Your message has been sent. We will get back to you soon.',
        'autoResponseTime' => 'We typically reply within 24 hours.',
        'fileUpload' => true,
        'maxFileSize' => '10 MB',
        'allowedFileTypes' => 'jpg, jpeg, png, pdf, doc, docx, txt',
        'maxUploadsPerChat' => '5 Files',
        'audioVoiceMessages' => true,
    ];

    private static ?array $cache = null;

    public static function config(): array
    {
        if (self::$cache === null) {
            $saved = LiveChatService::settings();
            $merged = self::DEFAULTS;
            foreach ($saved as $k => $v) {
                $merged[$k] = is_array($v) && isset(self::DEFAULTS[$k]) && is_array(self::DEFAULTS[$k]) && ! array_is_list(self::DEFAULTS[$k] ?: ['x' => 1])
                    ? array_merge(self::DEFAULTS[$k], $v)
                    : $v;
            }
            self::$cache = $merged;
        }

        return self::$cache;
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    public static function get(string $key)
    {
        return self::config()[$key] ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function on(string $key): bool
    {
        return (bool) self::get($key);
    }

    /** "30 seconds" => 30, "1 minute" => 60, "1 hour" => 3600. */
    public static function seconds(?string $label, int $fallback = 0): int
    {
        if (! preg_match('/(\d+)\s*(second|sec|minute|min|hour|hr|day)/i', (string) $label, $m)) {
            return $fallback;
        }
        $n = (int) $m[1];

        return match (strtolower(substr($m[2], 0, 3))) {
            'sec' => $n,
            'min' => $n * 60,
            'hou', 'hr' => $n * 3600,
            default => $n * 86400,
        };
    }

    /** "3 Chats" / "5 Files" => 3 / 5, "Unlimited" => null. */
    public static function count(?string $label): ?int
    {
        return preg_match('/(\d+)/', (string) $label, $m) ? max(1, (int) $m[1]) : null;
    }

    /** "10 MB" => bytes. */
    public static function bytes(?string $label): int
    {
        $mb = preg_match('/(\d+(?:\.\d+)?)/', (string) $label, $m) ? (float) $m[1] : 10;

        return (int) ($mb * 1024 * 1024);
    }

    /** "jpg, jpeg, png" => ['jpg', 'jpeg', 'png']. */
    public static function allowedExtensions(): array
    {
        return array_values(array_filter(array_map(fn ($e) => strtolower(trim(ltrim(trim($e), '.'))), explode(',', (string) self::get('allowedFileTypes')))));
    }

    // ─── agents ─────────────────────────────────────────────────

    /** The admin Live Chat page calls this on every poll: the viewer counts as an online agent unless Manage Agents turned them off. */
    public static function heartbeat(?User $user): void
    {
        if (! $user) {
            return;
        }
        $agent = LiveChatAgent::firstOrCreate(['user_id' => $user->id], ['enabled' => true]);
        if (! $agent->last_seen_at || $agent->last_seen_at->lt(now()->subSeconds(10))) {
            $agent->forceFill(['last_seen_at' => now()])->save();
        }
    }

    /** @return Collection<int, LiveChatAgent> */
    public static function onlineAgents(): Collection
    {
        return LiveChatAgent::query()->where('enabled', true)
            ->where('last_seen_at', '>', now()->subSeconds(LiveChatAgent::ONLINE_SECONDS))->with('user')->get()
            ->filter(fn ($a) => $a->user)->values();
    }

    /** Users who get chat alerts: the enabled agents, or every admin when no agent was picked yet. */
    public static function alertUsers(): Collection
    {
        $ids = LiveChatAgent::query()->where('enabled', true)->pluck('user_id');
        $q = User::query()->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'inactive'));
        if ($ids->isNotEmpty()) {
            return $q->whereIn('id', $ids)->get();
        }

        return $q->whereIn('role', ['admin', 'super_admin', 'superadmin', 'owner', 'administrator'])->limit(50)->get();
    }

    public static function agentName(?string $name, ?int $userId = null): string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return (string) self::get('chatHeaderText') ?: 'Mecarvi Support';
        }

        return match (self::get('agentNameFormat')) {
            'Full Name' => $name,
            'Agent ID' => $userId ? 'Agent #' . $userId : 'Agent',
            default => Str::before($name, ' ') ?: $name,
        };
    }

    // ─── availability ───────────────────────────────────────────

    public static function withinBusinessHours(?Carbon $at = null): bool
    {
        $bh = (array) self::get('businessHours');
        $tz = in_array($bh['timezone'] ?? '', timezone_identifiers_list(), true) ? $bh['timezone'] : config('app.timezone', 'UTC');
        $now = ($at ?? now())->copy()->setTimezone($tz);
        $days = array_map('intval', (array) ($bh['days'] ?? [1, 2, 3, 4, 5]));
        if (! in_array((int) $now->dayOfWeekIso, $days, true)) {
            return false;
        }
        $hm = $now->format('H:i');

        return $hm >= (string) ($bh['start'] ?? '09:00') && $hm < (string) ($bh['end'] ?? '17:00');
    }

    /**
     * What the widget shows right now:
     *  live    – chat normally
     *  queue   – no agent online, chats wait in the queue (Offline Agent Behavior = Queue Chat)
     *  offline – the offline message form
     *  closed  – a "we're offline" notice only
     *  hidden  – no widget at all
     */
    public static function mode(): string
    {
        if (! self::on('enableLiveChat')) {
            return 'hidden';
        }
        $availability = (string) self::get('chatAvailability');
        $closed = $availability === 'Offline Only' || ($availability === 'Business Hours Only' && ! self::withinBusinessHours());
        $noAgents = self::on('agentAvailability') && self::onlineAgents()->isEmpty();
        if (! $closed && ! $noAgents) {
            return 'live';
        }
        $behavior = (string) self::get('offlineAgentBehavior');
        if ($behavior === 'Hide Chat Widget') {
            return 'hidden';
        }
        if ($behavior === 'Queue Chat' && ! $closed) {
            return 'queue';
        }
        $formOn = self::on('chatOffline') && self::on('offlineMessageForm') && self::on('offlineMessage');

        return $formOn ? 'offline' : 'closed';
    }

    /** Settings the website widget may see, plus the live state. Internal routing/alert settings stay private. */
    public static function publicConfig(): array
    {
        $c = self::config();
        $keys = ['enableLiveChat', 'chatAvailability', 'chatOffline', 'offlineMessageForm', 'greetingMessage', 'visitorInformation', 'visitorFields',
            'autoReply', 'typingIndicator', 'readReceipts', 'chatRating', 'primaryColor', 'secondaryColor', 'chatPosition', 'chatTheme',
            'welcomeMessage', 'chatHeaderText', 'agentNameFormat', 'timeFormat', 'dateFormat', 'offlineAgentBehavior', 'offlineMessage',
            'collectInformation', 'offlineSuccessMessage', 'autoResponseTime', 'fileUpload', 'maxFileSize', 'allowedFileTypes',
            'maxUploadsPerChat', 'audioVoiceMessages', 'newChatAlert', 'enableTranscripts'];
        $out = array_intersect_key($c, array_flip($keys));
        $out['autoReplies'] = array_values(array_map(fn ($r) => ['label' => (string) ($r['label'] ?? ''), 'reply' => (string) ($r['reply'] ?? '')], array_filter((array) ($c['autoReplies'] ?? []), fn ($r) => is_array($r) && trim((string) ($r['label'] ?? '')) !== '')));
        $out['mode'] = self::mode();
        $out['onlineAgentsCount'] = self::onlineAgents()->count();

        return $out;
    }

    // ─── assignment ────────────────────────────────────────────

    private static function openChatsFor(int $userId): int
    {
        return LiveChatConversation::query()->where('agent_id', $userId)->where('status', '!=', 'resolved')->count();
    }

    /** Picks the agent for a chat: online agents (when Agent Availability is on), under the simultaneous-chat limit. */
    public static function pickAgent(?int $exceptUserId = null): ?User
    {
        $limit = self::count((string) self::get('multipleSimultaneousChats'));
        $pool = self::on('agentAvailability')
            ? self::onlineAgents()
            : LiveChatAgent::query()->where('enabled', true)->with('user')->get()->filter(fn ($a) => $a->user)->values();
        $candidates = $pool->filter(fn ($a) => $a->user_id !== $exceptUserId)
            ->map(fn ($a) => ['user' => $a->user, 'open' => self::openChatsFor($a->user_id), 'last' => (int) LiveChatConversation::where('agent_id', $a->user_id)->max('id')])
            ->filter(fn ($row) => $limit === null || $row['open'] < $limit)->values();
        if ($candidates->isEmpty()) {
            return null;
        }
        $sorted = self::get('assignmentMethod') === 'Round Robin'
            ? $candidates->sortBy('last')      // the agent who got a chat longest ago
            : $candidates->sortBy('open');     // Least Busy

        return $sorted->first()['user'];
    }

    /** New chats: Chat Assignment picks an agent; Auto Accept Chats makes the chat active for them right away. */
    public static function autoAssign(LiveChatConversation $c, ?int $exceptUserId = null): void
    {
        if (! self::on('chatAssignment') || $c->status === 'resolved') {
            return;
        }
        $agent = self::pickAgent($exceptUserId);
        if (! $agent) {
            return;
        }
        $c->forceFill([
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'assigned_at' => now(),
            'status' => self::on('autoAcceptChats') ? 'active' : $c->status,
        ])->save();
        LiveChatService::addMessage($c, 'system', ['text' => 'Chat assigned to ' . self::agentName($agent->name, $agent->id) . '.', 'type' => 'system'], null, 'System');
    }

    /** Runs on polls (at most every 15 seconds): ends idle chats and reassigns chats nobody accepted in time. */
    public static function housekeep(): void
    {
        if (! Cache::add('live_chat_housekeep', 1, 15)) {
            return;
        }
        try {
            $idle = self::seconds((string) self::get('endChatAfterInactivity'));
            if ($idle > 0) {
                LiveChatConversation::query()->where('status', '!=', 'resolved')->whereNotNull('last_message_at')
                    ->where('last_message_at', '<', now()->subSeconds($idle))->limit(50)->get()
                    ->each(function (LiveChatConversation $c) {
                        $c->forceFill(['status' => 'resolved', 'ended_at' => now(), 'ended_by' => 'System', 'agent_typing_at' => null])->save();
                        LiveChatService::addMessage($c, 'system', ['text' => 'Chat ended after ' . self::get('endChatAfterInactivity') . ' of inactivity.', 'type' => 'system'], null, 'System');
                        self::sendEndTranscripts($c);
                    });
            }

            $timeout = self::seconds((string) self::get('reassignTimeout'));
            if ($timeout > 0 && self::on('chatAssignment') && ! self::on('autoAcceptChats')) {
                LiveChatConversation::query()->where('status', 'waiting')->whereNotNull('agent_id')->whereNotNull('assigned_at')
                    ->where('assigned_at', '<', now()->subSeconds($timeout))->limit(50)->get()
                    ->each(function (LiveChatConversation $c) {
                        $answered = $c->messages()->where('sender', 'agent')->where('created_at', '>=', $c->assigned_at)->exists();
                        if (! $answered) {
                            self::autoAssign($c, (int) $c->agent_id);
                        }
                    });
            }

            self::maybeSendDailySummary();
        } catch (\Throwable $e) {
            Log::warning('Live chat housekeeping failed', ['error' => $e->getMessage()]);
        }
    }

    // ─── uploads ────────────────────────────────────────────────

    /** Advanced Settings: file upload on/off, max size, allowed types, max uploads per chat, voice messages. */
    public static function uploadError(LiveChatConversation $c, array $message): ?string
    {
        $isVoice = ($message['type'] ?? '') === 'voice' || ! empty($message['voiceUrl']);
        if ($isVoice) {
            return self::on('audioVoiceMessages') ? null : 'Voice messages are turned off.';
        }
        $url = (string) ($message['imageUrl'] ?? ($message['fileData']['url'] ?? ''));
        $name = (string) ($message['fileData']['name'] ?? '');
        if ($url === '' && $name === '' && ! in_array($message['type'] ?? '', ['image', 'file'], true)) {
            return null;
        }
        if (! self::on('fileUpload')) {
            return 'File uploads are turned off.';
        }
        if (preg_match('#^data:[^;]+;base64,(.+)$#s', $url, $m) && (int) (strlen($m[1]) * 3 / 4) > self::bytes((string) self::get('maxFileSize'))) {
            return 'Files can be at most ' . self::get('maxFileSize') . '.';
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' && preg_match('#^data:image/(\w+)#', $url, $m)) {
            $ext = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        }
        $allowed = self::allowedExtensions();
        if ($allowed && $ext !== '' && ! in_array($ext, $allowed, true) && ! ($ext === 'jpg' && in_array('jpeg', $allowed, true))) {
            return 'This file type is not allowed. Allowed: ' . implode(', ', $allowed) . '.';
        }
        $max = self::count((string) self::get('maxUploadsPerChat'));
        if ($max !== null && $c->messages()->where('sender', 'visitor')->whereIn('type', ['image', 'file'])->count() >= $max) {
            return "You can upload at most {$max} files in one chat.";
        }

        return null;
    }

    // ─── auto replies ──────────────────────────────────────────

    /** Automation > Auto Reply: the reply saved for a quick-action button (Manage Replies). */
    public static function autoReplyFor(string $text): ?string
    {
        if (! self::on('autoReply')) {
            return null;
        }
        $text = mb_strtolower(trim($text));
        foreach ((array) self::get('autoReplies') as $r) {
            $label = mb_strtolower(trim((string) ($r['label'] ?? '')));
            if ($label !== '' && $label === $text && trim((string) ($r['reply'] ?? '')) !== '') {
                return trim((string) $r['reply']);
            }
        }

        return null;
    }

    // ─── alerts ────────────────────────────────────────────────

    /** $kind: newChatAlert | chatTransferAlert | offlineMessageAlert. In-app = bell notification, email = to each alert user. */
    public static function alert(string $kind, LiveChatConversation $c, string $title, string $body, ?Collection $to = null): void
    {
        $cfg = (array) self::get($kind);
        if (empty($cfg['inApp']) && empty($cfg['email'])) {
            return;
        }
        $users = $to ?? self::alertUsers();
        foreach ($users as $u) {
            if (! empty($cfg['inApp'])) {
                UserNotification::create([
                    'user_id' => $u->id, 'category' => 'live_chat', 'type' => $kind, 'title' => $title, 'body' => $body,
                    'link' => '/admin/live-chat?chat=' . $c->public_id, 'data' => ['conversation' => $c->public_id],
                ]);
            }
            if (! empty($cfg['email']) && $u->email) {
                try {
                    Mail::send([], [], fn ($m) => $m->to($u->email)->subject($title)->html(
                        '<div style="font-family:Arial,sans-serif;font-size:15px;color:#0B1536"><p>' . e($body) . '</p><p>Open Admin &gt; Live Chat to reply.</p></div>'
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Live chat alert email failed', ['kind' => $kind, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    // ─── transcripts ───────────────────────────────────────────

    /** Lines of a transcript, following Include in Transcript. @return array<int, array{0:string,1:bool}> */
    public static function transcriptLines(LiveChatConversation $c): array
    {
        $inc = (array) self::get('includeInTranscript');
        $fmtTime = self::get('timeFormat') === '24 Hour' ? 'H:i' : 'g:i A';
        $lines = [];
        if (! empty($inc['visitorInformation'])) {
            $lines[] = ['Customer', true];
            foreach (['Name' => $c->visitor_name, 'Email' => $c->visitor_email, 'Phone' => $c->visitor_phone, 'Location' => $c->visitor_location] as $k => $v) {
                if ($v) {
                    $lines[] = ["{$k}: {$v}", false];
                }
            }
            $lines[] = ['', false];
        }
        if (! empty($inc['agentInformation']) && $c->agent_name) {
            $lines[] = ['Agent', true];
            $lines[] = [self::agentName($c->agent_name, $c->agent_id) . ($c->department ? ' – ' . $c->department : ''), false];
            $lines[] = ['', false];
        }
        $senders = [];
        if (! empty($inc['chatMessages'])) {
            $senders = ['visitor', 'agent', 'bot'];
        }
        if (! empty($inc['systemNotes'])) {
            $senders[] = 'system';
        }
        if ($senders) {
            $lines[] = ['Conversation – ' . $c->created_at?->format(self::phpDateFormat()), true];
            foreach ($c->messages()->whereIn('sender', $senders)->get() as $m) {
                $who = $m->sender === 'visitor' ? ($m->sender_name ?: 'Customer') : ($m->sender === 'agent' ? self::agentName($m->sender_name, $m->sender_user_id) : ($m->sender_name ?: 'System'));
                $text = in_array($m->type, ['text', 'system'], true) ? (string) $m->body : LiveChatService::preview($m);
                $lines[] = [$who . '  ' . $m->created_at?->format($fmtTime), true];
                $lines[] = [$text, false];
            }
        }

        return $lines;
    }

    /** Date Format setting (a sample date) => PHP format. */
    public static function phpDateFormat(): string
    {
        return match (self::get('dateFormat')) {
            '05/25/2024', 'MM/DD/YYYY' => 'm/d/Y',
            '25/05/2024', 'DD/MM/YYYY' => 'd/m/Y',
            '2024-05-25', 'YYYY-MM-DD' => 'Y-m-d',
            '25 May 2024' => 'j M Y',
            default => 'M j, Y',
        };
    }

    /** Emails the transcript in the chosen Transcript Format. Returns false when sending failed. */
    public static function emailTranscript(LiveChatConversation $c, string $to, string $sentBy): bool
    {
        $lines = self::transcriptLines($c);
        $subject = 'Your chat transcript – ' . (self::get('chatHeaderText') ?: 'Mecarvi Support');
        $format = (string) self::get('transcriptFormat');
        $text = implode("\n", array_map(fn ($l) => $l[0], $lines));
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#0B1536">';
        foreach ($lines as [$line, $bold]) {
            $html .= $line === '' ? '<br>' : ($bold ? '<p style="margin:10px 0 2px"><b>' . e($line) . '</b></p>' : '<p style="margin:0 0 4px">' . nl2br(e($line)) . '</p>');
        }
        $html .= '</div>';
        try {
            Mail::send([], [], function ($m) use ($to, $subject, $format, $text, $html, $lines, $c) {
                $m->to($to)->subject($subject);
                if ($format === 'Plain Text') {
                    $m->text($text);
                } elseif ($format === 'PDF') {
                    $m->html('<div style="font-family:Arial,sans-serif;font-size:15px">Your chat transcript is attached.</div>');
                    $m->attachData(SimpleTextPdf::make('Chat Transcript', $lines), 'chat-transcript-' . $c->public_id . '.pdf', ['mime' => 'application/pdf']);
                } else {
                    $m->html($html);
                }
            });
            LiveChatTranscript::create(['conversation_id' => $c->id, 'to_email' => $to, 'subject' => $subject, 'with_pdf' => $format === 'PDF', 'sent_by' => $sentBy, 'status' => 'sent']);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Live chat transcript email failed', ['chat' => $c->id, 'error' => $e->getMessage()]);
            LiveChatTranscript::create(['conversation_id' => $c->id, 'to_email' => $to, 'subject' => $subject, 'with_pdf' => $format === 'PDF', 'sent_by' => $sentBy, 'status' => 'failed']);

            return false;
        }
    }

    /** When a chat ends: Transcript Email To Customer / To Agent. */
    public static function sendEndTranscripts(LiveChatConversation $c): void
    {
        if (! self::on('enableTranscripts') || ! $c->messages()->where('sender', 'visitor')->exists()) {
            return;
        }
        if (self::on('transcriptEmailToCustomer') && $c->visitor_email) {
            self::emailTranscript($c, $c->visitor_email, 'System');
        }
        if (self::on('transcriptEmailToAgent') && $c->agent_id) {
            $email = User::query()->whereKey($c->agent_id)->value('email');
            if ($email) {
                self::emailTranscript($c, $email, 'System');
            }
        }
    }

    // ─── daily summary ─────────────────────────────────────────

    /** Notifications > Daily Chat Summary: once a day after the chosen time, yesterday's numbers go to the alert users. */
    public static function maybeSendDailySummary(?Carbon $now = null): bool
    {
        $now ??= now();
        $time = Carbon::parse((string) self::get('dailyChatSummary') ?: '08:00 AM', $now->getTimezone());
        $at = $now->copy()->setTime($time->hour, $time->minute);
        if ($now->lt($at)) {
            return false;
        }
        $row = DB::table('live_chat_settings')->orderBy('id')->first();
        if ($row && isset($row->daily_summary_sent_on) && $row->daily_summary_sent_on === $now->toDateString()) {
            return false;
        }
        if (! $row) {
            DB::table('live_chat_settings')->insert(['settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('live_chat_settings')->orderBy('id')->first();
        }
        DB::table('live_chat_settings')->where('id', $row->id)->update(['daily_summary_sent_on' => $now->toDateString()]);

        $from = $now->copy()->subDay()->startOfDay();
        $to = $now->copy()->subDay()->endOfDay();
        $chats = LiveChatConversation::query()->whereBetween('created_at', [$from, $to])->whereHas('messages', fn ($m) => $m->where('sender', 'visitor'));
        $stats = [
            'New chats' => (clone $chats)->count(),
            'Resolved' => (clone $chats)->where('status', 'resolved')->count(),
            'Still open' => (clone $chats)->where('status', '!=', 'resolved')->count(),
            'Offline messages' => (clone $chats)->where('is_offline', true)->count(),
            'Average rating' => ($avg = (clone $chats)->whereNotNull('rating')->avg('rating')) ? number_format((float) $avg, 1) . ' / 5' : '—',
        ];
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#0B1536"><p><b>Live chat summary for ' . e($from->format(self::phpDateFormat())) . '</b></p>';
        foreach ($stats as $k => $v) {
            $html .= '<p style="margin:0 0 4px">' . e($k) . ': <b>' . e((string) $v) . '</b></p>';
        }
        $html .= '</div>';
        foreach (self::alertUsers() as $u) {
            if (! $u->email) {
                continue;
            }
            try {
                Mail::send([], [], fn ($m) => $m->to($u->email)->subject('Daily live chat summary')->html($html));
            } catch (\Throwable $e) {
                Log::warning('Live chat daily summary failed', ['error' => $e->getMessage()]);
            }
        }

        return true;
    }
}
