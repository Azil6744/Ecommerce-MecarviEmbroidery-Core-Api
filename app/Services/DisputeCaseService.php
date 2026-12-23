<?php

namespace App\Services;

use App\Models\EcommerceDispute;
use App\Models\EcommerceDisputeActivity;
use App\Models\EcommerceDisputeMessage;
use App\Models\User;
use App\Support\ConversationMessageContent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Disputes Management (admin, 2026-12-16 mockups): activity log, status changes with their emails,
 * and the payloads of the Disputes page cards and the Dispute Details popup.
 */
class DisputeCaseService
{
    /** Attachments on messages, internal notes and resolutions: JPG, PNG, PDF, DOC, XLS, 10 MB each. */
    public const FILE_MIMES = 'jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx';
    public const FILE_MAX_KB = 10240;
    public const MAX_FILES = 5;

    /** Customer email sent when a case moves to a status (none for routine internal ones). */
    private const STATUS_EMAIL = [
        'Open' => 'dispute_reopened',
        'Awaiting Customer Response' => 'dispute_info_required',
        'Escalated' => 'dispute_escalated',
        'Resolved' => 'dispute_resolved',
        'Denied' => 'dispute_denied',
        'Completed' => 'dispute_closed',
        'Cancelled' => 'dispute_cancelled',
    ];

    private const STATUS_TEXT = [
        'Open' => 'Dispute was reopened.',
        'Under Review' => 'Dispute was assigned for review.',
        'Awaiting Customer Response' => 'Waiting for the customer to respond.',
        'Escalated' => 'Dispute was escalated.',
        'Resolution In Progress' => 'Resolution is being processed.',
        'Resolved' => 'Dispute was resolved.',
        'Denied' => 'Dispute was denied.',
        'Completed' => 'Dispute was completed.',
        'Cancelled' => 'Dispute was cancelled.',
    ];

    /* ─── activity ─────────────────────────────────────────── */

    public function log(EcommerceDispute $dispute, string $event, string $title, ?string $description = null, string $role = 'system', ?string $name = null, ?string $department = null, ?string $status = null): EcommerceDisputeActivity
    {
        return EcommerceDisputeActivity::create([
            'ecommerce_dispute_id' => $dispute->id,
            'event' => $event,
            'status' => $status,
            'title' => $title,
            'description' => $description,
            'actor_role' => $role,
            'actor_name' => $name ?: ($role === 'system' ? 'System' : null),
            'actor_department' => $department,
        ]);
    }

    public function logSubmitted(EcommerceDispute $dispute): void
    {
        $this->log($dispute, 'submitted', 'Dispute Submitted', "Dispute {$dispute->dispute_number} was created.", 'customer', $dispute->customer_name ?: 'Customer', null, 'Open');
    }

    public function logCustomerResponse(EcommerceDispute $dispute, ?string $text = null): void
    {
        $this->log($dispute, 'customer_response', 'Customer Response', $this->excerpt($text) ?: 'Customer replied to the dispute.', 'customer', $dispute->customer_name ?: 'Customer');
    }

    /**
     * Moves the case to a status, logs it and emails the customer.
     * `$customerNote` is what the email shows; nothing happens when the status is unchanged.
     */
    public function changeStatus(EcommerceDispute $dispute, string $status, ?User $actor, ?string $customerNote = null, ?string $description = null): bool
    {
        $previous = $dispute->status;
        if ($previous === $status) {
            return false;
        }

        $dispute->status = $status;
        if ($customerNote !== null && trim($customerNote) !== '') {
            $dispute->admin_notes = trim($customerNote);
        }
        $dispute->save();

        $this->log(
            $dispute,
            'status',
            $status,
            $description ?: (self::STATUS_TEXT[$status] ?? "Dispute status changed to {$status}."),
            $actor ? 'admin' : 'system',
            $actor?->name,
            $actor ? $this->department($actor) : null,
            $status,
        );

        if ($dispute->order && method_exists($dispute->order, 'recordStatusEvent')) {
            try {
                $dispute->order->recordStatusEvent(
                    'dispute_' . strtolower(str_replace(' ', '_', $status)),
                    'Dispute #' . $dispute->dispute_number . ' status updated to ' . $status,
                    $customerNote
                );
            } catch (\Throwable $e) {
                Log::warning('Dispute order event failed: ' . $e->getMessage());
            }
        }

        $closed = array_merge(['Resolved'], EcommerceDispute::FINAL_STATUSES);
        $key = self::STATUS_EMAIL[$status] ?? null;
        // Leaving a closed status for a working one is a reopened case; "Open" from another open status is routine.
        if (in_array($previous, $closed, true) && ! in_array($status, $closed, true) && $status !== 'Escalated') {
            $key = 'dispute_reopened';
        } elseif ($status === 'Open') {
            $key = null;
        }
        if ($key) {
            // Closing right after the decision was sent does not need a second email.
            $this->notify($dispute, $key, $customerNote, [], $key === 'dispute_closed' ? ['unless_sent' => ['dispute_resolved', 'dispute_denied']] : []);
        }

        return true;
    }

