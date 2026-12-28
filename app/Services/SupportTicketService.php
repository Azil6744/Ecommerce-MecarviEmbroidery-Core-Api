<?php

namespace App\Services;

use App\Models\EcommerceTicket;
use App\Models\EcommerceTicketReply;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** The rules of a support ticket, shared by the customer panels, the admin ticket pages and the customer profile. */
class SupportTicketService
{
    public const STATUSES = ['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'];
    public const PRIORITIES = ['low', 'normal', 'high'];
    public const DONE = ['resolved', 'closed'];

    /** What the panels say is supported: JPG, PNG, PDF, DOC, DOCX up to 20 MB. */
    public const FILE_RULES = ['file', 'mimes:jpg,jpeg,png,pdf,doc,docx', 'max:20480'];

    public const FILE_MESSAGES = [
        'attachments.max' => 'You can add up to 10 files at a time.',
        'attachments.*.mimes' => 'Only JPG, PNG, PDF, DOC and DOCX files can be added.',
        'attachments.*.max' => 'Each file can be up to 20MB.',
        'attachments.*.uploaded' => 'The file could not be uploaded. Each file can be up to 20MB.',
    ];

    /** We aim to answer a customer within this many hours ("Target SLA" on the ticket page). */
    private const REPLY_TARGET_HOURS = 48;

    private const PANEL_TEXT = [
        'ticket_response' => ['New reply to your ticket', 'Our team replied to ticket %s.'],
        'ticket_response_reminder' => ['Your ticket is waiting for you', 'We are still waiting for your answer on ticket %s.'],
        'ticket_info_required' => ['More information needed', 'We need more information from you for ticket %s.'],
        'ticket_file' => ['New file on your ticket', 'Our team added a file to ticket %s.'],
        'ticket_escalated' => ['Ticket escalated', 'Ticket %s was passed to a senior member of our team.'],
        'ticket_resolved' => ['Ticket resolved', 'Ticket %s was marked as resolved.'],
        'ticket_closed' => ['Ticket closed', 'Ticket %s is now closed.'],
        'ticket_reopened' => ['Ticket reopened', 'Ticket %s is open again.'],
    ];

    /* ─── values ───────────────────────────────────────────── */

    public static function status(mixed $value): ?string
    {
        $key = str_replace([' ', '-'], '_', strtolower(trim((string) $value)));

        return in_array($key, self::STATUSES, true) ? $key : null;
    }

    /** Older tickets were saved with "Medium" or "Urgent"; the pages only know low, normal and high. */
    public static function priority(mixed $value): ?string
    {
        $key = strtolower(trim((string) $value));
        $key = ['medium' => 'normal', 'urgent' => 'high'][$key] ?? $key;

        return in_array($key, self::PRIORITIES, true) ? $key : null;
    }

    public static function priorityValues(string $priority): array
    {
        return ['normal' => ['normal', 'medium'], 'high' => ['high', 'urgent']][$priority] ?? [$priority];
    }

    public static function label(?string $value): string
    {
        return Str::title(str_replace(['_', '-'], ' ', (string) $value));
    }

    public static function nextNumber(): string
    {
        do {
            $number = 'SUP-' . now()->format('Y') . '-' . strtoupper(Str::random(6));
        } while (EcommerceTicket::where('ticket_number', $number)->exists());

        return $number;
    }

    /** 100 = done, otherwise how much of our reply time is left while the customer waits for us. */
    public static function health(EcommerceTicket $ticket): int
    {
        $status = self::status($ticket->status) ?: 'open';
        if (in_array($status, self::DONE, true)) {
            return 100;
        }
        if ($status === 'waiting_customer') {
            return 90;
        }
        $since = $ticket->last_customer_reply_at ?: $ticket->created_at;
        if (! $since || ($ticket->last_staff_reply_at && $ticket->last_staff_reply_at->gte($since))) {
            return 90;
        }

        return (int) max(10, round(90 - 80 * min(1, $since->diffInMinutes(now()) / (self::REPLY_TARGET_HOURS * 60))));
    }

    /* ─── changes ──────────────────────────────────────────── */

    /** The columns to save for a new status. */
    public function statusFields(EcommerceTicket $ticket, string $status): array
    {
        $done = in_array($status, self::DONE, true);

        return [
            'status' => $status,
            'closed_at' => $done ? ($ticket->closed_at && in_array($ticket->status, self::DONE, true) ? $ticket->closed_at : now()) : null,
        ];
    }

