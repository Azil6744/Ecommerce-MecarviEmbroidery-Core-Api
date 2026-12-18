<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\AdminMembershipStatusController;
use App\Models\LiveChatConversation;
use App\Models\LiveChatMessage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared Live Chat logic for the website widget (LiveChatVisitorController) and the admin page (AdminLiveChatController).
 * Messages and conversations are returned in the shape of the TypeScript types in lib/live-chat-data.ts.
 */
class LiveChatService
{
    /** Upload types allowed in chat attachments (sent as data URLs by the widget / admin page). */
    private const MIMES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/zip' => 'zip', 'application/postscript' => 'eps', 'audio/webm' => 'webm', 'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg',
    ];

    private const MAX_BYTES = 10 * 1024 * 1024;

    /** Visitor IP: the Next proxy passes the browser's IP in X-Visitor-IP; only trusted when the call comes from a local/private address. */
    public static function visitorIp(Request $request): ?string
    {
        $direct = $request->ip();
        $forwarded = trim((string) $request->header('X-Visitor-IP'));
        $private = $direct && ! filter_var($direct, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($private && $forwarded && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }

        return $direct;
    }

    public static function settings(): array
    {
        $row = DB::table('live_chat_settings')->orderBy('id')->first();
        $data = $row ? json_decode((string) $row->settings, true) : null;

        return is_array($data) ? $data : [];
    }

    public static function saveSettings(array $settings): array
    {
        unset($settings['onlineAgentsCount'], $settings['mode']);   // live values, never stored
        $merged = array_merge(self::settings(), $settings);
        $row = DB::table('live_chat_settings')->orderBy('id')->first();
        $json = json_encode($merged, JSON_UNESCAPED_UNICODE);
        if ($row) {
            DB::table('live_chat_settings')->where('id', $row->id)->update(['settings' => $json, 'updated_at' => now()]);
        } else {
            DB::table('live_chat_settings')->insert(['settings' => $json, 'created_at' => now(), 'updated_at' => now()]);
        }
        LiveChatRules::forget();

        return $merged;
    }

    /** Links a chat to a customer account when the email belongs to one. */
    public static function linkUser(LiveChatConversation $c): void
    {
        if ($c->visitor_email && ! $c->user_id) {
            $id = User::query()->whereRaw('LOWER(email) = ?', [strtolower(trim($c->visitor_email))])->value('id');
            if ($id) {
                $c->user_id = $id;
            }
        }
    }

    /**
     * Adds a message. `$data` is the widget/admin message object (text, type, imageUrl, fileData, voiceDuration, ...).
     * Data-URL images/files are saved to the public disk so the database only keeps their URL.
     */
    public static function addMessage(LiveChatConversation $c, string $sender, array $data, ?User $user = null, ?string $senderName = null): LiveChatMessage
    {
        $type = (string) ($data['type'] ?? 'text');
        $type = in_array($type, ['text', 'image', 'file', 'voice', 'system', 'order_card', 'order_update'], true) ? $type : 'text';
        $meta = [];
        foreach (['voiceDuration', 'orderData', 'orderUpdateData', 'senderAvatar'] as $k) {
            if (! empty($data[$k])) {
                $meta[$k] = $data[$k];
            }
        }
        if (! empty($data['imageUrl'])) {
            $meta['imageUrl'] = self::storeDataUrl((string) $data['imageUrl'], $c, 'image');
            $type = 'image';
        }
        if (! empty($data['fileData']) && is_array($data['fileData'])) {
            $file = array_intersect_key($data['fileData'], array_flip(['name', 'size', 'url', 'fileType']));
            if (! empty($file['url'])) {
                $file['url'] = self::storeDataUrl((string) $file['url'], $c, $file['name'] ?? 'file');
            }
            $meta['fileData'] = $file;
            $type = 'file';
        }
        if (! empty($data['voiceUrl'])) {
            $meta['voiceUrl'] = self::storeDataUrl((string) $data['voiceUrl'], $c, 'voice');
        }

        $body = Str::limit(trim((string) ($data['text'] ?? '')), 5000, '');
        $publicId = isset($data['id']) && is_string($data['id']) && preg_match('/^[A-Za-z0-9_\-.]{1,80}$/', $data['id']) ? $data['id'] : null;
        if ($publicId && $c->messages()->where('public_id', $publicId)->exists()) {
            return $c->messages()->where('public_id', $publicId)->first();   // retried send
        }

        $msg = $c->messages()->create([
            'public_id' => $publicId,
            'sender' => $sender,
            'sender_name' => $senderName ?? ($sender === 'visitor' ? ($c->visitor_name ?: 'Website Visitor') : ($user?->name ?: 'Mecarvi Support')),
            'sender_user_id' => $user?->id,
            'type' => $type,
            'body' => $body,
            'meta' => $meta ?: null,
        ]);

        if ($sender !== 'system') {
            $c->last_message = self::preview($msg);
            $c->last_message_at = $msg->created_at;
        }
        if ($sender === 'visitor') {
            $c->unread_count = (int) $c->unread_count + 1;
            $c->visitor_typing_at = null;
            if ($c->status === 'resolved') {
                $c->status = 'waiting';
                $c->ended_at = null;
                $c->ended_by = null;
            }
        } elseif ($sender === 'agent') {
            $c->status = 'active';
            $c->agent_typing_at = null;
            if (! $c->agent_name && $user) {
                $c->agent_id = $user->id;
                $c->agent_name = $user->name;
            }
        }
        $c->save();

        return $msg;
    }

    public static function preview(LiveChatMessage $m): string
    {
        return match ($m->type) {
            'image' => '📷 Shared an image',
            'voice' => '🎤 Voice message',
            'file' => '📎 ' . ($m->meta['fileData']['name'] ?? 'Shared a file'),
            default => Str::limit((string) $m->body, 180) ?: 'New message',
        };
    }

    private static function storeDataUrl(string $value, LiveChatConversation $c, string $name): string
    {
        if (! str_starts_with($value, 'data:')) {
            // Only keep links we serve ourselves or plain https links; never javascript: etc.
            return preg_match('#^(https?://|/)#i', $value) ? $value : '';
        }
        if (! preg_match('#^data:([\w.+\-/]+)(;[^,]*)?;base64,(.+)$#s', $value, $m)) {
            return '';
        }
        $mime = strtolower($m[1]);
        $ext = self::MIMES[$mime] ?? null;
        $bytes = base64_decode($m[3], true);
        if (! $ext || $bytes === false || strlen($bytes) > max(self::MAX_BYTES, LiveChatRules::bytes((string) LiveChatRules::get('maxFileSize')))) {
            return '';
        }
        $path = 'live-chat/' . $c->id . '/' . Str::random(24) . '.' . $ext;
        Storage::disk('public')->put($path, $bytes);

        return Storage::disk('public')->url($path);
    }

    public static function message(LiveChatMessage $m): array
    {
        $meta = is_array($m->meta) ? $m->meta : [];

        return array_filter([
            'id' => $m->public_id ?: 'm' . $m->id,
            'dbId' => $m->id,
            'sender' => $m->sender,
            'senderName' => $m->sender_name,
            'text' => (string) $m->body,
            'timestamp' => $m->created_at?->getTimestampMs(),
            'createdAt' => $m->created_at?->toIso8601String(),
            // Read Receipts off: nobody sees "read", only sent / delivered.
            'status' => $m->read_at && LiveChatRules::on('readReceipts') ? 'read' : ($m->sender === 'visitor' ? 'sent' : 'delivered'),
            'type' => $m->type,
            'imageUrl' => $meta['imageUrl'] ?? null,
            'fileData' => $meta['fileData'] ?? null,
            'voiceDuration' => $meta['voiceDuration'] ?? null,
            'voiceUrl' => $meta['voiceUrl'] ?? null,
            'orderData' => $meta['orderData'] ?? null,
            'orderUpdateData' => $meta['orderUpdateData'] ?? null,
            'senderAvatar' => $meta['senderAvatar'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /** List row (no messages). */
    public static function summary(LiveChatConversation $c): array
    {
        return [
            'id' => $c->public_id,
            'dbId' => $c->id,
            'visitorName' => $c->visitor_name ?: 'Website Visitor',
            'visitorEmail' => $c->visitor_email,
            'visitorPhone' => $c->visitor_phone,
            'visitorLocation' => $c->visitor_location,
            'userId' => $c->user_id,
            'status' => $c->status,
            'department' => $c->department,
            'assignedAgent' => ['id' => $c->agent_id, 'name' => $c->agent_name],
            'unreadCount' => (int) $c->unread_count,
            'lastMessage' => $c->last_message,
            'lastMessageAt' => $c->last_message_at?->toIso8601String(),
            'startedAt' => $c->created_at?->toIso8601String(),
            'endedAt' => $c->ended_at?->toIso8601String(),
            'isVisitorOnline' => $c->isOnline(),
            'isTyping' => LiveChatRules::on('typingIndicator') && $c->visitor_typing_at !== null && $c->visitor_typing_at->gt(now()->subSeconds(6)),
            'rating' => $c->rating,
            'ratingComment' => $c->rating_comment,
            'isOffline' => (bool) $c->is_offline,
            'subject' => $c->subject,
        ];
    }

    /** What the widget gets back: its own chat only, no internal data. */
    public static function forVisitor(LiveChatConversation $c): array
    {
        return [
            'id' => $c->public_id,
            'visitorName' => $c->visitor_name,
            'visitorEmail' => $c->visitor_email,
            'status' => $c->status,
            'department' => $c->department,
            'assignedAgent' => ['name' => LiveChatRules::agentName($c->agent_name, $c->agent_id), 'role' => 'Support'],
            'agentTyping' => LiveChatRules::on('typingIndicator') && $c->agent_typing_at !== null && $c->agent_typing_at->gt(now()->subSeconds(6)),
            'rating' => $c->rating,
            // Agent names follow Agent Name Format.
            'messages' => $c->messages()->get()->map(function ($m) {
                $row = self::message($m);
                if ($m->sender === 'agent') {
                    $row['senderName'] = LiveChatRules::agentName($m->sender_name, $m->sender_user_id);
                }

                return $row;
            })->all(),
        ];
    }

    /** "Windows PC", "Chrome" for the Access & Device Information row. */
    public static function device(?string $ua): array
    {
        [$device, $browser] = AdminMembershipStatusController::parseUserAgent($ua);

        return [$device, $browser ? preg_replace('/\s+[\d.]+$/', '', $browser) : null];
    }

    /** "Permanent" => null, "24 Hours" => +24h, "7 Days" => +7d ... */
    public static function banExpiry(string $type): ?\Illuminate\Support\Carbon
    {
        if (! preg_match('/(\d+)\s*(minute|hour|day|week|month|year)/i', $type, $m)) {
            return null;
        }
        $n = (int) $m[1];

        return match (strtolower($m[2])) {
            'minute' => now()->addMinutes($n),
            'hour' => now()->addHours($n),
            'day' => now()->addDays($n),
            'week' => now()->addWeeks($n),
            'month' => now()->addMonths($n),
            default => now()->addYears($n),
        };
    }
}
