<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceProductQuestion;
use App\Models\EcommerceProductQuestionReply;
use App\Models\EcommerceQaReport;
use App\Models\ModerationActivityLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Moderation\ContentFilter;
use App\Services\Moderation\ModerationLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Product questions & answers.
 *
 * - Only signed-in customers can ask, answer or report; identity always comes from the session.
 * - Questions and customer answers stay hidden until an admin approves them. Staff answers
 *   are published straight away (answering a pending question approves it).
 * - Admins can approve / hide / delete questions, edit staff answers, hide or delete any
 *   answer, and handle reports. Every admin action is written to the moderation log.
 */
class EcommerceProductQuestionController extends Controller
{
    private const STAFF_ROLES = ['super_admin', 'admin', 'editor'];

    private function isAdmin(?User $user): bool
    {
        return $user && method_exists($user, 'hasRole') && $user->hasRole(self::STAFF_ROLES);
    }

    /** Admin listing/moderation: an admin route used by an admin. */
    private function isAdminRequest(Request $request): bool
    {
        return $request->is('*admin/*') && $this->isAdmin($request->user());
    }

    private function log(Request $request, string $subjectType, int $subjectId, string $action, array $details = [], ?int $productId = null): void
    {
        ModerationLogger::record($request, ModerationActivityLog::FEATURE_QUESTION, $subjectType, $subjectId, $action, $details, $productId);
    }

