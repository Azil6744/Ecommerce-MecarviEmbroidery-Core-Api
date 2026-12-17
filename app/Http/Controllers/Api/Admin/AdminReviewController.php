<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceReview;
use App\Models\ModerationActivityLog;
use App\Services\Moderation\ModerationLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AdminReviewController extends Controller
{
    /**
     * Get all reviews with approval management
     */
    public function index(Request $request)
    {
        $query = EcommerceReview::with([
            'product.category',
            'user' => function ($q) {
                $q->withCount(['orders', 'reviews']);
            },
            'order.items',
        ]);

        if ($request->filled('status') && strtolower($request->status) !== 'all statuses' && strtolower($request->status) !== 'all') {
            $statusFilter = strtolower(trim((string) $request->status));
            if ($statusFilter === 'declined' || $statusFilter === 'rejected') {
                $query->whereRaw("LOWER(status) IN ('rejected', 'declined')");
            } else {
                $query->whereRaw('LOWER(status) = ?', [$statusFilter]);
            }
        }

        if ($request->filled('rating') && strtolower($request->rating) !== 'all ratings' && strtolower($request->rating) !== 'all') {
            $numRating = (int) $request->rating;
            if ($numRating > 0) {
                $query->where('rating', $numRating);
            }
        }

        if ($request->filled('search')) {
            $term = '%' . strtolower(trim((string) $request->search)) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(customer_name) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(COALESCE(title, \'\')) LIKE ?', [$term])
                  ->orWhereRaw('LOWER(COALESCE(comment, \'\')) LIKE ?', [$term])
                  ->orWhereHas('product', function ($pq) use ($term) {
                      $pq->whereRaw('LOWER(name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$term]);
                  });
            });
        }

        $stats = $this->computeStats();

        $perPage = (int) $request->get('per_page', 50);
        $reviews = $query->latest('id')->paginate($perPage);
        $reviews->getCollection()->each->makeVisible(EcommerceReview::PRIVATE_FIELDS);
        $this->attachHistory($reviews->getCollection());

        $res = $reviews->toArray();
        $res['stats'] = $stats;

        return response()->json($res);
    }

    /**
     * Get aggregate review stats
     */
    public function stats()
    {
        return response()->json($this->computeStats());
    }

    protected function computeStats(): array
    {
        $totalCount = EcommerceReview::count();
        $approvedCount = EcommerceReview::whereRaw('LOWER(status) = ?', ['approved'])->count();
        $pendingCount = EcommerceReview::whereRaw('LOWER(status) = ?', ['pending'])->count();
        $rejectedCount = EcommerceReview::whereRaw("LOWER(status) IN ('rejected', 'declined')")->count();
        $hiddenCount = EcommerceReview::whereRaw('LOWER(status) = ?', [EcommerceReview::STATUS_HIDDEN])->count();
        $avgRating = round((float) (EcommerceReview::avg('rating') ?: 5.0), 1);
        $positiveRate = $totalCount > 0
            ? round(((EcommerceReview::where('rating', '>=', 4)->count() / $totalCount) * 100), 1)
            : 100.0;

        return [
            'total_reviews' => $totalCount,
            'approved_reviews' => $approvedCount,
            'pending_reviews' => $pendingCount,
            'unapproved_reviews' => $pendingCount,
            'rejected_reviews' => $rejectedCount,
            'declined_reviews' => $rejectedCount,
            'hidden_reviews' => $hiddenCount,
            'average_rating' => $avgRating,
            'positive_rate' => $positiveRate,
        ];
    }

    /**
     * Review History for the admin Review Details popup: the status changes admins made,
     * oldest first, read from the moderation activity log.
     */
    protected function attachHistory($reviews): void
    {
        $ids = $reviews->pluck('id')->filter()->all();
        if (empty($ids) || ! Schema::hasTable('moderation_activity_logs')) {
            return;
        }

        $logs = ModerationActivityLog::query()
            ->where('feature', ModerationActivityLog::FEATURE_REVIEW)
            ->where('subject_type', 'review')
            ->whereIn('subject_id', $ids)
            ->where('action', 'like', 'status_%')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['subject_id', 'action', 'admin_name', 'created_at'])
            ->groupBy('subject_id');

        foreach ($reviews as $review) {
            $review->setAttribute('history', ($logs->get($review->id) ?? collect())->map(fn ($log) => [
                'status' => substr((string) $log->action, 7),
                'admin_name' => $log->admin_name,
                'at' => optional($log->created_at)->toIso8601String(),
            ])->values()->all());
        }
    }

    /**
     * Show review details
     */
    public function show(EcommerceReview $review)
    {
        $this->attachHistory(collect([$review]));

        return response()->json($review->makeVisible(EcommerceReview::PRIVATE_FIELDS)->load([
            'product.category',
            'user' => function ($q) {
                $q->withCount(['orders', 'reviews']);
            },
            'order.items',
        ]));
    }

    /**
     * Approve/reject review or update admin reply
     */
    public function approve(Request $request, EcommerceReview $review)
    {
        $request->validate([
            'status' => 'nullable|string|in:approved,rejected,declined,pending,hidden',
            'admin_reply' => 'nullable|string',
            'reply' => 'nullable|string',
        ]);

        $oldStatus = strtolower(trim((string) $review->status));
        $updates = [];

        if ($request->filled('status')) {
            $newStatus = strtolower(trim((string) $request->input('status')));
            if ($newStatus === 'declined') {
                $newStatus = EcommerceReview::STATUS_REJECTED;
            }
            $updates['status'] = $newStatus;
        }

        if ($request->has('admin_reply') || $request->has('reply')) {
            if ($missing = $this->missingReplyColumnsResponse($review)) {
                return $missing;
            }
            $replyText = trim((string) ($request->input('admin_reply') ?? $request->input('reply') ?? ''));
            $effectiveStatus = $updates['status'] ?? $oldStatus;
            if ($replyText !== '' && in_array($effectiveStatus, [EcommerceReview::STATUS_REJECTED, 'declined'], true)) {
                return response()->json(['message' => 'Declined reviews are not published, so they cannot be replied to.'], 422);
            }
            $updates['admin_reply'] = $replyText !== '' ? $replyText : null;
            $updates['admin_reply_at'] = $replyText !== '' ? now() : null;
        }

        if (! empty($updates)) {
            $review->update($updates);
        }

        if (isset($updates['status']) && $updates['status'] !== $oldStatus) {
            ModerationLogger::record($request, ModerationActivityLog::FEATURE_REVIEW, 'review', (int) $review->id,
                'status_' . $updates['status'], ['from' => $oldStatus, 'to' => $updates['status']], (int) $review->product_id ?: null);
        }
        if (array_key_exists('admin_reply', $updates)) {
            ModerationLogger::record($request, ModerationActivityLog::FEATURE_REVIEW, 'review', (int) $review->id,
                $updates['admin_reply'] === null ? 'reply_removed' : 'reply_saved', ['reply' => $updates['admin_reply']], (int) $review->product_id ?: null);
        }

        if (($updates['status'] ?? null) === EcommerceReview::STATUS_APPROVED && $oldStatus !== EcommerceReview::STATUS_APPROVED && $review->user_id) {
            try {
                $loyaltyUser = \App\Models\User::find($review->user_id);
                if ($loyaltyUser) {
                    \App\Services\LoyaltyService::awardActivity(
                        (int) $review->user_id,
                        'review',
                        'review_reward',
                        'Loyalty points for approved product review.',
                        'review',
                        (string) $review->id
                    );
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('AdminReviewController loyalty award failed: ' . $e->getMessage());
            }
        }

        return response()->json($review->fresh(['product', 'user'])->makeVisible(EcommerceReview::PRIVATE_FIELDS));
    }

    /**
     * Save admin reply to a customer review
     */
    public function reply(Request $request, EcommerceReview $review)
    {
        $validated = $request->validate([
            'admin_reply' => 'nullable|string',
            'reply' => 'nullable|string',
            'content' => 'nullable|string',
        ]);

        $replyText = trim((string) ($validated['admin_reply'] ?? $validated['reply'] ?? $validated['content'] ?? ''));

        if ($missing = $this->missingReplyColumnsResponse($review)) {
            return $missing;
        }

        $currentStatus = strtolower(trim((string) $review->status));
        if ($replyText !== '' && in_array($currentStatus, [EcommerceReview::STATUS_REJECTED, 'declined'], true)) {
            return response()->json(['message' => 'Declined reviews are not published, so they cannot be replied to.'], 422);
        }

        $review->forceFill([
            'admin_reply' => $replyText !== '' ? $replyText : null,
            'admin_reply_at' => $replyText !== '' ? now() : null,
        ])->save();

        $fresh = $review->fresh(['product', 'user']);
        if ((string) $fresh->admin_reply === $replyText) {
            ModerationLogger::record($request, ModerationActivityLog::FEATURE_REVIEW, 'review', (int) $review->id,
                $replyText === '' ? 'reply_removed' : 'reply_saved', ['reply' => $replyText !== '' ? $replyText : null], (int) $review->product_id ?: null);
        }
        if ((string) $fresh->admin_reply !== $replyText) {
            return response()->json([
                'success' => false,
                'message' => 'The reply could not be saved. Please try again.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Reply saved successfully.',
            'data' => $fresh->makeVisible(EcommerceReview::PRIVATE_FIELDS),
        ]);
    }

    /**
     * Admin replies used to be skipped silently (while still reporting success) when the
     * reply columns were missing. Fail loudly instead so the admin knows it was not saved.
     */
    protected function missingReplyColumnsResponse(EcommerceReview $review)
    {
        $table = $review->getTable();
        if (Schema::hasColumn($table, 'admin_reply') && Schema::hasColumn($table, 'admin_reply_at')) {
            return null;
        }

        \Illuminate\Support\Facades\Log::error('Admin review reply columns are missing on ' . $table . '. Run php artisan migrate.');

        return response()->json([
            'success' => false,
            'message' => 'Reply could not be saved: the reviews table is missing the admin reply columns. Run database migrations on the server.',
        ], 500);
    }

    /**
     * Delete review
     */
    public function destroy(Request $request, EcommerceReview $review)
    {
        ModerationLogger::record($request, ModerationActivityLog::FEATURE_REVIEW, 'review', (int) $review->id, 'deleted', [
            'customer' => $review->customer_name,
            'rating' => $review->rating,
            'title' => $review->title,
            'comment' => $review->comment,
            'status' => $review->status,
        ], (int) $review->product_id ?: null);
        $review->delete();
        return response()->json(['success' => true, 'message' => 'Review deleted successfully']);
    }
}
