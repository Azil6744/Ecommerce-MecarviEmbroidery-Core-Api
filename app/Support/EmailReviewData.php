<?php

namespace App\Support;

use App\Models\EcommerceReview;
use App\Services\ReviewRewardService;

/** The values of the "review submitted" email: the review, and what the customer got for it. */
final class EmailReviewData
{
    public static function values(EcommerceReview $review): array
    {
        $review->loadMissing('product');
        $item = $review->order_number
            ? $review->order()->with('items.product')->first()?->items->firstWhere('product_id', $review->product_id)
            : null;
        $points = $review->user_id ? ReviewRewardService::points($review) : 0;
        $coupon = $review->user_id ? ReviewRewardService::coupon($review) : null;
        $photo = EmailPhotos::thumb($review->product?->image_url, 300, 300);
        $rewards = $points > 0 || $coupon;

        return [
            'customer_name' => $review->getRawOriginal('customer_name') ?: $review->customer_name,
            'product_name' => $review->product?->name ?: ($item?->product_name ?: 'Your product'),
            'product_image' => $photo !== '' ? $photo : ($item ? EmailHoldData::photo($item) : ''),
            'item_options' => $item ? EmailHoldData::options($item) : '',
            'rating' => (string) $review->rating,
            'submitted_date' => EmailOrderData::day($review->created_at),
            'review_comment' => trim((string) ($review->comment ?: $review->title)),
            'review_photos' => array_values(array_filter(array_map(fn ($p) => EmailPhotos::thumb(is_array($p) ? ($p['url'] ?? null) : $p, 228, 164, true), array_slice((array) $review->images, 0, 4)))),
            'has_rewards' => $rewards ? '1' : '',
            'points_earned' => $points > 0 ? number_format($points) : '',
            'coupon_value' => $coupon ? '$' . rtrim(rtrim(number_format((float) $coupon->discount_value, 2), '0'), '.') : '',
            'coupon_code' => $coupon?->code ?? '',
            'coupon_expiry' => $coupon ? EmailOrderData::day($coupon->expires_at) : '',
            'wording' => $rewards ? null : [
                'Thank you for sharing your feedback. Your rewards are ready.' => 'Thank you for sharing your feedback.',
                'Rewards are earned for honest reviews, regardless of rating.' => '',
                '[View loyalty points]({{loyalty_url}})' => 'Discover something new for your next order.',
            ],
        ];
    }
}