    /** Sends a dispute email; a "Notification Sent" entry is logged when it actually went out. */
    public function notify(EcommerceDispute $dispute, string $eventKey, ?string $note = null, array $extra = [], array $options = []): void
    {
        $this->notifyPanel($dispute, $eventKey, $options['once'] ?? null);

        try {
            $results = app(EmailNotificationService::class)->sendDisputeEvent($eventKey, $dispute, [
                'notes' => (string) $note,
                'resolution_notes' => (string) $note,
            ] + $extra, $options + ['activity' => false]);
            $sent = collect(is_array($results) ? $results : [$results])
                ->contains(fn ($r) => is_object($r) && ($r->status ?? null) === 'sent');
            if ($sent) {
                $what = match ($eventKey) {
                    'dispute_resolved' => 'Resolution confirmation sent to customer.',
                    'dispute_closed' => 'Dispute closure notice sent to customer.',
                    'dispute_info_required' => 'Request for more information sent to customer.',
                    'dispute_response' => 'Reply sent to customer.',
                    'dispute_response_reminder' => 'Response reminder sent to customer.',
                    'dispute_opened', 'dispute_submitted' => 'Dispute confirmation sent to customer.',
                    default => 'Status update sent to customer.',
                };
                $this->log($dispute, 'notification', 'Notification Sent', $what);
            }
        } catch (\Throwable $e) {
            Log::error("Dispute notification [{$eventKey}] failed: " . $e->getMessage());
        }
    }

    /* ─── customer view ────────────────────────────────────── */

    /** One message as the customer sees it: plain text and file links, no internal fields. */
    public function customerMessage(EcommerceDisputeMessage $m): array
    {
        $files = is_array($m->attachments) ? $m->attachments : ConversationMessageContent::legacyAttachments($m->body);

        return [
            'id' => $m->id,
            'sender_type' => $m->sender_type,
            'sender_name' => $m->sender_name,
            'body' => ConversationMessageContent::plain($m->body),
            'attachments' => array_values(array_map(fn ($f) => [
                'name' => $f['name'] ?? 'File',
                'size' => $f['size'] ?? null,
                'type' => $f['type'] ?? null,
                // Relative, so the customer's own site serves it.
                'url' => ! empty($f['path']) ? '/storage/' . $f['path'] : ($f['url'] ?? null),
            ], $files)),
            'created_at' => optional($m->created_at)->toIso8601String(),
        ];
    }

    /**
     * The customer's conversation. Once a case is decided, the decision our team wrote for the customer
     * is part of it (built from the saved resolution, so later edits show and nothing is stored twice).
     */
    public function customerThread(EcommerceDispute $dispute, iterable $messages): array
    {
        $rows = collect($messages)->map(fn ($m) => $this->customerMessage($m));

        if ($dispute->resolution_type && in_array($dispute->status, ['Resolved', 'Denied', 'Completed'], true)) {
            $facts = $dispute->resolution_type;
            if ((float) $dispute->resolution_amount > 0) {
                $facts .= ' - $' . number_format((float) $dispute->resolution_amount, 2);
                $facts .= $dispute->refund_method ? " ({$dispute->refund_method})" : '';
            }
            $rows->push([
                'id' => 'resolution',
                'sender_type' => EcommerceDisputeMessage::SENDER_ADMIN,
                'sender_name' => 'Mecarvi Support',
                'body' => trim("Resolution: {$facts}\n" . $dispute->resolution_message),
                'attachments' => [],
                'created_at' => optional($dispute->resolution_updated_at ?: $dispute->updated_at)->toIso8601String(),
            ]);
        }

        return $rows->sortBy(fn ($r) => strtotime((string) $r['created_at']))->values()->all();
    }

