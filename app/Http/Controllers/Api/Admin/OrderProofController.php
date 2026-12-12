<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderProof;
use App\Models\EcommerceOrderProofComment;
use App\Services\OrderProofRevisionService as Revisions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrderProofController extends Controller
{
    /**
     * Get paginated list of order proofs with filtering, search, and statistics metadata.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'max:80'],
            'proof_type' => ['nullable', 'string', 'max:255'],
            'order_id' => ['nullable'],
            'sort' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = EcommerceOrderProof::query()
            ->with([
                'order:id,order_number,user_id,customer_name,customer_email,customer_phone,total_amount,status,created_at,metadata,order_type,is_replacement,shipping_address,billing_address',
                'order.user:id,name,email,avatar,customer_account_number,address,role,business_name,created_at',
                'order.items:id,order_id,product_name,quantity,unit_price,product_options',
                'comments.user:id,name,email',
            ])
            ->withCount('comments');

        if (! empty($validated['order_id'])) {
            $query->where('order_id', $validated['order_id']);
        }

        if (! empty($validated['search'])) {
            $search = '%' . trim($validated['search']) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('id', 'like', $search)
                    ->orWhere('proof_type', 'like', $search)
                    ->orWhere('title', 'like', $search)
                    ->orWhere('rejection_reason', 'like', $search)
                    ->orWhereHas('order', function ($oq) use ($search) {
                        $oq->where('order_number', 'like', $search)
                            ->orWhere('customer_name', 'like', $search)
                            ->orWhere('customer_email', 'like', $search)
                            ->orWhere('customer_phone', 'like', $search);
                    });
            });
        }

        if (! empty($validated['status']) && strtolower($validated['status']) !== 'all') {
            $status = $this->normalizeStatus($validated['status']);
            if ($status === 'expired') {
                $query->whereNotIn('status', ['approved', 'rejected'])
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<', now());
            } elseif ($status === 'revision_requested') {
                $query->whereIn('status', ['revision_requested', 'rejected']);
            } else {
                $query->where('status', $status);
            }
        }

        if (! empty($validated['proof_type']) && strtolower($validated['proof_type']) !== 'all') {
            $query->where('proof_type', $validated['proof_type']);
        }

        $sort = strtolower($validated['sort'] ?? 'newest');
        switch ($sort) {
            case 'oldest':
                $query->oldest('id');
                break;
            case 'highest_amount':
            case 'amount_desc':
                $query->join('ecommerce_orders', 'ecommerce_orders.id', '=', 'ecommerce_order_proofs.order_id')
                    ->orderByDesc('ecommerce_orders.total_amount')
                    ->select('ecommerce_order_proofs.*');
                break;
            case 'status':
                $query->orderBy('status');
                break;
            case 'newest':
            default:
                $query->latest('id');
                break;
        }

        $perPage = (int) ($validated['per_page'] ?? 10);
        $proofs = $query->paginate($perPage);

        // Stats summary calculation
        $allProofs = EcommerceOrderProof::query()->get(['id', 'status', 'expires_at', 'created_at']);
        $totalCount = $allProofs->count();
        $pendingCount = $allProofs->whereIn('status', ['awaiting_approval', 'pending'])->count();
        $approvedCount = $allProofs->where('status', 'approved')->count();
        $changesRequestedCount = $allProofs->whereIn('status', ['revision_requested', 'rejected'])->count();
        $draftCount = $allProofs->where('status', 'draft')->count();

        return response()->json([
            'success' => true,
            'data' => $proofs->getCollection()->map(fn (EcommerceOrderProof $proof) => $this->proofPayload($proof, true))->values(),
            'meta' => [
                'current_page' => $proofs->currentPage(),
                'last_page' => $proofs->lastPage(),
                'per_page' => $proofs->perPage(),
                'total' => $proofs->total(),
                'from' => $proofs->firstItem() ?? 0,
                'to' => $proofs->lastItem() ?? 0,
                'counts' => [
                    'all' => $totalCount,
                    'pending_review' => $pendingCount,
                    'awaiting_approval' => $pendingCount,
                    'approved' => $approvedCount,
                    'changes_requested' => $changesRequestedCount,
                    'revision_requested' => $changesRequestedCount,
                    'draft' => $draftCount,
                ],
                'stats' => [
                    'total' => [
                        'count' => $totalCount,
                        ...$this->weekTrend($allProofs),
                    ],
                    'pending_review' => [
                        'count' => $pendingCount,
                        ...$this->weekTrend($allProofs->whereIn('status', ['awaiting_approval', 'pending'])),
                    ],
                    'approved' => [
                        'count' => $approvedCount,
                        ...$this->weekTrend($allProofs->where('status', 'approved')),
                    ],
                    'changes_requested' => [
                        'count' => $changesRequestedCount,
                        ...$this->weekTrend($allProofs->whereIn('status', ['revision_requested', 'rejected'])),
                    ],
                ],
            ],
        ]);
    }

    /**
     * Get aggregate statistics for top cards.
     */
    public function stats()
    {
        $allProofs = EcommerceOrderProof::query()->get(['id', 'status', 'expires_at', 'created_at']);
        $totalCount = $allProofs->count();
        $pendingCount = $allProofs->whereIn('status', ['awaiting_approval', 'pending'])->count();
        $approvedCount = $allProofs->where('status', 'approved')->count();
        $changesRequestedCount = $allProofs->whereIn('status', ['revision_requested', 'rejected'])->count();

        return response()->json([
            'success' => true,
            'data' => [
                'total_proofs' => [
                    'title' => 'TOTAL PROOFS',
                    'count' => $totalCount,
                    ...$this->weekTrend($allProofs, 'trend_label'),
                ],
                'pending_review' => [
                    'title' => 'PENDING REVIEW',
                    'count' => $pendingCount,
                    ...$this->weekTrend($allProofs->whereIn('status', ['awaiting_approval', 'pending']), 'trend_label'),
                ],
                'approved' => [
                    'title' => 'APPROVED',
                    'count' => $approvedCount,
                    ...$this->weekTrend($allProofs->where('status', 'approved'), 'trend_label'),
                ],
                'changes_requested' => [
                    'title' => 'CHANGES REQUESTED',
                    'count' => $changesRequestedCount,
                    ...$this->weekTrend($allProofs->whereIn('status', ['revision_requested', 'rejected']), 'trend_label'),
                ],
            ],
        ]);
    }

    /**
     * Store a newly created order proof.
     */
    public function store(Request $request)
    {
        if ($request->filled('order_id')) {
            $rawOrderId = trim((string) $request->order_id);
            $cleanOrderId = ltrim($rawOrderId, '#');
            if (! is_numeric($cleanOrderId)) {
                $matchedOrder = EcommerceOrder::where('order_number', $rawOrderId)
                    ->orWhere('order_number', $cleanOrderId)
                    ->orWhereRaw('LOWER(order_number) = ?', [strtolower($cleanOrderId)])
                    ->first();
                if ($matchedOrder) {
                    $request->merge(['order_id' => $matchedOrder->id]);
                }
            }
        }

        $request->validate([
            'order_id' => 'required|exists:ecommerce_orders,id',
            'proof_type' => 'nullable|string|max:255',
            'title' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:50',
            'status' => 'nullable|string|max:50',
            'view_mode' => 'nullable|string|max:100',
            'message_to_customer' => 'nullable|string|max:2000',
            'internal_notes' => 'nullable|string|max:2000',
            'response_due_date' => 'nullable|date',
            'expires_at' => 'nullable|date',
            'notify_customer' => 'nullable|boolean',
            'allow_customer_reply' => 'nullable|boolean',
            'file' => 'nullable|file|max:51200', // up to 50MB
            'preview_file' => 'nullable|file|max:51200',
            'files' => 'nullable|array',
            'files.*' => 'nullable',
            'preview_images' => 'nullable|array',
            'metadata' => 'nullable|array',
        ]);

        $filePath = null;
        if ($request->hasFile('file')) {
            $filePath = $request->file('file')->store('order-proofs', 'public');
        } elseif ($request->filled('file_path')) {
            $filePath = $request->file_path;
        }

        $previewFilePath = null;
        if ($request->hasFile('preview_file')) {
            $previewFilePath = $request->file('preview_file')->store('order-proofs/previews', 'public');
        } elseif ($request->filled('preview_file_path')) {
            $previewFilePath = $request->preview_file_path;
        }

        // Process multiple uploaded files if provided
        $uploadedFilesMeta = [];
        if ($request->hasFile('uploaded_files')) {
            foreach ($request->file('uploaded_files') as $uploadedFile) {
                $path = $uploadedFile->store('order-proofs', 'public');
                $uploadedFilesMeta[] = [
                    'name' => $uploadedFile->getClientOriginalName(),
                    'size' => $this->formatFileSize($uploadedFile->getSize()),
                    'path' => $path,
                    'url' => EcommerceOrderProof::normalizeStorageUrl($path),
                    'uploaded_at' => now()->toIso8601String(),
                ];
            }
        }

        // Process extra gallery preview images if provided
        $uploadedPreviewsMeta = [];
        if ($request->hasFile('uploaded_preview_images')) {
            foreach ($request->file('uploaded_preview_images') as $idx => $previewImg) {
                $path = $previewImg->store('order-proofs/previews', 'public');
                $uploadedPreviewsMeta[] = [
                    'id' => 'preview-' . time() . '-' . $idx,
                    'label' => pathinfo($previewImg->getClientOriginalName(), PATHINFO_FILENAME) ?: 'Preview ' . ($idx + 1),
                    'path' => $path,
                    'url' => EcommerceOrderProof::normalizeStorageUrl($path),
                ];
            }
        }

        $version = Revisions::normalizeVersion($request->version) ?? 'V1';

        // Merge incoming metadata
        $existingMeta = $request->metadata ?? [];
        if (! empty($uploadedFilesMeta)) {
            $existingMeta['files'] = array_merge($existingMeta['files'] ?? [], $uploadedFilesMeta);
        }
        if (! empty($uploadedPreviewsMeta)) {
            $existingMeta['preview_images'] = array_merge($existingMeta['preview_images'] ?? [], $uploadedPreviewsMeta);
        }

        if ($request->filled('version')) {
            $existingMeta['version'] = $version;
            $existingMeta['proof_version'] = $version;
        }
        if ($request->filled('view_mode')) {
            $existingMeta['view_mode'] = $request->view_mode;
        }
        if ($request->filled('message_to_customer')) {
            $existingMeta['message_to_customer'] = $request->message_to_customer;
        }
        if ($request->filled('internal_notes')) {
            $existingMeta['internal_notes'] = $request->internal_notes;
        }
        if ($request->has('notify_customer')) {
            $existingMeta['notify_customer'] = (bool) $request->notify_customer;
        }
        if ($request->has('allow_customer_reply')) {
            $existingMeta['allow_customer_reply'] = (bool) $request->allow_customer_reply;
        }
        if ($request->filled('preview_images')) {
            $existingMeta['preview_images'] = $request->preview_images;
        }
        if ($request->filled('files') && ! isset($existingMeta['files'])) {
            $existingMeta['files'] = $request->input('files');
        }

        $status = $request->status ?: 'awaiting_approval';
        $dueDate = Revisions::parseDeadline($request->response_due_date ?: $request->expires_at, null);

        // Use the first listed file when no main file was uploaded; never a made-up path.
        if (! $filePath) {
            if (! empty($existingMeta['files']) && ! empty($existingMeta['files'][0]['path'])) {
                $filePath = $existingMeta['files'][0]['path'];
            } else {
                $filePath = '';
            }
        }
        if (! $previewFilePath) {
            if (! empty($existingMeta['preview_images']) && ! empty($existingMeta['preview_images'][0]['path'])) {
                $previewFilePath = $existingMeta['preview_images'][0]['path'];
            } elseif (! empty($existingMeta['files']) && ! empty($existingMeta['files'][0]['path'])) {
                $previewFilePath = $existingMeta['files'][0]['path'];
            }
        }

        $proof = new EcommerceOrderProof([
            'order_id' => $request->order_id,
            'proof_type' => $request->proof_type ?: 'Digital Proof',
            'title' => $request->title ?: 'Proof ' . $version,
            'version' => $version,
            'file_path' => $filePath,
            'preview_file_path' => $previewFilePath,
            'status' => $status,
            'expires_at' => $dueDate,
            'metadata' => $existingMeta,
        ]);
        if ($this->normalizeStatus($status) === 'awaiting_approval') {
            Revisions::assertSendable($proof);
        }
        $proof->save();

        // If message to customer was supplied and status is awaiting_approval, create initial customer note/comment
        if (! empty($request->message_to_customer)) {
            $proof->comments()->create([
                'user_id' => $request->user()?->id,
                'author_type' => 'admin',
                'comment' => $request->message_to_customer,
                'metadata' => ['type' => 'proof_initial_message', 'source' => 'admin_panel', 'version' => $version],
            ]);
        }

        if ($this->normalizeStatus($status) === 'awaiting_approval' && $proof->order) {
            Revisions::notifyProofSent($proof, $request->message_to_customer);

            $proof->order->recordProofEvent($proof, 
                'proof_ready',
                'Design proof created and sent for approval: ' . $proof->title,
                $request->message_to_customer
            );
            \App\Services\OrderStatusService::followProof($proof->order, 'sent');
        }

        $loadedProof = $proof->load(['order.user', 'order.items', 'comments.user'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Proof created successfully.',
            'data' => $this->proofPayload($loadedProof, true),
        ], 201);
    }

    /**
     * Option lists, templates, a fresh Proof Reference ID and (with order_id) the order's
     * customer, items and existing files for the "Add Order Proof" popup.
     */
    public function builderOptions(Request $request, \App\Services\OrderProofBuilderService $builder)
    {
        $order = $request->filled('order_id') ? EcommerceOrder::find((int) $request->order_id) : null;

        return response()->json(['success' => true, 'data' => $builder->options($order)]);
    }

    /**
     * "Add Order Proof" popup: customer / business search box (each result carries its orders).
     */
    public function builderCustomers(Request $request, \App\Services\OrderProofBuilderService $builder)
    {
        return response()->json(['success' => true, 'data' => $builder->searchCustomers((string) $request->query('search', ''))]);
    }

    /**
     * "Add Order Proof" popup: saves the whole proof (multipart `payload` JSON + `files[key]`) as a Draft.
     */
    public function storeBuilder(Request $request, \App\Services\OrderProofBuilderService $builder)
    {
        $request->validate([
            'order_id' => 'required|exists:ecommerce_orders,id',
            'payload' => 'required|string',
            'files' => 'nullable|array',
            'files.*' => 'file|max:' . \App\Services\OrderProofBuilderService::MAX_KB,
        ]);

        $order = EcommerceOrder::findOrFail((int) $request->order_id);
        $proof = $builder->create($request, $order);
        $previous = app(Revisions::class)->previousVersion($proof);
        $proof->load([
            'order:id,order_number,user_id,customer_name,customer_email,customer_phone,total_amount,status,created_at,metadata,order_type,is_replacement,shipping_address,billing_address',
            'order.user:id,name,email,avatar,customer_account_number,address,role,business_name,created_at',
            'order.items:id,order_id,product_name,quantity,unit_price,product_options',
            'comments.user:id,name,email',
        ])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Proof ' . $proof->reference_code . ' added as a draft.' . ($previous
                ? ' When you send it, it becomes ' . $proof->version . ' of ' . ($previous->reference_code ?: 'proof #' . $previous->id) . '.'
                : ''),
            'data' => $this->proofPayload($proof, true),
        ], 201);
    }

    /**
     * Show single proof details.
     */
    public function show($id)
    {
        $proof = EcommerceOrderProof::query()
            ->with([
                'order:id,order_number,user_id,customer_name,customer_email,customer_phone,total_amount,status,created_at,metadata,order_type,is_replacement,shipping_address,billing_address',
                'order.user:id,name,email,avatar,customer_account_number,address,role,business_name,created_at',
                'order.items:id,order_id,product_name,quantity,unit_price,product_options',
                'comments.user:id,name,email',
            ])
            ->withCount('comments')
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->proofPayload($proof, true),
        ]);
    }

    /**
     * Update proof details.
     */
    public function update(Request $request, $id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);

        $request->validate([
            'proof_type' => 'nullable|string|max:255',
            'title' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:50',
            'status' => 'nullable|string|max:50',
            'view_mode' => 'nullable|string|max:100',
            'message_to_customer' => 'nullable|string|max:2000',
            'internal_notes' => 'nullable|string|max:2000',
            'response_due_date' => 'nullable|date',
            'expires_at' => 'nullable|date',
            'notify_customer' => 'nullable|boolean',
            'allow_customer_reply' => 'nullable|boolean',
            'file' => 'nullable|file|max:51200',
            'preview_file' => 'nullable|file|max:51200',
            'files' => 'nullable|array',
            'preview_images' => 'nullable|array',
            'metadata' => 'nullable|array',
            'uploaded_files' => 'nullable|array',
            'uploaded_files.*' => 'file|max:51200',
            'uploaded_preview_images' => 'nullable|array',
            'uploaded_preview_images.*' => 'file|max:51200',
            'kept_files' => 'nullable|string',
        ]);

        $attributes = [];

        if ($request->filled('proof_type')) {
            $attributes['proof_type'] = $request->proof_type;
        }
        if ($request->filled('title')) {
            $attributes['title'] = $request->title;
        }
        if ($request->filled('status')) {
            $attributes['status'] = $this->normalizeStatus($request->status);
        }
        if ($request->filled('response_due_date') || $request->filled('expires_at')) {
            $attributes['expires_at'] = Revisions::editedDeadline($proof, $request->response_due_date ?: $request->expires_at);
        }

        $meta = $proof->metadata ?? [];
        if ($request->filled('metadata')) {
            // The version and the files are set by the revision service below.
            $meta = array_merge($meta, \Illuminate\Support\Arr::except($request->metadata, ['version', 'proof_version', 'files', 'preview_images']));
        }
        if ($request->filled('view_mode')) {
            $meta['view_mode'] = $request->view_mode;
        }
        if ($request->filled('message_to_customer')) {
            $meta['message_to_customer'] = $request->message_to_customer;
        }
        if ($request->filled('internal_notes')) {
            $meta['internal_notes'] = $request->internal_notes;
        }
        if ($request->has('notify_customer')) {
            $meta['notify_customer'] = (bool) $request->notify_customer;
        }
        if ($request->has('allow_customer_reply')) {
            $meta['allow_customer_reply'] = (bool) $request->allow_customer_reply;
        }
        $attributes['metadata'] = $meta;
        $proof->fill($attributes);

        // Files still listed in the form: `files` (JSON save) or `kept_files` (save with uploads).
        $keptFiles = is_array($request->input('files'))
            ? $request->input('files')
            : ($request->filled('kept_files') ? json_decode($request->kept_files, true) : null);
        $newFiles = array_values(array_filter(array_merge(
            [$request->file('file')],
            (array) $request->file('uploaded_files', [])
        )));
        $newPreviews = array_values(array_filter(array_merge(
            [$request->file('preview_file')],
            (array) $request->file('uploaded_preview_images', [])
        )));
        app(Revisions::class)->applyEdit($proof, $request->version, is_array($keptFiles) ? $keptFiles : null, $newFiles, $newPreviews);

        if ($request->filled('status') && $proof->status === 'awaiting_approval') {
            Revisions::assertSendable($proof);
        }
        $proof->save();

        $fresh = $proof->fresh(['order.user', 'order.items', 'comments.user'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Proof updated successfully.',
            'data' => $this->proofPayload($fresh, true),
        ]);
    }

    /**
     * Send proof to customer (transitions draft to awaiting_approval).
     */
    public function send(Request $request, $id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);

        $meta = $proof->metadata ?? [];
        if ($request->filled('message_to_customer')) {
            $meta['message_to_customer'] = $request->message_to_customer;
        }
        if ($request->filled('internal_notes')) {
            $meta['internal_notes'] = $request->internal_notes;
        }
        if ($request->filled('response_due_date')) {
            $proof->expires_at = Revisions::editedDeadline($proof, $request->response_due_date);
        }
        Revisions::assertSendable($proof);
        $proof = app(Revisions::class)->mergeIntoPrevious($proof);

        $meta = array_merge($proof->metadata ?? [], $meta);
        $meta['sent_at'] = now()->toIso8601String();
        $meta['notified_email'] = (bool) ($meta['notify_customer'] ?? true);

        $proof->status = 'awaiting_approval';
        $proof->metadata = $meta;
        $proof->save();

        if ($request->filled('message_to_customer')) {
            $proof->comments()->create([
                'user_id' => $request->user()?->id,
                'author_type' => 'admin',
                'comment' => $request->message_to_customer,
                'metadata' => ['type' => 'proof_sent_notice', 'source' => 'admin_panel', 'version' => Revisions::versionOf($proof)],
            ]);
        }

        Revisions::notifyProofSent($proof, $request->message_to_customer);

        if ($proof->order) {
            $proof->order->recordProofEvent($proof, 
                'proof_ready',
                'Order proof sent for customer approval: ' . $proof->title,
                $request->message_to_customer
            );
            \App\Services\OrderStatusService::followProof($proof->order, 'sent');
        }

        $fresh = $proof->fresh(['order.user', 'order.items', 'comments.user'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Proof sent to customer successfully.',
            'data' => $this->proofPayload($fresh, true),
        ]);
    }

    /**
     * Update proof administrative status (draft or awaiting_approval).
     * Customer approval/rejection is performed directly by the customer.
     */
    public function updateStatus(Request $request, $id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);

        $request->validate([
            'status' => 'required|in:awaiting_approval,draft,pending',
            'internal_notes' => 'nullable|string|max:1000',
        ]);

        $status = $this->normalizeStatus($request->status);
        if ($status === 'awaiting_approval') {
            Revisions::assertSendable($proof);
            $proof = app(Revisions::class)->mergeIntoPrevious($proof);
            $proof->metadata = array_merge($proof->metadata ?? [], ['sent_at' => now()->toIso8601String()]);
        }
        $attributes = [
            'status' => $status,
        ];

        if ($request->filled('internal_notes')) {
            $meta = $proof->metadata ?? [];
            $meta['internal_notes'] = $request->internal_notes;
            $attributes['metadata'] = $meta;
        }

        $proof->update($attributes);

        if ($status === 'awaiting_approval') {
            Revisions::notifyProofSent($proof);

            if ($proof->order) {
                $proof->order->recordProofEvent($proof, 
                    'proof_ready',
                    'Order proof sent for customer approval: ' . $proof->title
                );
                \App\Services\OrderStatusService::followProof($proof->order, 'sent');
            }
        }

        $fresh = $proof->fresh(['order.user', 'order.items', 'comments.user'])->loadCount('comments');

        return response()->json([
            'success' => true,
            'message' => 'Status updated successfully.',
            'data' => $this->proofPayload($fresh, true),
        ]);
    }

    /**
     * Get comments for this proof.
     */
    public function comments($id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);

        $comments = $proof->comments()
            ->with('user:id,name,email')
            ->latest('id')
            ->get()
            ->map(fn (EcommerceOrderProofComment $c) => $this->commentPayload($c))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $comments,
        ]);
    }

    /**
     * Admin adds a comment/response to the customer on this proof.
     */
    public function addComment(Request $request, $id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);

        $validated = $request->validate(array_merge([
            'comment' => ['required', 'string', 'max:5000'],
        ], Revisions::attachmentRules()));

        $comment = $proof->comments()->create([
            'user_id' => $request->user()?->id,
            'author_type' => 'admin',
            'comment' => $validated['comment'],
            'metadata' => [
                'source' => 'admin_panel',
                'version' => Revisions::versionOf($proof),
                'attachments' => Revisions::storeAttachments($request, $proof),
            ],
        ]);

        try {
            app(\App\Services\EmailNotificationService::class)->sendProofEvent('order_proof_comment_added', $proof, [
                'comment_text' => $validated['comment'],
                'commenter_name' => optional($request->user())->name ?: 'Mecarvi Staff',
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed to notify customer of proof comment: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Comment added successfully.',
            'data' => $this->commentPayload($comment->load('user:id,name,email')),
        ], 201);
    }

    /**
     * Delete proof.
     */
    public function destroy($id)
    {
        $proof = EcommerceOrderProof::findOrFail($id);
        $proof->delete();

        return response()->json([
            'success' => true,
            'message' => 'Order proof deleted successfully.',
        ]);
    }

    /**
     * Format proof payload.
     */
    private function proofPayload(EcommerceOrderProof $proof, bool $includeComments = false): array
    {
        $status = $this->normalizeStatus($proof->status);
        $metadata = $proof->metadata ?? [];
        $isExpired = $proof->expires_at && $proof->expires_at->isPast() && ! in_array($proof->status, ['approved', 'rejected'], true);
        $normalizedStatus = $isExpired ? 'expired' : $status;

        $order = $proof->order;
        $customerUser = $order?->user;

        // Extract product and specs info from order or metadata
        $firstItem = $order?->items?->first();
        $productName = $metadata['product_name'] ?? $firstItem?->product_name ?? 'Premium Business Cards';
        $productSpecs = $metadata['product_specs'] ?? 'Matte Finish • 350gsm';
        $itemCount = $metadata['item_count'] ?? ($order?->items?->count() ?: 2);
        $version = Revisions::versionOf($proof);

        // The proof's real files only, with normalized URLs
        $files = $metadata['files'] ?? [];
        if (empty($files)) {
            $files = ! $proof->file_url ? [] : [
                [
                    'name' => basename((string) $proof->file_path) ?: 'Proof_File',
                    'size' => '',
                    'url' => $proof->file_url,
                    'path' => $proof->file_path,
                    'uploaded_at' => optional($proof->created_at)->toIso8601String(),
                ],
            ];
        } else {
            $files = array_values(array_map(function ($file) {
                if (! is_array($file)) {
                    return $file;
                }
                $raw = $file['path'] ?? $file['url'] ?? null;
                $file['url'] = EcommerceOrderProof::normalizeStorageUrl($raw) ?? ($file['url'] ?? null);
                return $file;
            }, $files));
        }

        // Preview images gallery
        $previewImages = $metadata['preview_images'] ?? [];
        if (! empty($previewImages) && is_array($previewImages)) {
            $previewImages = array_values(array_map(function ($img) {
                if (! is_array($img)) {
                    return $img;
                }
                $raw = $img['path'] ?? $img['url'] ?? null;
                $img['url'] = EcommerceOrderProof::normalizeStorageUrl($raw) ?? ($img['url'] ?? null);
                return $img;
            }, $previewImages));
        } else {
            $fallbackPreview = $proof->preview_url ?: $proof->file_url;
            $previewImages = $fallbackPreview
                ? [['id' => 'preview-1', 'label' => 'Preview', 'url' => $fallbackPreview]]
                : [];
        }

        $payload = [
            'id' => $proof->id,
            'proof_code' => $proof->reference_code ?: '#PH-2024-' . str_pad($proof->id, 4, '0', STR_PAD_LEFT),
            'reference_code' => $proof->reference_code,
            'revision_limit' => $proof->revision_limit,
            'deadline_timezone' => $proof->deadline_timezone,
            'details' => $this->detailsPayload($proof->details),
            'submitted_at' => $metadata['sent_at'] ?? null,
            'order_id' => $proof->order_id,
            'order_number' => $order?->order_number ?: ('#OR-2024-' . str_pad($proof->order_id, 4, '0', STR_PAD_LEFT)),
            'order_date' => $order?->created_at ? $order->created_at->format('M d, Y') : 'May 20, 2024',
            'order_amount' => $order?->total_amount ? ('$' . number_format((float) $order->total_amount, 2)) : '$129.50',
            'order_items_count' => $itemCount,
            'customer' => [
                'id' => $customerUser?->id,
                'name' => $order?->customer_name ?: ($customerUser?->name ?: 'John Doe'),
                'email' => $order?->customer_email ?: ($customerUser?->email ?: 'john@email.com'),
                'phone' => $order?->customer_phone ?: '+1 (555) 123-4587',
                'avatar' => $customerUser?->avatar,
                'account_number' => $this->accountNumber($customerUser),
                'address_lines' => $this->addressLines($order?->billing_address ?: ($order?->shipping_address ?: $customerUser?->address)),
            ],
            'order_type' => $this->orderTypeLabel($order),
            'updated_label' => optional($proof->updated_at ?? $proof->created_at)->format('M j, Y • h:i A'),
            'product' => [
                'name' => $productName,
                'specs' => $productSpecs,
                'quantity' => $metadata['product_quantity'] ?? '500 Qty',
                'items_count' => $itemCount,
            ],
            'proof_type' => $proof->proof_type ?: 'Digital Proof',
            'title' => $proof->title ?: 'Business Card - Final Layout',
            'version' => $version,
            'status' => $normalizedStatus,
            'status_label' => $this->statusLabel($normalizedStatus),
            'file_path' => $proof->file_path,
            'file_url' => $proof->file_url,
            'preview_file_path' => $proof->preview_file_path,
            'preview_url' => $proof->preview_url,
            'view_mode' => $metadata['view_mode'] ?? 'Combined in One PDF (Recommended)',
            'message_to_customer' => $metadata['message_to_customer'] ?? '',
            'internal_notes' => $metadata['internal_notes'] ?? '',
            'notify_customer' => (bool) ($metadata['notify_customer'] ?? true),
            'allow_customer_reply' => (bool) ($metadata['allow_customer_reply'] ?? true),
            'response_due_date' => Revisions::deadlineDate($proof),
            'expires_at' => optional($proof->expires_at)->toIso8601String(),
            'approved_at' => optional($proof->approved_at)->toIso8601String(),
            'rejected_at' => optional($proof->rejected_at)->toIso8601String(),
            'reviewed_at' => optional($proof->reviewed_at)->toIso8601String(),
            'rejection_reason' => $proof->rejection_reason,
            'files' => $files,
            'preview_images' => $previewImages,
            'metadata' => $metadata,
            'comments_count' => (int) ($proof->comments_count ?? 0),
            'created_at' => optional($proof->created_at)->toIso8601String(),
            'formatted_created_at' => optional($proof->created_at)->format('M d, Y • h:i A') ?: 'May 22, 2024 • 10:24 AM',
            'updated_at' => optional($proof->updated_at)->toIso8601String(),
        ];

        if ($includeComments) {
            $payload['comments'] = $proof->relationLoaded('comments')
                ? $proof->comments->map(fn (EcommerceOrderProofComment $comment) => $this->commentPayload($comment))->values()
                : [];
        }

        return $payload;
    }

    /** Order speed shown on the proof card: Standard, Rush, Priority (from the checkout turnaround) or Replacement. */
    private function orderTypeLabel($order): string
    {
        if (! $order) {
            return 'Standard';
        }
        if ($order->is_replacement || ($order->order_type ?? '') === 'replacement') {
            return 'Replacement';
        }
        $meta = is_array($order->metadata) ? $order->metadata : (json_decode((string) $order->metadata, true) ?: []);
        $turnaround = strtolower((string) ($meta['turnaround_time'] ?? ''));
        if (str_contains($turnaround, 'rush')) {
            return 'Rush';
        }
        if (str_contains($turnaround, 'priority') || str_contains($turnaround, 'express')) {
            return 'Priority';
        }

        return 'Standard';
    }

    /** Same account number the Customer/Business pages show (stored, else ME/MEB + year + id). */
    private function accountNumber($user): ?string
    {
        if (! $user) {
            return null;
        }
        $isBusiness = strtolower((string) ($user->role ?? '')) === 'business' || ! empty($user->business_name);
        $acct = (string) ($user->customer_account_number ?? '');
        if ($acct !== '') {
            return $isBusiness && str_starts_with($acct, 'ME') && ! str_starts_with($acct, 'MEB') ? 'MEB' . substr($acct, 2) : $acct;
        }
        $year = $user->created_at ? $user->created_at->format('Y') : now()->format('Y');

        return ($isBusiness ? 'MEB' : 'ME') . $year . str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
    }

    /** Address as "street, suite" / "city, ST zip" lines. */
    private function addressLines($raw): array
    {
        if (is_string($raw) && str_starts_with(trim($raw), '{')) {
            $raw = json_decode($raw, true);
        }
        if (is_array($raw)) {
            $line1 = trim(implode(', ', array_filter([$raw['street'] ?? $raw['address_line1'] ?? $raw['address'] ?? $raw['line1'] ?? null, $raw['suite'] ?? $raw['address_line2'] ?? $raw['line2'] ?? null])));
            $state = trim(($raw['state'] ?? '') . ' ' . ($raw['zip'] ?? $raw['postal_code'] ?? $raw['zip_code'] ?? ''));
            $line2 = trim(implode(', ', array_filter([$raw['city'] ?? null, $state ?: null])));

            return array_values(array_filter([$line1, $line2]));
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\n]/', (string) $raw))));
        if (count($parts) <= 2) {
            return $parts;
        }

        return [implode(', ', array_slice($parts, 0, -2)), implode(', ', array_slice($parts, -2))];
    }

    /** Builder sections with public URLs added to every stored file. */
    private function detailsPayload(?array $details): ?array
    {
        if (! $details) {
            return null;
        }
        foreach (['uploads', 'mockups', 'deliverables'] as $group) {
            $details[$group] = array_map(function ($file) {
                if (is_array($file) && ! empty($file['path'])) {
                    $file['url'] = EcommerceOrderProof::normalizeStorageUrl($file['path']);
                }
                return $file;
            }, (array) ($details[$group] ?? []));
        }

        return $details;
    }

    /**
     * Format comment payload.
     */
    private function commentPayload(EcommerceOrderProofComment $comment): array
    {
        return [
            'id' => $comment->id,
            'proof_id' => $comment->proof_id,
            'user_id' => $comment->user_id,
            'author_type' => $comment->author_type,
            'author_name' => $comment->user?->name ?? ($comment->author_type === 'admin' ? 'Design Team' : 'Customer'),
            'author_email' => $comment->user?->email,
            'comment' => $comment->comment,
            'metadata' => $comment->metadata ?? [],
            'kind' => $comment->metadata['kind'] ?? null,
            'version' => $comment->metadata['version'] ?? null,
            'attachments' => Revisions::attachmentPayload($comment->metadata),
            'created_at' => optional($comment->created_at)->toIso8601String(),
            'formatted_created_at' => optional($comment->created_at)->format('M d, Y • h:i A'),
        ];
    }

    private function normalizeStatus(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'approved' => 'approved',
            'rejected' => 'rejected',
            'revision_requested', 'revision-requested', 'needs_revision', 'changes_requested', 'changes-requested' => 'revision_requested',
            'in_progress', 'progress' => 'revision_requested',
            'expired' => 'expired',
            'draft' => 'draft',
            'pending', 'pending_review', 'pending-review' => 'awaiting_approval',
            default => 'awaiting_approval',
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'revision_requested' => 'Changes Requested',
            'expired' => 'Expired',
            'draft' => 'Draft',
            default => 'Pending Review',
        };
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
    /**
     * Real trend: proofs created in the last 7 days vs the 7 days before.
     */
    private function weekTrend(\Illuminate\Support\Collection $rows, string $periodKey = 'period'): array
    {
        $now = now();
        $current = $rows->filter(fn ($r) => $r->created_at && $r->created_at->gte($now->copy()->subDays(7)))->count();
        $previous = $rows->filter(fn ($r) => $r->created_at
            && $r->created_at->lt($now->copy()->subDays(7))
            && $r->created_at->gte($now->copy()->subDays(14)))->count();

        if ($current === $previous) {
            return ['trend' => 'No change', 'trend_direction' => 'flat', $periodKey => 'vs previous 7 days'];
        }
        if ($previous === 0) {
            return ['trend' => '+' . $current . ' new', 'trend_direction' => 'up', $periodKey => 'in the last 7 days'];
        }
        $pct = round((($current - $previous) / $previous) * 100, 1);

        return [
            'trend' => ($pct > 0 ? '+' : '') . $pct . '%',
            'trend_direction' => $pct > 0 ? 'up' : 'down',
            $periodKey => 'vs previous 7 days',
        ];
    }
}
