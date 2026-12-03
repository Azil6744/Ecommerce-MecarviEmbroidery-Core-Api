<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderVerification;
use App\Models\UserNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Rules of order verification. While a verification is not passed its order is on hold, documents are private
 * files, and staff notes stay with staff.
 */
class OrderVerificationService
{
    public const OPEN = ['pending', 'action_required', 'pending_documents', 'reviewing', 'submitted', 'under_review'];

    public const PASSED = ['verified', 'completed', 'cleared'];

    /** Not passed: the order may not be produced or shipped. */
    public const BLOCKING = ['pending', 'action_required', 'pending_documents', 'reviewing', 'submitted', 'under_review', 'declined', 'expired'];

    private const HOLDABLE = ['pending', 'payment_pending', 'confirmed', 'processing', 'proof_ready', 'proof_revision', 'approved', 'order_proof_required', 'order_proof_sent', 'awaiting_proof_approval', 'in_production', 'production_complete', 'quality_control', 'preparing_for_shipment', 'on_hold'];

    private const STOPPED_STATUSES = ['confirmed', 'processing', 'approved', 'order_proof_required', 'order_proof_sent', 'awaiting_proof_approval', 'in_production', 'production_complete', 'quality_control', 'preparing_for_shipment', 'partially_fulfilled', 'ready_for_pickup', 'picked_up', 'shipped', 'in_transit', 'out_for_delivery', 'delivery_exception', 'delivered', 'completed'];

    private static bool $internal = false;

    public static function assertCanStart(EcommerceOrder $order): void
    {
        if ($order->is_replacement) {
            throw new OrderRuleException('A replacement order cannot be sent for verification. Use its replacement request.');
        }
        if (! in_array(strtolower((string) $order->status), self::HOLDABLE, true)) {
            throw new OrderRuleException('This order is "' . str_replace('_', ' ', (string) $order->status) . '", so it can no longer be held for verification.');
        }
    }

    public static function hold(EcommerceOrder $order): void
    {
        if ($order->status === 'on_hold' || ! in_array(strtolower((string) $order->status), self::HOLDABLE, true)) {
            return;
        }
        self::internally(fn () => $order->update([
            'status' => 'on_hold',
            'metadata' => array_merge((array) ($order->metadata ?? []), ['status_before_hold' => $order->status]),
        ]));
    }

    public static function release(EcommerceOrder $order): void
    {
        if ($order->status !== 'on_hold') {
            return;
        }
        $meta = (array) ($order->metadata ?? []);
        $status = $meta['status_before_hold'] ?? 'processing';
        unset($meta['status_before_hold']);
        self::internally(fn () => $order->update(['status' => $status === 'on_hold' ? 'processing' : $status, 'metadata' => $meta]));
    }

    /** Called before an order changes status, from the admin screen and from the model. */
    public static function assertNotHeld(EcommerceOrder $order, string $to): void
    {
        if (self::$internal || ! in_array(strtolower($to), self::STOPPED_STATUSES, true) || strtolower($to) === strtolower((string) $order->getOriginal('status'))) {
            return;
        }
        $open = EcommerceOrderVerification::where('order_id', $order->id)->whereIn('status', self::BLOCKING)->latest('id')->first();
        if ($open) {
            throw new OrderRuleException($open->status === 'declined'
                ? 'Verification of this order was declined, so it cannot be processed. Cancel or refund the order.'
                : 'This order is on hold until its verification is approved.');
        }
    }

    public static function placeholder(string $name, string $id): array
    {
        $lower = strtolower($name);

        return [
            'id' => $id,
            'name' => $name,
            'category' => $name,
            'type' => str_contains($lower, 'card') ? 'card' : (preg_match('/\b(id|passport|license|licence)\b/', $lower) ? 'id' : 'document'),
            'status' => 'pending',
        ];
    }