    /** What the customer reads in their panel's notification list. */
    private const PANEL_TEXT = [
        'dispute_response' => ['New reply to your dispute', 'Our team replied to dispute %s.'],
        'dispute_response_reminder' => ['Your dispute is waiting for you', 'We are still waiting for your answer on dispute %s.'],
        'dispute_info_required' => ['More information needed', 'We need more information from you for dispute %s.'],
        'dispute_escalated' => ['Dispute escalated', 'Dispute %s was passed to a senior member of our team.'],
        'dispute_resolved' => ['Dispute resolved', 'A decision was made on dispute %s.'],
        'dispute_denied' => ['Dispute denied', 'We reviewed dispute %s and could not approve it.'],
        'dispute_closed' => ['Dispute closed', 'Dispute %s is now closed.'],
        'dispute_cancelled' => ['Dispute cancelled', 'Dispute %s was cancelled.'],
        'dispute_reopened' => ['Dispute reopened', 'Dispute %s is open again.'],
    ];

    private function notifyPanel(EcommerceDispute $dispute, string $eventKey, ?string $once = null): void
    {
        $userId = $dispute->user_id ?: $dispute->order?->user_id;
        if (! $userId || ! isset(self::PANEL_TEXT[$eventKey])) {
            return;
        }
        try {
            $row = [
                'user_id' => $userId,
                'category' => 'disputes',
                'type' => $eventKey,
                'title' => self::PANEL_TEXT[$eventKey][0],
                'body' => sprintf(self::PANEL_TEXT[$eventKey][1], $dispute->dispute_number),
                'link' => '/order-disputes?dispute_number=' . urlencode($dispute->dispute_number),
                'data' => ['dispute_id' => $dispute->id, 'dispute_number' => $dispute->dispute_number, 'status' => $dispute->status],
            ];
            if ($once) {
                \App\Models\UserNotification::firstOrCreate(['dedupe_key' => "dispute-{$dispute->id}-{$eventKey}-{$once}"], $row);
            } else {
                \App\Models\UserNotification::create($row);
            }
        } catch (\Throwable $e) {
            Log::warning('Dispute panel notification failed: ' . $e->getMessage());
        }
    }

    /* ─── files ────────────────────────────────────────────── */

    public static function fileRules(string $key = 'files'): array
    {
        return [
            $key => ['nullable', 'array', 'max:' . self::MAX_FILES],
            $key . '.*' => ['file', 'mimes:' . self::FILE_MIMES, 'max:' . self::FILE_MAX_KB],
        ];
    }