    /** Replies a viewer may see: everything for admins, otherwise approved ones plus their own. */
    private function replyScope(bool $admin, ?User $viewer): \Closure
    {
        return function ($q) use ($admin, $viewer) {
            if (! $admin) {
                $q->where(function ($rq) use ($viewer) {
                    $rq->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED);
                    if ($viewer) {
                        $rq->orWhere('user_id', $viewer->id);
                    }
                });
            }
            $q->orderBy('created_at', 'asc');
        };
    }

    private function relations(bool $admin, ?User $viewer): array
    {
        $relations = [
            'replies' => $this->replyScope($admin, $viewer),
            'product.category',
            'product.previewAssets' => function ($q) {
                $q->where('is_active', true);
            },
        ];
        if ($admin) {
            $relations[] = 'user';
        }

        return $relations;
    }

    /**
     * Questions the signed-in customer asked (by account, or older ones by account email).
     * Replying to someone else's question never adds it to the replier's panel: other
     * customers can only answer from the product details page.
     */
    private function scopeOwned(Builder $query, User $user): void
    {
        $email = strtolower(trim((string) $user->email));
        $query->where(function ($q) use ($user, $email) {
            $q->where('user_id', $user->id);
            if ($email !== '') {
                $q->orWhere(function ($eq) use ($email) {
                    $eq->whereNull('user_id')->whereRaw('LOWER(customer_email) = ?', [$email]);
                });
            }
        });
    }

    /** Product summary shown in the Q&A popups and panel cards. */
    private function productCard(?Product $product): ?array
    {
        if (! $product) {
            return null;
        }

        $prices = [$product->effectiveUnitPrice()];
        foreach ((array) ($product->variants ?? []) as $variant) {
            if (is_array($variant) && isset($variant['price']) && is_numeric($variant['price']) && (float) $variant['price'] > 0) {
                $prices[] = round((float) $variant['price'], 2);
            }
        }
        $prices = array_values(array_filter($prices, fn ($p) => $p > 0));

        // Website static assets (e.g. /assets/images/...) are served by the storefront, not storage.
        $rawFirst = is_array($product->images) ? ($product->images[0] ?? null) : null;
        $image = is_string($rawFirst) && preg_match('#^/(assets|images)/#', $rawFirst) ? $rawFirst : $product->image_url;
        if (! $image) {
            $assets = $product->relationLoaded('previewAssets') ? $product->previewAssets : $product->previewAssets()->where('is_active', true)->get();
            $image = optional($assets->first(fn ($a) => ! empty($a->image_path)))->image_path;
        }

        $stock = $product->stock_quantity;
        $inStock = (bool) $product->is_digital || $stock === null || (int) $stock > 0;

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku ?: 'MEC-' . str_pad((string) $product->id, 3, '0', STR_PAD_LEFT),
            'image' => $image,
            'price_min' => $prices ? min($prices) : null,
            'price_max' => $prices ? max($prices) : null,
            'in_stock' => $inStock,
            'is_active' => (bool) $product->is_active,
        ];
    }

    /** Longest question or customer reply, in characters (the popups count to 500). */
    private const CUSTOMER_TEXT_MAX = 500;

    private function ownsQuestion(?User $user, EcommerceProductQuestion $question): bool
    {
        if (! $user) {
            return false;
        }
        if (! empty($question->user_id)) {
            return (int) $question->user_id === (int) $user->id;
        }
        $email = strtolower(trim((string) $user->email));

        return $email !== '' && $email === strtolower(trim((string) $question->customer_email));
    }

    /** Customer emails stay private outside the admin panel. */
    private function publicView($questions)
    {
        $hide = function ($question) {
            $question->makeHidden(['customer_email', 'normalized_question']);
        };
        if ($questions instanceof EcommerceProductQuestion) {
            $hide($questions);
        } else {
            collect($questions)->each($hide);
        }

        return $questions;
    }

    /**
     * Display a listing of the resource with advanced filtering, search, sorting and metrics.
     */
    public function index(Request $request)
    {
        $admin = $this->isAdminRequest($request);
        $user = $request->user();

        $query = EcommerceProductQuestion::with($this->relations($admin, $user));

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }

        // Answered / unanswered
        if ($request->filled('status') && $request->input('status') !== 'All Statuses' && strtolower((string) $request->input('status')) !== 'all') {
            $status = strtolower((string) $request->input('status'));
            if (in_array($status, ['answered', 'unanswered', 'closed'], true)) {
                $query->where('status', $status);
            } elseif ($admin && in_array($status, EcommerceProductQuestion::MODERATION_STATUSES, true)) {
                $query->where('moderation_status', $status);
            }
        }

        // Pending / approved / hidden (admin)
        if ($admin && $request->filled('moderation_status') && strtolower((string) $request->input('moderation_status')) !== 'all') {
            $moderation = strtolower((string) $request->input('moderation_status'));
            if (in_array($moderation, EcommerceProductQuestion::MODERATION_STATUSES, true)) {
                $query->where('moderation_status', $moderation);
            }
        }

        if ($request->filled('category') && $request->input('category') !== 'All Categories' && strtolower((string) $request->input('category')) !== 'all') {
            $categoryParam = $request->input('category');
            $query->whereHas('product.category', function ($q) use ($categoryParam) {
                if (is_numeric($categoryParam)) {
                    $q->where('id', $categoryParam);
                } else {
                    $q->whereRaw('LOWER(name) = ?', [strtolower((string) $categoryParam)])
                      ->orWhereRaw('LOWER(slug) = ?', [strtolower((string) $categoryParam)]);
                }
            });
        }

        if ($request->filled('search')) {
            $searchTerm = '%' . strtolower(trim((string) $request->input('search'))) . '%';
            $query->where(function ($q) use ($searchTerm, $admin) {
                $q->whereRaw('LOWER(question) LIKE ?', [$searchTerm])
                  ->orWhereRaw('LOWER(COALESCE(customer_name, \'\')) LIKE ?', [$searchTerm])
                  ->orWhereHas('product', function ($pq) use ($searchTerm) {
                      $pq->whereRaw('LOWER(name) LIKE ?', [$searchTerm])
                         ->orWhereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$searchTerm]);
                  });
                if ($admin) {
                    $q->orWhereRaw('LOWER(COALESCE(customer_email, \'\')) LIKE ?', [$searchTerm])
                      ->orWhereHas('replies', function ($rq) use ($searchTerm) {
                          $rq->whereRaw('LOWER(content) LIKE ?', [$searchTerm]);
                      });
                } else {
                    $q->orWhereHas('replies', function ($rq) use ($searchTerm) {
                        $rq->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED)
                           ->whereRaw('LOWER(content) LIKE ?', [$searchTerm]);
                    });
                }
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', Carbon::parse($request->input('date_from')));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', Carbon::parse($request->input('date_to')));
        }

        // Who may see what
        if ($request->boolean('my_questions') || $request->boolean('strict_user') || $request->has('user_id')) {
            // "My questions" in the customer panel: the signed-in customer's own, any state.
            if ($user) {
                $this->scopeOwned($query, $user);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (! $admin) {
            $query->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED);
        }

        $sortBy = $request->input('sort_by', 'newest');
        switch ($sortBy) {
            case 'oldest':
            case 'Oldest First':
                $query->orderBy('created_at', 'asc');
                break;
            case 'most_answers':
            case 'Most Answers':
                $query->withCount('replies')->orderBy('replies_count', 'desc');
                break;
            case 'unanswered_first':
            case 'Unanswered First':
                $query->orderByRaw("CASE WHEN status = 'unanswered' THEN 0 ELSE 1 END")
                      ->orderBy('created_at', 'desc');
                break;
            case 'pending_first':
            case 'Pending First':
                $query->orderByRaw("CASE WHEN moderation_status = 'pending' THEN 0 ELSE 1 END")
                      ->orderBy('created_at', 'desc');
                break;
            case 'newest':
            case 'Newest First':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $stats = $admin ? $this->computeStats() : $this->computePublicStats($request);

        if ($request->has('per_page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page', 9)));
            $paginated = $query->paginate($perPage);
            $items = $paginated->items();

            if ($admin) {
                $this->attachVerifiedBuyers(collect($items));
            }

            return response()->json([
                'success' => true,
                'data' => $admin ? $items : $this->publicView($items),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                ],
                'stats' => $stats,
            ]);
        }

        $questions = $query->get();
        if ($admin) {
            $this->attachVerifiedBuyers($questions);
        }

        return response()->json([
            'success' => true,
            'data' => $admin ? $questions : $this->publicView($questions),
            'stats' => $stats,
            'meta' => [
                'total' => $questions->count(),
            ],
        ]);
    }

    /**
     * Get standalone statistics for the admin dashboard cards.
     */
    public function stats(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => $this->isAdminRequest($request) ? $this->computeStats() : $this->computePublicStats($request),
        ]);
    }

    /** Statuses of orders that count as a purchase (same rule as reviews / product reports). */
    private const PURCHASED_ORDER_STATUSES = ['completed', 'complete'];

    /**
     * Admin listing: flag each question whose asker bought the product (a completed order with
     * that product, by account or account email). One orders query for the whole page.
     */
    private function attachVerifiedBuyers($questions): void
    {
        $questions = collect($questions);
        if ($questions->isEmpty()) {
            return;
        }

        $userIds = $questions->pluck('user_id')->filter()->unique()->values()->all();
        $emails = $questions->map(function ($q) {
            return strtolower(trim((string) ($q->customer_email ?: optional($q->user)->email)));
        })->filter()->unique()->values()->all();

        $keys = [];
        if ($userIds || $emails) {
            $statuses = implode(',', array_fill(0, count(self::PURCHASED_ORDER_STATUSES), '?'));
            $orders = EcommerceOrder::query()
                ->whereRaw("LOWER(status) IN ({$statuses})", self::PURCHASED_ORDER_STATUSES)
                ->where(function ($q) use ($userIds, $emails) {
                    if ($userIds) {
                        $q->whereIn('user_id', $userIds);
                    }
                    if ($emails) {
                        $placeholders = implode(',', array_fill(0, count($emails), '?'));
                        $q->orWhereRaw("LOWER(customer_email) IN ({$placeholders})", $emails);
                    }
                })
                ->with('items:id,order_id,product_id,product_sku')
                ->get(['id', 'user_id', 'customer_email']);

            foreach ($orders as $order) {
                $owners = array_filter([
                    $order->user_id ? 'u:' . $order->user_id : null,
                    $order->customer_email ? 'e:' . strtolower(trim((string) $order->customer_email)) : null,
                ]);
                foreach ($order->items as $item) {
                    foreach ($owners as $owner) {
                        if ($item->product_id) {
                            $keys[$owner . '|p:' . $item->product_id] = true;
                        }
                        if ($item->product_sku) {
                            $keys[$owner . '|s:' . strtolower((string) $item->product_sku)] = true;
                        }
                    }
                }
            }
        }

        foreach ($questions as $question) {
            $owners = array_filter([
                $question->user_id ? 'u:' . $question->user_id : null,
                ($email = strtolower(trim((string) ($question->customer_email ?: optional($question->user)->email)))) !== '' ? 'e:' . $email : null,
            ]);
            $sku = strtolower((string) optional($question->product)->sku);
            $verified = false;
            foreach ($owners as $owner) {
                if (isset($keys[$owner . '|p:' . $question->product_id]) || ($sku !== '' && isset($keys[$owner . '|s:' . $sku]))) {
                    $verified = true;
                    break;
                }
            }
            $question->setAttribute('is_verified_buyer', $verified);
        }

        // Average approved review rating per product (shown in the Edit Admin Response popup).
        $productIds = $questions->pluck('product_id')->filter()->unique()->map(fn ($id) => (string) $id)->values()->all();
        $ratings = $productIds
            ? \App\Models\EcommerceReview::query()
                ->whereIn('product_id', $productIds)
                ->whereRaw('LOWER(status) = ?', ['approved'])
                ->groupBy('product_id')
                ->selectRaw('product_id, AVG(rating) as avg_rating, COUNT(*) as review_count')
                ->get()
                ->keyBy(fn ($row) => (string) $row->product_id)
            : collect();
        foreach ($questions as $question) {
            $row = $ratings->get((string) $question->product_id);
            $question->setAttribute('product_rating', $row ? round((float) $row->avg_rating, 1) : null);
            $question->setAttribute('product_review_count', $row ? (int) $row->review_count : 0);
        }
    }

    protected function computeStats(): array
    {
        $totalQuestions = EcommerceProductQuestion::count();
        $answeredQuestions = EcommerceProductQuestion::where('status', 'answered')->count();
        $unansweredQuestions = EcommerceProductQuestion::where('status', 'unanswered')->count();
        $closedQuestions = EcommerceProductQuestion::where('status', 'closed')->count();
        $totalProductsWithQuestions = EcommerceProductQuestion::distinct('product_id')->count('product_id');
        $responseRate = $totalQuestions > 0 ? round(($answeredQuestions / $totalQuestions) * 100) : 0;

        return [
            'total_questions' => $totalQuestions,
            'answered_questions' => $answeredQuestions,
            'unanswered_questions' => $unansweredQuestions,
            'closed_questions' => $closedQuestions,
            'pending_questions' => EcommerceProductQuestion::where('moderation_status', EcommerceProductQuestion::MODERATION_PENDING)->count(),
            'hidden_questions' => EcommerceProductQuestion::where('moderation_status', EcommerceProductQuestion::MODERATION_HIDDEN)->count(),
            'pending_answers' => EcommerceProductQuestionReply::where('moderation_status', EcommerceProductQuestion::MODERATION_PENDING)->count(),
            'open_reports' => EcommerceQaReport::where('status', EcommerceQaReport::STATUS_OPEN)->count(),
            'total_products_with_questions' => $totalProductsWithQuestions,
            'top_categories_count' => $totalProductsWithQuestions,
            'response_rate' => $responseRate,
        ];
    }

    /** Counts over what the public can see (approved questions, optionally one product). */
    protected function computePublicStats(Request $request): array
    {
        $base = EcommerceProductQuestion::where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED);
        if ($request->filled('product_id')) {
            $base->where('product_id', $request->input('product_id'));
        }
        $total = (clone $base)->count();
        $answered = (clone $base)->where('status', 'answered')->count();

        return [
            'total_questions' => $total,
            'answered_questions' => $answered,
            'unanswered_questions' => $total - $answered,
            'total_products_with_questions' => (clone $base)->distinct('product_id')->count('product_id'),
            'top_categories_count' => 0,
            'response_rate' => $total > 0 ? round(($answered / $total) * 100) : 0,
        ];
    }

    /**
     * Ask a question (signed-in customers only). It is published once an admin approves it.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'reason' => 'login_required',
                'message' => 'Please sign in to ask a question.',
            ], 401);
        }

        $validated = $request->validate([
            'product_id' => ['required'],
            'question' => ['required', 'string', 'min:5', 'max:' . self::CUSTOMER_TEXT_MAX],
        ]);

        $rawProductId = trim((string) $validated['product_id']);
        $product = ctype_digit($rawProductId) ? Product::find((int) $rawProductId) : null;
        if (! $product && $rawProductId !== '') {
            $product = Product::where('sku', $rawProductId)->first();
        }
        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Selected product was not found.',
            ], 422);
        }

        $text = trim($validated['question']);
        if ($problem = ContentFilter::check(['question' => $text])) {
            return response()->json(['success' => false, 'reason' => 'content_rejected', 'message' => $problem], 422);
        }

        $normalized = EcommerceProductQuestion::normalizeText($text);
        $duplicate = EcommerceProductQuestion::where('product_id', $product->id)
            ->where('normalized_question', $normalized)
            ->where('moderation_status', '!=', EcommerceProductQuestion::MODERATION_HIDDEN)
            ->first();
        if ($duplicate) {
            $own = $this->ownsQuestion($user, $duplicate);
            $approved = $duplicate->moderation_status === EcommerceProductQuestion::MODERATION_APPROVED;

            return response()->json([
                'success' => false,
                'reason' => 'duplicate_question',
                'existing_question_id' => ($own || $approved) ? $duplicate->id : null,
                'message' => $own
                    ? 'You have already asked this question about this product.'
                    : ($approved
                        ? 'This question has already been asked about this product. Please see the existing answers.'
                        : 'This question has already been asked about this product and is waiting to be answered.'),
            ], 409);
        }

        $customerName = ! empty($user->name) ? $user->name : 'Customer';
        $customerEmail = strtolower(trim((string) $user->email)) ?: null;

        $question = EcommerceProductQuestion::create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'customer_name' => $customerName,
            'customer_email' => $customerEmail,
            'question' => $text,
            'normalized_question' => $normalized,
            'status' => 'unanswered',
            'moderation_status' => EcommerceProductQuestion::MODERATION_PENDING,
        ]);

        $question->load($this->relations(false, $user));

        try {
            $emailService = app(\App\Services\EmailNotificationService::class);
            $productName = $question->product ? $question->product->name : 'Product #' . $question->product_id;

            $emailService->sendEvent('message_from_customer', [
                'customer_name' => $customerName,
                'customer_email' => $customerEmail,
                'message_preview' => "Question on {$productName}: {$question->question}",
                'site_name' => config('app.name', 'Mecarvi Embroidery'),
            ], $customerEmail);
        } catch (\Throwable $e) {
            Log::warning('Failed to send product question admin notification email: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Your question was submitted and will appear once it has been approved.',
            'data' => $question,
        ], 201);
    }

    /**
     * Display the specified question with relations.
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();
        // Full (unmoderated) view only on admin routes: an admin browsing the storefront
        // sees what customers see, plus their own pending posts.
        $admin = $this->isAdminRequest($request);

        $question = EcommerceProductQuestion::with($this->relations($admin, $user))->findOrFail($id);

        if (! $admin
            && $question->moderation_status !== EcommerceProductQuestion::MODERATION_APPROVED
            && ! $this->ownsQuestion($user, $question)) {
            abort(404);
        }

        return response()->json([
            'success' => true,
            'data' => $admin ? $question : $this->publicView($question),
            'product_card' => $this->productCard($question->product),
            'is_owner' => $this->ownsQuestion($user, $question),
        ]);
    }

    /**
     * Customer panel: the signed-in customer's own questions grouped by product, newest
     * product first, plus total / unanswered / answered counts. A question counts as
     * answered once it has at least one published reply.
     */
    public function mySummary(Request $request)
    {
        $user = $request->user();
        $perPage = max(1, min(20, (int) $request->input('per_page', 4)));
        $page = max(1, (int) $request->input('page', 1));

        $query = EcommerceProductQuestion::query()
            ->with([
                'replies' => $this->replyScope(false, $user),
                'product.previewAssets' => fn ($q) => $q->where('is_active', true),
            ]);
        $this->scopeOwned($query, $user);
        $questions = $query->orderBy('created_at', 'desc')->get();

        $rows = $questions->map(function (EcommerceProductQuestion $q) {
            $published = $q->replies->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED)->count();
            $answered = $published > 0 || $q->status === 'answered';

            return [
                'id' => $q->id,
                'product_id' => $q->product_id,
                'question' => $q->question,
                'created_at' => optional($q->created_at)->toIso8601String(),
                'answers_count' => $published,
                'status' => $answered ? 'answered' : 'unanswered',
                'moderation_status' => $q->moderation_status,
            ];
        });

        $groups = $questions->groupBy('product_id')->map(function ($items, $productId) use ($rows) {
            $first = $items->first();
            $ids = $items->pluck('id')->all();

            return [
                'product' => $this->productCard($first->product) ?? [
                    'id' => (int) $productId, 'name' => 'Product no longer available', 'sku' => '', 'image' => null,
                    'price_min' => null, 'price_max' => null, 'in_stock' => false, 'is_active' => false,
                ],
                // Oldest first inside a product so Q1, Q2 … follow the order they were asked.
                'questions' => $rows->whereIn('id', $ids)->sortBy('created_at')->values(),
            ];
        })->values();

        $total = $groups->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);

        $answered = $rows->where('status', 'answered')->count();

        return response()->json([
            'success' => true,
            'stats' => [
                'total_questions' => $rows->count(),
                'unanswered_questions' => $rows->count() - $answered,
                'answered_questions' => $answered,
            ],
            'data' => $groups->slice(($page - 1) * $perPage, $perPage)->values(),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }

    /**
     * Ask a Question popup (customer panel): active categories as parent → children, and the
     * active products that can be asked about, each tagged with its category.
     */
    public function askCatalog(Request $request)
    {
        $categories = \App\Models\Category::query()
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'slug', 'parent_id']);

        $products = Product::query()
            ->where('is_active', true)
            ->with(['previewAssets' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')
            ->get();

        $productRows = $products->map(fn (Product $p) => array_merge($this->productCard($p), [
            'category_id' => $p->category_id,
        ]))->values();

        $withProducts = $productRows->pluck('category_id')->filter()->unique()->flip();
        $parents = $categories->whereNull('parent_id');
        $tree = $parents->map(function ($parent) use ($categories, $withProducts) {
            $children = $categories->where('parent_id', $parent->id)
                ->filter(fn ($c) => $withProducts->has($c->id))
                ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'slug' => $c->slug])
                ->values();

            return [
                'id' => $parent->id,
                'name' => $parent->name,
                'slug' => $parent->slug,
                'children' => $children,
                'has_products' => $withProducts->has($parent->id) || $children->isNotEmpty(),
            ];
        })->filter(fn ($c) => $c['has_products'])->values();

        return response()->json([
            'success' => true,
            'categories' => $tree,
            'products' => $productRows,
        ]);
    }

    /**
     * Ask several questions about one product at once (customer panel popup).
     * All-or-nothing: if any question is rejected, none are saved.
     */
    public function storeBatch(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'product_id' => ['required', 'integer'],
            'questions' => ['required', 'array', 'min:1', 'max:5'],
            'questions.*' => ['required', 'string', 'min:5', 'max:' . self::CUSTOMER_TEXT_MAX],
        ], [
            'questions.*.required' => 'Please fill in every question or remove the empty one.',
            'questions.*.min' => 'Each question must be at least 5 characters.',
            'questions.*.max' => 'Each question can be at most 500 characters.',
            'questions.max' => 'You can ask up to 5 questions at once.',
        ]);

        $product = Product::where('is_active', true)->find($validated['product_id']);
        if (! $product) {
            return response()->json(['success' => false, 'message' => 'Selected product was not found.'], 422);
        }

        $texts = array_map(fn ($t) => trim((string) $t), $validated['questions']);
        $seen = [];
        foreach ($texts as $i => $text) {
            $n = $i + 1;
            if ($problem = ContentFilter::check(['question' => $text])) {
                return response()->json(['success' => false, 'reason' => 'content_rejected', 'index' => $i, 'message' => "Question {$n}: {$problem}"], 422);
            }
            $normalized = EcommerceProductQuestion::normalizeText($text);
            if (isset($seen[$normalized])) {
                return response()->json(['success' => false, 'reason' => 'duplicate_question', 'index' => $i, 'message' => "Question {$n} is the same as question " . ($seen[$normalized] + 1) . '.'], 422);
            }
            $seen[$normalized] = $i;

            $duplicate = EcommerceProductQuestion::where('product_id', $product->id)
                ->where('normalized_question', $normalized)
                ->where('moderation_status', '!=', EcommerceProductQuestion::MODERATION_HIDDEN)
                ->first();
            if ($duplicate) {
                return response()->json([
                    'success' => false,
                    'reason' => 'duplicate_question',
                    'index' => $i,
                    'message' => $this->ownsQuestion($user, $duplicate)
                        ? "Question {$n}: you have already asked this question about this product."
                        : "Question {$n}: this question has already been asked about this product.",
                ], 409);
            }
        }

        $customerName = ! empty($user->name) ? $user->name : 'Customer';
        $customerEmail = strtolower(trim((string) $user->email)) ?: null;

        $created = \Illuminate\Support\Facades\DB::transaction(function () use ($texts, $product, $user, $customerName, $customerEmail) {
            return collect($texts)->map(fn ($text) => EcommerceProductQuestion::create([
                'product_id' => $product->id,
                'user_id' => $user->id,
                'customer_name' => $customerName,
                'customer_email' => $customerEmail,
                'question' => $text,
                'normalized_question' => EcommerceProductQuestion::normalizeText($text),
                'status' => 'unanswered',
                'moderation_status' => EcommerceProductQuestion::MODERATION_PENDING,
            ]));
        });

        try {
            app(\App\Services\EmailNotificationService::class)->sendEvent('message_from_customer', [
                'customer_name' => $customerName,
                'customer_email' => $customerEmail,
                'message_preview' => "Question(s) on {$product->name}: " . implode(' | ', $texts),
                'site_name' => config('app.name', 'Mecarvi Embroidery'),
            ], $customerEmail);
        } catch (\Throwable $e) {
            Log::warning('Failed to send product question admin notification email: ' . $e->getMessage());
        }

        $count = $created->count();

        return response()->json([
            'success' => true,
            'message' => $count === 1
                ? 'Your question was submitted and will appear on the product page once it has been approved.'
                : "Your {$count} questions were submitted and will appear on the product page once they have been approved.",
            'data' => $this->publicView($created),
        ], 201);
    }

    /**
     * Add a reply. Staff answers are published at once; customer answers wait for approval.
     */
    public function addReply(Request $request, $id)
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:3000'],
            'name' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'in:admin,customer'],
            // Staff answers only: up to 3 JPG / PNG images, 5 MB each.
            'images' => ['nullable', 'array', 'max:3'],
            'images.*' => ['file', 'mimes:jpeg,jpg,png', 'max:5120'],
        ]);

        $question = EcommerceProductQuestion::findOrFail($id);
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'reason' => 'login_required',
                'message' => 'Please sign in to answer questions.',
            ], 401);
        }

        // Only a signed-in admin can post an official answer. The requested role is a hint
        // that is honoured only for admins, so customers cannot pose as staff.
        $isAdminUser = $this->isAdmin($user);
        $role = $isAdminUser && ($request->is('*admin/*') || ($validated['role'] ?? null) === 'admin') ? 'admin' : 'customer';

        if ($role === 'customer') {
            if ($question->moderation_status !== EcommerceProductQuestion::MODERATION_APPROVED && ! $this->ownsQuestion($user, $question)) {
                abort(404);
            }
            if ($question->status === 'closed') {
                return response()->json(['success' => false, 'reason' => 'question_closed', 'message' => 'This question is closed and no longer accepts replies.'], 422);
            }
            if (mb_strlen(trim($validated['content'])) > self::CUSTOMER_TEXT_MAX) {
                return response()->json(['success' => false, 'message' => 'Replies can be at most 500 characters.'], 422);
            }
            if ($problem = ContentFilter::check(['answer' => $validated['content']])) {
                return response()->json(['success' => false, 'reason' => 'content_rejected', 'message' => $problem], 422);
            }
            $replyName = ! empty($user->name) ? $user->name : 'Customer';
        } else {
            $replyName = ! empty($validated['name']) ? $validated['name'] : (! empty($user->name) ? $user->name : 'Admin Support');
        }

        $images = [];
        if ($role === 'admin') {
            foreach ((array) $request->file('images', []) as $file) {
                if ($file && $file->isValid()) {
                    $name = 'question-replies/' . Str::random(40) . '.' . ($file->extension() === 'png' ? 'png' : 'jpg');
                    Storage::disk('public')->put($name, file_get_contents($file->getRealPath()));
                    $images[] = '/storage/' . $name;
                }
            }
        }

        $reply = EcommerceProductQuestionReply::create([
            'product_question_id' => $question->id,
            'user_id' => $user->id,
            'name' => $replyName,
            'role' => $role,
            'content' => trim($validated['content']),
            'images' => $images ?: null,
            'helpful_count' => 0,
            'moderation_status' => $role === 'admin'
                ? EcommerceProductQuestion::MODERATION_APPROVED
                : EcommerceProductQuestion::MODERATION_PENDING,
        ]);

        if ($role === 'admin') {
            // A closed question stays closed when staff add an answer.
            $updates = $question->status === 'closed' ? [] : ['status' => 'answered'];
            if ($question->moderation_status === EcommerceProductQuestion::MODERATION_PENDING) {
                // Answering a question publishes it.
                $updates['moderation_status'] = EcommerceProductQuestion::MODERATION_APPROVED;
                $this->log($request, 'question', (int) $question->id, 'approved', ['via' => 'answered'], (int) $question->product_id);
            }
            if ($updates) {
                $question->update($updates);
            }
            $this->log($request, 'reply', (int) $reply->id, 'answer_posted', [
                'question_id' => $question->id,
                'content' => $reply->content,
                'images' => count($images),
            ], (int) $question->product_id);
        }

        if ($role === 'admin' && ! empty($question->customer_email)) {
            try {
                $emailService = app(\App\Services\EmailNotificationService::class);
                $productName = $question->product ? $question->product->name : 'your product inquiry';
                $payload = [
                    'customer_name' => $question->customer_name ?: 'Customer',
                    'customer_email' => $question->customer_email,
                    'product_name' => $productName,
                    'question' => $question->question,
                    'answer' => $reply->content,
                    'reply' => $reply->content,
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ];

                $emailService->sendEvent('customer_product_question', $payload, $question->customer_email);
                $emailService->sendEvent('customer_product_question_reply', $payload, $question->customer_email);
            } catch (\Throwable $e) {
                Log::warning('Failed to send product question reply email to customer: ' . $e->getMessage());
            }
        }

        $adminView = $this->isAdminRequest($request);
        $updatedQuestion = EcommerceProductQuestion::with($this->relations($adminView, $user))->find($id);

        return response()->json([
            'success' => true,
            'message' => $role === 'admin' ? 'Answer posted.' : 'Your answer was submitted and will appear once it has been approved.',
            'data' => $reply,
            'question' => $adminView ? $updatedQuestion : $this->publicView($updatedQuestion),
        ], 201);
    }

    /**
     * Update question status (answered / unanswered / closed). Closed questions take no more
     * customer replies; reopening sets answered or unanswered from the staff answers.
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:answered,unanswered,closed,open'],
        ]);

        $question = EcommerceProductQuestion::findOrFail($id);
        $from = $question->status;
        if ($validated['status'] === 'open') {
            // Reopen: back to answered / unanswered depending on visible staff answers.
            $question->update(['status' => 'unanswered']);
            $this->syncAnsweredStatus($question);
            $validated['status'] = $question->fresh()->status;
        } else {
            $question->update(['status' => $validated['status']]);
        }

        if ($from !== $validated['status']) {
            $this->log($request, 'question', (int) $question->id, 'marked_' . $validated['status'], ['from' => $from], (int) $question->product_id);
        }

        return response()->json([
            'success' => true,
            'data' => $question->fresh(),
            'message' => 'Status updated successfully.',
        ]);
    }

    /**
     * Approve, hide, or send a question back to pending (admin).
     */
    public function moderate(Request $request, $id)
    {
        $validated = $request->validate([
            'moderation_status' => ['required', 'in:' . implode(',', EcommerceProductQuestion::MODERATION_STATUSES)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $question = EcommerceProductQuestion::findOrFail($id);
        $from = $question->moderation_status;
        $question->update(['moderation_status' => $validated['moderation_status']]);

        if ($from !== $validated['moderation_status']) {
            $action = [
                EcommerceProductQuestion::MODERATION_APPROVED => 'approved',
                EcommerceProductQuestion::MODERATION_HIDDEN => 'hidden',
                EcommerceProductQuestion::MODERATION_PENDING => 'returned_to_pending',
            ][$validated['moderation_status']];
            $this->log($request, 'question', (int) $question->id, $action, array_filter([
                'from' => $from,
                'note' => $validated['note'] ?? null,
            ]), (int) $question->product_id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Question updated.',
            'data' => $question->fresh($this->relations(true, $request->user())),
        ]);
    }

    /**
     * Edit a staff answer's text, or approve / hide any answer (admin). Customer answers
     * can be approved, hidden or deleted, but their wording is never changed.
     */
    public function updateReply(Request $request, $id, $replyId)
    {
        $validated = $request->validate([
            'content' => ['sometimes', 'required', 'string', 'max:3000'],
            'moderation_status' => ['sometimes', 'required', 'in:' . implode(',', EcommerceProductQuestion::MODERATION_STATUSES)],
        ]);

        $question = EcommerceProductQuestion::findOrFail($id);
        $reply = EcommerceProductQuestionReply::where('product_question_id', $question->id)->findOrFail($replyId);

        if (array_key_exists('content', $validated) && $reply->role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Customer answers cannot be edited. You can approve, hide or delete them.',
            ], 422);
        }

        $updates = [];
        if (array_key_exists('content', $validated) && trim($validated['content']) !== $reply->content) {
            $this->log($request, 'reply', (int) $reply->id, 'answer_edited', [
                'question_id' => $question->id,
                'before' => $reply->content,
                'after' => trim($validated['content']),
            ], (int) $question->product_id);
            $updates['content'] = trim($validated['content']);
            $updates['edited_by'] = $request->user()?->id;
            $updates['edited_at'] = now();
        }
        if (array_key_exists('moderation_status', $validated) && $validated['moderation_status'] !== $reply->moderation_status) {
            $this->log($request, 'reply', (int) $reply->id, 'answer_' . $validated['moderation_status'], [
                'question_id' => $question->id,
                'from' => $reply->moderation_status,
            ], (int) $question->product_id);
            $updates['moderation_status'] = $validated['moderation_status'];
        }

        if ($updates) {
            $reply->update($updates);
            $this->syncAnsweredStatus($question);
        }

        return response()->json([
            'success' => true,
            'message' => 'Answer updated.',
            'data' => $reply->fresh(),
            'question' => $question->fresh($this->relations(true, $request->user())),
        ]);
    }

    /**
     * Delete an answer (admin).
     */
    public function destroyReply(Request $request, $id, $replyId)
    {
        $question = EcommerceProductQuestion::findOrFail($id);
        $reply = EcommerceProductQuestionReply::where('product_question_id', $question->id)->findOrFail($replyId);

        $this->log($request, 'reply', (int) $reply->id, 'answer_deleted', [
            'question_id' => $question->id,
            'author' => $reply->name,
            'role' => $reply->role,
            'content' => $reply->content,
        ], (int) $question->product_id);

        $reply->delete();
        $this->syncAnsweredStatus($question);

        return response()->json([
            'success' => true,
            'message' => 'Answer deleted.',
            'question' => $question->fresh($this->relations(true, $request->user())),
        ]);
    }

    /** A question counts as answered while it has a visible staff answer. */
    private function syncAnsweredStatus(EcommerceProductQuestion $question): void
    {
        if ($question->status === 'closed') {
            return;
        }
        $hasStaffAnswer = EcommerceProductQuestionReply::where('product_question_id', $question->id)
            ->where('role', 'admin')
            ->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED)
            ->exists();
        $status = $hasStaffAnswer ? 'answered' : 'unanswered';
        if ($question->status !== $status) {
            $question->update(['status' => $status]);
        }
    }

    /**
     * Remove the specified question (admin).
     */
    public function destroy(Request $request, $id)
    {
        $question = EcommerceProductQuestion::withCount('replies')->findOrFail($id);

        $this->log($request, 'question', (int) $question->id, 'deleted', [
            'customer' => $question->customer_name,
            'question' => $question->question,
            'replies_deleted' => $question->replies_count,
        ], (int) $question->product_id);

        $question->delete();

        return response()->json([
            'success' => true,
            'message' => 'Question deleted successfully.',
        ]);
    }

    /**
     * Report an inappropriate question or answer (signed-in customers).
     */
    public function report(Request $request, $id)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'reason' => 'login_required',
                'message' => 'Please sign in to report content.',
            ], 401);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:' . implode(',', array_keys(EcommerceQaReport::REASONS))],
            'comment' => ['nullable', 'string', 'max:1000'],
            'reply_id' => ['nullable', 'integer'],
        ]);

        $question = EcommerceProductQuestion::findOrFail($id);
        if ($question->moderation_status !== EcommerceProductQuestion::MODERATION_APPROVED) {
            abort(404);
        }

        $replyId = $validated['reply_id'] ?? null;
        if ($replyId) {
            $reply = EcommerceProductQuestionReply::where('product_question_id', $question->id)
                ->where('moderation_status', EcommerceProductQuestion::MODERATION_APPROVED)
                ->find($replyId);
            if (! $reply) {
                abort(404);
            }
        }

        $alreadyOpen = EcommerceQaReport::where('user_id', $user->id)
            ->where('product_question_id', $question->id)
            ->where(function ($q) use ($replyId) {
                $replyId ? $q->where('reply_id', $replyId) : $q->whereNull('reply_id');
            })
            ->where('status', EcommerceQaReport::STATUS_OPEN)
            ->exists();
        if ($alreadyOpen) {
            return response()->json([
                'success' => false,
                'reason' => 'already_reported',
                'message' => 'You have already reported this. Our team is reviewing it.',
            ], 409);
        }

        $report = EcommerceQaReport::create([
            'product_question_id' => $question->id,
            'reply_id' => $replyId,
            'user_id' => $user->id,
            'reason' => $validated['reason'],
            'comment' => $validated['comment'] ?? null,
            'status' => EcommerceQaReport::STATUS_OPEN,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Thank you. Our team will review this report.',
            'data' => ['id' => $report->id, 'status' => $report->status],
        ], 201);
    }

    /**
     * Reports on questions and answers (admin).
     */
    public function reports(Request $request)
    {
        $query = EcommerceQaReport::with([
            'question.product:id,name,sku',
            'reply',
            'user:id,name,email',
        ])->latest('id');

        $status = strtolower((string) $request->input('status', 'open'));
        if ($status !== 'all' && in_array($status, [EcommerceQaReport::STATUS_OPEN, EcommerceQaReport::STATUS_RESOLVED, EcommerceQaReport::STATUS_DISMISSED], true)) {
            $query->where('status', $status);
        }

        $page = $query->paginate(max(1, min(100, (int) $request->input('per_page', 25))));

        return response()->json([
            'success' => true,
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'reasons' => EcommerceQaReport::REASONS,
            'counts' => [
                'open' => EcommerceQaReport::where('status', EcommerceQaReport::STATUS_OPEN)->count(),
                'resolved' => EcommerceQaReport::where('status', EcommerceQaReport::STATUS_RESOLVED)->count(),
                'dismissed' => EcommerceQaReport::where('status', EcommerceQaReport::STATUS_DISMISSED)->count(),
            ],
        ]);
    }

    /**
     * Resolve, dismiss or reopen a Q&A report (admin).
     */
    public function updateReport(Request $request, $reportId)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:open,resolved,dismissed'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $report = EcommerceQaReport::with('question')->findOrFail($reportId);
        $from = $report->status;

        $report->update([
            'status' => $validated['status'],
            'handled_by' => $validated['status'] === EcommerceQaReport::STATUS_OPEN ? null : $request->user()?->id,
            'handled_at' => $validated['status'] === EcommerceQaReport::STATUS_OPEN ? null : now(),
        ]);

        if ($from !== $validated['status']) {
            $this->log($request, 'qa_report', (int) $report->id, 'report_' . $validated['status'], array_filter([
                'from' => $from,
                'question_id' => $report->product_question_id,
                'reply_id' => $report->reply_id,
                'reason' => $report->reason,
                'note' => $validated['note'] ?? null,
            ]), $report->question ? (int) $report->question->product_id : null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Report updated.',
            'data' => $report->fresh(['question.product:id,name,sku', 'reply', 'user:id,name,email']),
        ]);
    }
}