    /** Required documents that have no accepted or submitted file yet. */
    public static function missing(EcommerceOrderVerification $v, ?array $documents = null): array
    {
        $documents ??= (array) ($v->submitted_documents ?? []);

        return array_values(array_filter((array) ($v->required_documents ?? []), function ($required) use ($documents) {
            foreach ($documents as $doc) {
                $same = strcasecmp((string) ($doc['category'] ?? ''), $required) === 0 || stripos((string) ($doc['name'] ?? ''), $required) === 0;
                if ($same && in_array($doc['status'] ?? '', ['submitted', 'verified'], true) && ! empty($doc['path'] ?? $doc['file_url'] ?? null)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Documents with a link that works for 30 minutes. The stored path never leaves the server. */
    public static function documents(EcommerceOrderVerification $v): array
    {
        return array_map(function ($doc) use ($v) {
            if (! empty($doc['path'])) {
                $doc['file_url'] = url(URL::temporarySignedRoute('order-verification.document', now()->addMinutes(30), [
                    'verification' => $v->id, 'document' => $doc['id'],
                ], false));
            }
            unset($doc['path']);

            return $doc;
        }, array_values((array) ($v->submitted_documents ?? [])));
    }

    public static function file(EcommerceOrderVerification $v, string $documentId)
    {
        $doc = collect((array) ($v->submitted_documents ?? []))->firstWhere('id', $documentId);
        $path = $doc['path'] ?? null;
        if (! $path || ! Storage::disk('local')->exists($path)) {
            throw new OrderRuleException('Document not found.', 404);
        }

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    /** What the customer may see. */
    public static function customerPayload(EcommerceOrderVerification $v): array
    {
        $v->loadMissing('order.items.product');
        $data = collect($v->attributesToArray())->except(['internal_notes', 'flag_reason', 'risk_level', 'submitted_documents'])->all();
        $data['submitted_documents'] = self::documents($v);
        $data['missing_documents'] = self::missing($v);
        $data['can_upload'] = in_array($v->status, self::OPEN, true) && ! $v->deadline_at?->isPast();
        $data['order'] = $v->order ? [
            'id' => $v->order->id,
            'order_number' => $v->order->order_number,
            'status' => $v->order->status,
            'total_amount' => (float) $v->order->total_amount,
            'payment_method' => $v->order->payment_method,
            'created_at' => $v->order->created_at?->toIso8601String(),
            'items' => $v->order->items,
        ] : null;

        return $data;
    }

    public static function adminPayload(EcommerceOrderVerification $v): array
    {
        $v->loadMissing(['order.items.product', 'user']);

        return array_merge($v->toArray(), [
            'submitted_documents' => self::documents($v),
            'missing_documents' => self::missing($v),
            'is_open' => in_array($v->status, self::OPEN, true),
        ]);
    }

    /** Email and panel notification; a failure never breaks the action itself. */
    public static function notify(EcommerceOrderVerification $v, string $emailEvent, string $title, string $body, array $extra = []): void
    {
        $userId = $v->order?->user_id ?? $v->user_id;
        if ($userId) {
            try {
                UserNotification::create([
                    'user_id' => $userId,
                    'category' => 'orders',
                    'type' => $emailEvent,
                    'title' => $title,
                    'body' => $body,
                    'link' => '/order-verification',
                    'data' => ['verification_id' => $v->id, 'order_number' => $v->order_number, 'status' => $v->status],
                ]);
            } catch (\Throwable $e) {
                Log::warning('Verification notification failed: ' . $e->getMessage());
            }
        }
        try {
            app(EmailNotificationService::class)->sendVerificationEvent($emailEvent, $v, $extra);
        } catch (\Throwable $e) {
            Log::error("Verification email [{$emailEvent}] failed: " . $e->getMessage());
        }
    }

    /** Requests whose deadline passed. The order stays on hold until staff decide. */
    public static function expireOverdue(): int
    {
        $count = 0;
        $ids = EcommerceOrderVerification::whereIn('status', ['pending', 'action_required', 'pending_documents'])
            ->whereNotNull('deadline_at')->where('deadline_at', '<', now())->pluck('id');
        foreach ($ids as $id) {
            $v = EcommerceOrderVerification::find($id);
            $v->update([
                'status' => 'expired',
                'timeline' => self::timeline($v, 'Deadline Passed'),
                'internal_notes' => self::notes($v, 'Deadline passed without the required documents.'),
            ]);
            $v->order?->logActivity('verification_expired', 'Verification Deadline Passed', 'The verification documents were not received in time. The order stays on hold.', false, null);
            self::notify($v, 'order_verification_expired', "Verification deadline passed for {$v->order_number}", 'The documents were not received in time. Your order stays on hold. Please contact us.');
            $count++;
        }

        return $count;
    }

    public static function timeline(EcommerceOrderVerification $v, string $title): array
    {
        return array_merge(
            // Steps that were only planned are replaced by what really happened.
            array_values(array_filter((array) ($v->timeline ?? []), fn ($step) => ! empty($step['completed']))),
            [['title' => $title, 'date' => Carbon::now()->format('M d, Y • h:i A'), 'completed' => true]]
        );
    }

    public static function notes(EcommerceOrderVerification $v, string $text, ?string $actor = null): array
    {
        return array_merge((array) ($v->internal_notes ?? []), [($actor ?: 'System') . ' (' . Carbon::now()->format('M d, Y h:i A') . '): ' . $text]);
    }

    private static function internally(callable $work): void
    {
        self::$internal = true;
        try {
            $work();
        } finally {
            self::$internal = false;
        }
    }
}