    /** @param UploadedFile[] $files */
    public function storeFiles(array $files, EcommerceDispute $dispute): array
    {
        $out = [];
        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }
            $path = $file->store('dispute-attachments/' . $dispute->id, 'public');
            $mime = $file->getClientMimeType() ?: 'application/octet-stream';
            $bytes = (int) ($file->getSize() ?: 0);
            $out[] = [
                'name' => $file->getClientOriginalName(),
                'size' => ConversationMessageContent::formatSize($bytes),
                'bytes' => $bytes,
                'type' => str_starts_with($mime, 'image/') ? 'image' : (str_contains($mime, 'pdf') ? 'pdf' : 'document'),
                'mime' => $mime,
                'path' => $path,
                'url' => asset('storage/' . $path),
            ];
        }

        return $out;
    }

    /* ─── payloads ─────────────────────────────────────────── */

    public function card(EcommerceDispute $d): array
    {
        $info = $this->information($d);

        return [
            'id' => $d->id,
            'dispute_number' => $d->dispute_number,
            'status' => EcommerceDispute::normalizeStatus($d->status),
            'customer_name' => $this->customerName($d),
            'customer_email' => $this->customerEmail($d),
            'submitted_at' => optional($d->created_at)->toIso8601String(),
            'dispute_type' => $info['dispute_type'],
            'reason' => $info['issue_type'],
            'description' => $this->description($d),
            'amount' => $d->amount !== null ? (float) $d->amount : null,
            'order_number' => $d->order_number,
        ];
    }

    public function detail(EcommerceDispute $d): array
    {
        $d->loadMissing(['order.transactions', 'messages', 'activities', 'user']);

        $messages = $d->messages->sortBy('created_at')->values();
        $present = fn (EcommerceDisputeMessage $m) => [
            'id' => $m->id,
            'sender_type' => $m->sender_type,
            'sender_name' => $m->sender_name ?: ($m->sender_type === 'admin' ? 'Mecarvi Support' : $this->customerName($d)),
            'sender_department' => $m->sender_department,
            'body' => $m->body_html ?: ConversationMessageContent::body($m->body),
            'attachments' => array_values(is_array($m->attachments) ? $m->attachments : ConversationMessageContent::legacyAttachments($m->body)),
            'created_at' => optional($m->created_at)->toIso8601String(),
        ];

        $activities = $d->activities->sortByDesc(fn ($a) => [$a->created_at?->getTimestamp() ?? 0, $a->id])->values();

        return array_merge($this->card($d), [
            'information' => $this->information($d),
            'evidence' => array_values(array_filter((array) ($d->evidence ?? []))),
            'messages' => $messages->where('is_internal', false)->map($present)->values(),
            'notes' => $messages->where('is_internal', true)->sortByDesc('created_at')->map($present)->values(),
            'activity' => $activities->map(fn ($a) => [
                'id' => $a->id,
                'event' => $a->event,
                'title' => $a->title,
                'description' => $a->description,
                'actor_role' => $a->actor_role,
                'actor_name' => $a->actor_name,
                'actor_department' => $a->actor_department,
                'created_at' => optional($a->created_at)->toIso8601String(),
            ])->values(),
            'timeline' => $this->timeline($d),
            'resolution' => $d->resolution_type ? [
                'type' => $d->resolution_type,
                'status' => $d->resolution_status,
                'date' => optional($d->resolution_date)->toDateString(),
                'amount' => $d->resolution_amount !== null ? (float) $d->resolution_amount : null,
                'refund_method' => $d->refund_method,
                'message' => $d->resolution_message,
                'notes' => $d->resolution_notes,
                'files' => array_values((array) ($d->resolution_files ?? [])),
                'updated_by' => $d->resolved_by,
                'updated_at' => optional($d->resolution_updated_at)->toIso8601String(),
            ] : null,
        ]);
    }

    /** Dispute Information box: stored values first, then what the linked order knows. Unknown = null (shown as a dash). */
    public function information(EcommerceDispute $d): array
    {
        $order = $d->order;
        $meta = $order && is_array($order->metadata) ? $order->metadata : [];
        $answers = is_array($d->answers) ? $d->answers : [];

        $typeName = $d->dispute_type_name ?: $d->type;
        $reason = $d->reason
            ?: $this->answer($answers, ['reason', 'issue_type', 'issue', 'problem'])
            ?: (($d->type && $d->type !== $typeName) ? $d->type : null)
            ?: ($d->expected_resolution === 'Not specified' ? null : $d->expected_resolution);

        $transactionId = $d->transaction_id;
        if (! $transactionId && $order) {
            $txn = $order->relationLoaded('transactions') || method_exists($order, 'transactions')
                ? $order->transactions->firstWhere('type', 'order')
                : null;
            $transactionId = $txn?->gateway_reference
                ?: ($meta['transaction_id'] ?? $meta['payment_intent_id'] ?? $meta['payment_intent'] ?? $meta['charge_id'] ?? null);
        }

        $payment = $d->payment_method;
        if (! $payment && $order) {
            $last4 = $meta['card_last_four'] ?? $meta['card_last4'] ?? null;
            $method = $order->payment_method ? ucwords(str_replace(['_', '-'], ' ', (string) $order->payment_method)) : null;
            if ($last4) {
                $payment = trim(($meta['card_brand'] ?? $method ?? 'Card') . " (••••{$last4})");
            } else {
                $payment = $method;
            }
        }

        return [
            'category' => $d->category ?: ($d->order_number ? 'Order' : null),
            'dispute_type' => $typeName ?: null,
            'issue_type' => $reason ?: null,
            'related_to' => $d->related_to ?: ($d->order_number ? 'Order #' . $d->order_number : null),
            'transaction_id' => $transactionId ?: null,
            'transaction_date' => $d->transaction_date
                ? $d->transaction_date->toDateString()
                : ($order?->created_at ? Carbon::parse($order->created_at)->toDateString() : null),
            'payment_method' => $payment ?: null,
            'amount' => $d->amount !== null ? (float) $d->amount : null,
        ];
    }

    /** Dispute Timeline: Submitted → Under Review → Resolution In Progress → Resolved / Denied → Completed. */
    public function timeline(EcommerceDispute $d): array
    {
        $rank = fn (?string $s) => match ($s) {
            'Under Review', 'Awaiting Customer Response', 'Escalated' => 1,
            'Resolution In Progress' => 2,
            'Resolved', 'Denied' => 3,
            'Completed' => 4,
            default => 0,
        };

        $statusRows = $d->activities->where('event', 'status')->sortBy(fn ($a) => [$a->created_at?->getTimestamp() ?? 0, $a->id]);
        $firstAt = function (array $statuses) use ($statusRows) {
            $row = $statusRows->first(fn ($a) => in_array($a->status, $statuses, true));
            return $row ? optional($row->created_at)->toIso8601String() : null;
        };

        // Cancelled cases keep the furthest step they reached.
        $current = $d->status === 'Cancelled'
            ? (int) $statusRows->map(fn ($a) => $rank($a->status))->max()
            : $rank($d->status);

        $outcome = $d->status === 'Denied' || ($d->status !== 'Resolved' && $statusRows->contains('status', 'Denied') && ! $statusRows->contains('status', 'Resolved'))
            ? 'Denied' : ($current >= 3 ? 'Resolved' : 'Resolved / Denied');

        $steps = [
            ['label' => 'Dispute Submitted', 'at' => optional($d->created_at)->toIso8601String()],
            ['label' => 'Under Review', 'at' => $firstAt(['Under Review', 'Awaiting Customer Response', 'Escalated'])],
            ['label' => 'Resolution In Progress', 'at' => $firstAt(['Resolution In Progress'])],
            ['label' => $outcome, 'at' => $firstAt(['Resolved', 'Denied'])],
            ['label' => 'Completed', 'at' => $firstAt(['Completed'])],
        ];

        foreach ($steps as $i => &$step) {
            $step['state'] = $i < $current || ($i === $current && $d->status === 'Completed')
                ? 'done'
                : ($i === $current ? 'current' : 'pending');
            if ($step['state'] === 'pending') {
                $step['at'] = null;
            }
        }
        unset($step);
        // The submitted step is always done; it is only "current" while nothing else has happened.
        if ($current === 0) {
            $steps[0]['state'] = 'done';
        }

        return $steps;
    }

    public function customerName(EcommerceDispute $d): string
    {
        return $d->customer_name ?: ($d->order?->customer_name ?: ($d->user?->name ?: 'Customer'));
    }

    public function customerEmail(EcommerceDispute $d): ?string
    {
        return $d->email ?: ($d->order?->customer_email ?: $d->user?->email);
    }

    /** Card / popup description: what the customer wrote, without raw file links. */
    public function description(EcommerceDispute $d): string
    {
        $text = (string) $d->description;
        $text = preg_replace('#(?:https?://\S+|/storage/\S+|disputes/evidence/\S+)#i', '[Attachment]', $text) ?? $text;

        return trim($text);
    }

    public function department(?User $user): ?string
    {
        $dept = $user?->department ?? null;
        if (is_object($dept)) {
            $dept = $dept->name ?? null;
        }
        $dept = is_string($dept) ? trim($dept) : null;

        return $dept !== '' ? $dept : null;
    }

    private function answer(array $answers, array $keys): ?string
    {
        foreach ($keys as $k) {
            $v = $answers[$k] ?? null;
            if (is_string($v) && trim($v) !== '' && ! str_starts_with($v, '/storage') && ! str_starts_with($v, 'http')) {
                return trim($v);
            }
        }

        return null;
    }

    private function excerpt(?string $text): ?string
    {
        $plain = ConversationMessageContent::plain($text);
        if ($plain === '') {
            return null;
        }

        return mb_strlen($plain) > 140 ? mb_substr($plain, 0, 137) . '…' : $plain;
    }
}
