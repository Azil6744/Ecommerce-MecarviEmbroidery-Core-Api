<?php

namespace App\Services;

use App\Models\EcommerceCoupon;
use App\Models\EcommerceLoyaltyTransaction;
use App\Models\EcommerceReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** What a customer gets for an approved review: points for every review, and one coupon for the first one. */
final class ReviewRewardService
{
    public const COUPON_VALUE = 10;
    public const VALID_MONTHS = 1;

    /** The coupon for the first approved review of this customer; null when there is none to give. */
    public static function giveCoupon(EcommerceReview $review): ?EcommerceCoupon
    {
        $user = $review->user_id ? User::find($review->user_id) : null;
        if (! $user) {
            return null;
        }

        return DB::transaction(function () use ($review, $user) {
            User::whereKey($user->id)->lockForUpdate()->first(); // two approvals at the same time give one coupon
            $had = EcommerceCoupon::where('metadata->review_reward', true)->where('metadata->owner_user_id', $user->id)->exists()
                || EcommerceReview::where('user_id', $user->id)->where('id', '!=', $review->id)->whereRaw('LOWER(status) = ?', [EcommerceReview::STATUS_APPROVED])->exists();
            if ($had) {
                return null;
            }

            return EcommerceCoupon::create([
                'code' => self::newCode(),
                'title' => 'Review reward: $' . self::COUPON_VALUE . ' off the next order',
                'subtitle' => 'For ' . ($user->name ?: $user->email),
                'discount_type' => 'fixed',
                'discount_value' => self::COUPON_VALUE,
                'min_order_amount' => 0,
                'usage_limit' => 1,
                'used_count' => 0,
                'starts_at' => now(),
                'expires_at' => now()->addMonthsNoOverflow(self::VALID_MONTHS),
                'is_active' => true,
                'metadata' => [
                    'apply_scope' => 'all_products',
                    'apply_method' => 'code',
                    'per_customer_limit' => 1,
                    'review_reward' => true,
                    'review_id' => $review->id,
                    'owner_user_id' => $user->id,
                    'owner_email' => strtolower((string) $user->email),
                ],
            ]);
        });
    }

    /** Points that really were added for this review. */
    public static function points(EcommerceReview $review): int
    {
        return (int) EcommerceLoyaltyTransaction::where('user_id', $review->user_id)->where('reference_type', 'review')
            ->where('reference_id', (string) $review->id)->where('points', '>', 0)->sum('points');
    }

    public static function coupon(EcommerceReview $review): ?EcommerceCoupon
    {
        return EcommerceCoupon::where('metadata->review_reward', true)->where('metadata->review_id', $review->id)->first();
    }

    /** "REV10-K7M2", without letters and digits that look alike. */
    private static function newCode(): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = 'REV' . self::COUPON_VALUE . '-';
            for ($i = 0; $i < 4; $i++) {
                $code .= $letters[random_int(0, strlen($letters) - 1)];
            }
        } while (EcommerceCoupon::where('code', $code)->exists());

        return $code;
    }
}
