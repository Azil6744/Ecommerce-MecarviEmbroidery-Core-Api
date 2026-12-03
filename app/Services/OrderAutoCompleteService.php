<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use Illuminate\Support\Facades\Log;

/**
 * Moves delivered orders to "completed" a few days after delivery, so returns, replacements,
 * reviews and reports open without staff having to change every order by hand.
 * Replacement orders are left alone: they finish through their replacement request.
 */
class OrderAutoCompleteService
{
    public static function days(): int
    {
        return max(1, (int) config('services.orders.auto_complete_days', 3));
    }

    public static function run(): int
    {
        $cutoff = now()->subDays(self::days());
        $done = 0;

        EcommerceOrder::query()
            ->whereRaw('LOWER(status) = ?', ['delivered'])
            ->where(fn ($q) => $q->where('is_replacement', false)->orWhereNull('is_replacement'))
            ->where(function ($q) use ($cutoff) {
                $q->where('delivered_at', '<=', $cutoff)
                    ->orWhere(fn ($q) => $q->whereNull('delivered_at')->where('updated_at', '<=', $cutoff));
            })
            ->orderBy('id')
            ->chunkById(100, function ($orders) use (&$done) {
                foreach ($orders as $order) {
                    try {
                        // Commission and loyalty points follow the status change in the order model.
                        $order->update(['status' => 'completed']);
                        $order->recordStatusEvent('completed', 'Order completed automatically', self::days() . ' days after delivery', null);
                        $done++;
                    } catch (\Throwable $e) {
                        Log::warning("Order {$order->order_number} was not auto-completed: " . $e->getMessage());
                    }
                }
            });

        return $done;
    }
}