    /** Staff changed the status: saved, written in the history and shown to the customer. */
    public function changeStatus(EcommerceTicket $ticket, string $status, ?User $staff): bool
    {
        $from = self::status($ticket->status);
        if ($from === $status) {
            return false;
        }
        $fields = $this->statusFields($ticket, $status);
        // The history comes first: the email about this change names who made it.
        $this->log($ticket, $staff?->id, $status === 'closed' ? 'closed' : 'status_changed', $status === 'closed' ? 'Ticket closed' : 'Status changed',
            $status === 'closed' ? 'Support closed the ticket.' : 'Status changed to ' . self::label($status) . '.');
        $ticket->update($fields);

        $event = match (true) {
            $status === 'waiting_customer' => 'ticket_info_required',
            $status === 'resolved' => 'ticket_resolved',
            $status === 'closed' => 'ticket_closed',
            in_array($from, self::DONE, true) => 'ticket_reopened',
            default => null,
        };
        if ($event) {
            $this->notifyPanel($ticket, $event);
        }

        return true;
    }

    /** A reply from our team. A ticket that is already done stays done; otherwise it is the customer's turn. */
    public function staffReply(EcommerceTicket $ticket, User $staff, string $message, array $files = [], ?string $status = null): EcommerceTicketReply
    {
        $reply = $ticket->replies()->create([
            'user_id' => $staff->id,
            'admin_reply' => true,
            'message' => $message,
        ]);
        $this->storeFiles($ticket, $files, $staff->id, $reply->id);

        $fields = ['last_staff_reply_at' => now()];
        $status = $status ?: (in_array(self::status($ticket->status), self::DONE, true) ? null : 'waiting_customer');
        if ($status) {
            $fields += $this->statusFields($ticket, $status);
        }
        $ticket->update($fields);

        $this->log($ticket, $staff->id, 'staff_reply', 'Support replied', Str::limit($message, 140));
        $this->notifyPanel($ticket, 'ticket_response', 'reply-' . $reply->id);

        return $reply;
    }

    /** A customer's answer brings a waiting or finished ticket back to us; work in progress stays in progress. */
    public function customerReply(EcommerceTicket $ticket, User $customer, string $message, array $files = []): EcommerceTicketReply
    {
        $reply = $ticket->replies()->create([
            'user_id' => $customer->id,
            'admin_reply' => false,
            'message' => $message,
        ]);
        $this->storeFiles($ticket, $files, $customer->id, $reply->id);

        $fields = ['last_customer_reply_at' => now()];
        if (self::status($ticket->status) !== 'in_progress') {
            $fields += $this->statusFields($ticket, 'open');
        }
        $ticket->update($fields);
        $this->log($ticket, $customer->id, 'customer_reply', 'Customer replied', Str::limit($message, 140));

        return $reply;
    }

    /** @param UploadedFile[] $files */
    public function storeFiles(EcommerceTicket $ticket, array $files, ?int $userId, ?int $replyId = null): Collection
    {
        return collect($files)->filter(fn ($f) => $f instanceof UploadedFile)->values()->map(fn (UploadedFile $file) => $ticket->attachments()->create([
            'ecommerce_ticket_reply_id' => $replyId,
            'user_id' => $userId,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'path' => $file->store('ticket-attachments/' . $ticket->id, 'public'),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize() ?: 0,
        ]));
    }

    public function log(EcommerceTicket $ticket, ?int $userId, string $type, string $title, ?string $description = null): void
    {
        $ticket->activities()->create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'description' => $description,
        ]);
    }

    /** The bell in the customer's panel. */
    public function notifyPanel(EcommerceTicket $ticket, string $event, ?string $once = null): void
    {
        if (! $ticket->user_id || ! isset(self::PANEL_TEXT[$event])) {
            return;
        }
        try {
            $row = [
                'user_id' => $ticket->user_id,
                'category' => 'support_tickets',
                'type' => $event,
                'title' => self::PANEL_TEXT[$event][0],
                'body' => sprintf(self::PANEL_TEXT[$event][1], $ticket->ticket_number),
                'link' => '/support-tickets/' . $ticket->id,
                'data' => ['ticket_id' => $ticket->id, 'ticket_number' => $ticket->ticket_number, 'status' => $ticket->status],
            ];
            $once
                ? UserNotification::firstOrCreate(['dedupe_key' => "ticket-{$ticket->id}-{$event}-{$once}"], $row)
                : UserNotification::create($row);
        } catch (\Throwable $e) {
            Log::warning('Ticket panel notification failed: ' . $e->getMessage());
        }
    }
}
