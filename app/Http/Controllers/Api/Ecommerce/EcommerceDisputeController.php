<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\EcommerceDispute;
use App\Models\EcommerceDisputeType;
use App\Models\EcommerceOrder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class EcommerceDisputeController extends Controller
{
    private const ALLOWED_STATUSES = EcommerceDispute::STATUSES;

    public function index(Request $request)
    {
        $user = $request->user();

        $query = EcommerceDispute::query()->with(['order.items', 'disputeType.questions'])->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        // The public "track a dispute" box sends what was typed as both values: an order or a dispute number.
        if ($request->filled('order_number') && $request->input('order_number') !== $request->input('search')) {
            $query->whereRaw('LOWER(order_number) LIKE ?', ['%' . strtolower($request->input('order_number')) . '%']);
        }

        if ($request->filled('dispute_type_id')) {
            $query->where('dispute_type_id', $request->input('dispute_type_id'));
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $like = '%' . strtolower($search) . '%';
            $query->where(function ($q) use ($like) {
                foreach (['dispute_number', 'order_number', 'customer_name', 'type', 'dispute_type_name', 'description'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                }
            });
        }

        $isAdmin = $request->is('*admin/*') || ($user && ($user->hasAdminAccess() || $user->isSuperAdmin()));

        if (!$isAdmin) {
            if ($user) {
                $query->ownedBy($user);
            } else {
                // Public lookup: exact order number or dispute number only (no fuzzy search),
                // so guests cannot enumerate other customers' disputes.
                $lookup = trim((string) ($request->input('order_number') ?: $request->input('search')));
                if ($lookup === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Guest lookup requires order_number or search.',
                    ], 422);
                }

                $query->where(function ($q) use ($lookup) {
                    $q->whereRaw('LOWER(order_number) = ?', [strtolower($lookup)])->orWhereRaw('LOWER(dispute_number) = ?', [strtolower($lookup)]);
                });
            }
        }

        $perPage = max(1, min((int) $request->input('per_page', 15), 100));
        $data = $query->paginate($perPage);

        if (!$isAdmin) {
            // Customers never receive internal case fields; guests only get the status summary.
            $data->getCollection()->each->forCustomer(!$user);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_number' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'dispute_type_id' => ['nullable', 'integer', 'exists:ecommerce_dispute_types,id'],
            'dispute_type_name' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:255'],
            'issue_type' => ['nullable', 'string', 'max:255'],
            'reason' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'expected_resolution' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'related_to' => ['nullable', 'string', 'max:255'],
            'transaction_id' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:255'],
            'items' => ['nullable'],
            'answers' => ['nullable'],
            'status' => ['nullable', Rule::in(self::ALLOWED_STATUSES)],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'evidence' => ['nullable', 'array', 'max:10'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf,mp4,mov', 'max:20480'],
        ]);

        // Files uploaded in answer to a question follow the same rules as evidence files.
        $questionFiles = array_filter($request->allFiles(), fn ($key) => (bool) preg_match('/^(question_file_|qfile_)/', (string) $key), ARRAY_FILTER_USE_KEY);
        $fileRules = [];
        foreach ($questionFiles as $key => $files) {
            $fileRules[is_array($files) ? "{$key}.*" : $key] = ['file', 'mimes:jpg,jpeg,png,webp,pdf,mp4,mov', 'max:20480'];
            if (is_array($files)) {
                $fileRules[$key] = ['array', 'max:10'];
            }
        }
        $request->validate($fileRules, [
            '*.mimes' => 'Upload a JPG, PNG, PDF or MP4 file.',
            '*.*.mimes' => 'Upload JPG, PNG, PDF or MP4 files.',
        ]);

        $user = $request->user();
        $isStaff = $this->isStaff($request);

        // A customer can only file disputes against orders on their own account.
        $linkedOrder = !empty($validated['order_number'])
            ? EcommerceOrder::where('order_number', $validated['order_number'])->first()
            : null;
        // A dispute must reference a real order when an order number is given.
        if (!empty($validated['order_number']) && !$linkedOrder) {
            return response()->json([
                'success' => false,
                'message' => 'No order found with that order number.',
            ], 422);
        }

        if ($user && !$isStaff && $linkedOrder && $linkedOrder->user_id && (int) $linkedOrder->user_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'This order does not belong to your account.',
            ], 403);
        }

        // Guests (and accounts the order was not placed with) must know the email the order was placed with.
        if (!$isStaff && $linkedOrder && (!$user || !$linkedOrder->user_id)) {
            $orderEmails = array_filter(array_map(fn ($e) => strtolower(trim((string) $e)), [$linkedOrder->customer_email, $linkedOrder->user?->email]));
            $given = strtolower(trim((string) ($user?->email ?: ($validated['email'] ?? ''))));
            if ($orderEmails && !in_array($given, $orderEmails, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The email does not match this order. Use the email the order was placed with.',
                ], 422);
            }
        }

        // The disputed amount can never be more than the order itself.
        if (!$isStaff && $linkedOrder && isset($validated['amount'])) {
            $validated['amount'] = min((float) $validated['amount'], (float) $linkedOrder->total_amount);
        }

        // Only staff can set a dispute status; new disputes always start as Open.
        if (!$isStaff) {
            unset($validated['status']);
        }

        // Resolve dispute type name
        $disputeTypeName = $validated['dispute_type_name'] ?? null;
        if (!empty($validated['dispute_type_id'])) {
            $typeModel = EcommerceDisputeType::find($validated['dispute_type_id']);
            if ($typeModel) {
                $disputeTypeName = $typeModel->name;
            }
        }

        $typeLabel = $disputeTypeName
            ?? $validated['issue_type']
            ?? $validated['type']
            ?? $validated['reason']
            ?? 'General Dispute';

        // Parse items
        $items = $validated['items'] ?? null;
        if (is_string($items)) {
            $items = json_decode($items, true) ?: [];
        }

        // Parse answers
        $answers = $validated['answers'] ?? null;
        if (is_string($answers)) {
            $answers = json_decode($answers, true) ?: [];
        }
        if (!is_array($answers)) {
            $answers = [];
        }

        // Question uploads stay with their answer and are also evidence, so our team sees them on the case.
        $evidenceFiles = [];
        foreach ($questionFiles as $fileKey => $uploadedFile) {
            $fieldKey = preg_replace('/^(question_file_|qfile_)/', '', $fileKey);
            $paths = array_map(
                fn ($f) => Storage::url($f->store('disputes/evidence', 'public')),
                array_values(is_array($uploadedFile) ? $uploadedFile : [$uploadedFile])
            );
            $answers[$fieldKey] = is_array($uploadedFile) ? $paths : $paths[0];
            $evidenceFiles = array_merge($evidenceFiles, $paths);
        }

        // General evidence files
        if ($request->hasFile('evidence')) {
            foreach ($request->file('evidence') as $file) {
                $evidenceFiles[] = Storage::url($file->store('disputes/evidence', 'public'));
            }
        }

        $description = $validated['description'] ?? '';
        if (empty($description) && !empty($answers)) {
            // Build a human-readable description summary from answers
            $labels = isset($typeModel) && $typeModel ? $typeModel->questions()->pluck('label', 'field_key') : collect();
            $lines = [];
            foreach ($answers as $k => $v) {
                if (is_array($v)) {
                    $v = implode(', ', array_map(function ($item) {
                        return (is_string($item) && (str_starts_with($item, '/storage') || str_starts_with($item, 'http'))) ? '[Attached file]' : $item;
                    }, $v));
                } elseif (is_string($v) && (str_starts_with($v, '/storage') || str_starts_with($v, 'http'))) {
                    $v = '[Attached file]';
                }
                $lines[] = rtrim((string) ($labels[$k] ?? ucfirst(str_replace('_', ' ', $k))), ': ') . ': ' . $v;
            }
            $description = implode("\n", $lines);
        }
        if (empty($description)) {
            $description = !empty($validated['order_number'])
                ? "Dispute filed for order " . $validated['order_number']
                : "Dispute filed: " . $typeLabel;
        }

        $order = $linkedOrder;
        $customerName = $validated['customer_name'] ?? $validated['name'] ?? $user?->name ?? $order?->customer_name;
        $customerEmail = $validated['email'] ?? $user?->email ?? $order?->customer_email;
        $customerPhone = $validated['phone'] ?? $user?->phone ?? $order?->customer_phone;
        $userId = $user?->id ?? $order?->user_id ?? null;

        $payload = [
            'dispute_number' => $this->generateDisputeNumber(),
            'order_number' => $validated['order_number'] ?? null,
            'customer_name' => $customerName,
            'user_id' => $userId,
            'dispute_type_id' => $validated['dispute_type_id'] ?? null,
            'dispute_type_name' => $disputeTypeName,
            'type' => $typeLabel,
            'status' => $isStaff ? ($validated['status'] ?? 'Open') : 'Open',
            'description' => $description,
            'expected_resolution' => $validated['expected_resolution'] ?? null,
            'items' => $items,
            'answers' => $answers,
            'amount' => $validated['amount'] ?? 0,
            'evidence' => $evidenceFiles,
            'reason' => $validated['issue_type'] ?? $validated['reason'] ?? null,
            'category' => $validated['category'] ?? null,
            'related_to' => $validated['related_to'] ?? null,
            'transaction_id' => $validated['transaction_id'] ?? null,
            'transaction_date' => $validated['transaction_date'] ?? null,
            'payment_method' => $validated['payment_method'] ?? null,
        ];

        if (Schema::hasColumn((new EcommerceDispute)->getTable(), 'email') && $customerEmail) {
            $payload['email'] = $customerEmail;
        }

        if (Schema::hasColumn((new EcommerceDispute)->getTable(), 'phone') && $customerPhone) {
            $payload['phone'] = $customerPhone;
        }

        $item = EcommerceDispute::create($payload);
        app(\App\Services\DisputeCaseService::class)->logSubmitted($item);

        // Notify customer of new dispute submission & record order status event
        try {
            if (class_exists(\App\Services\EmailNotificationService::class)) {
                app(\App\Services\EmailNotificationService::class)->sendDisputeEvent('dispute_opened', $item);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Failed to notify customer of dispute submission: ' . $e->getMessage());
        }

        if ($item->order && method_exists($item->order, 'recordStatusEvent')) {
            $item->order->recordStatusEvent(
                'dispute_opened',
                'Dispute opened: ' . $item->dispute_number . ' (' . $item->type . ')',
                $item->description
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Dispute submitted successfully.',
            'data' => [
                'dispute' => $this->present($request, $item->load(['disputeType.questions', 'order.items'])),
                'reference' => $item->dispute_number,
            ],
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $item = $this->resolveDispute($id);

        if (!$item) {
            return response()->json(['success' => false, 'message' => 'Dispute not found'], 404);
        }

        if (!$this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->present($request, $item->load(['disputeType.questions', 'order.items'])),
        ]);
    }

    public function update(Request $request, $id)
    {
        $item = $this->resolveDispute($id);
        if (!$item) {
            return response()->json(['success' => false, 'message' => 'Dispute not found'], 404);
        }

        $user = $request->user();
        if (!$this->canAccess($request, $item)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $rules = [
            'description' => ['sometimes', 'string', 'max:5000'],
            'type' => ['sometimes', 'string', 'max:255'],
            'issue_type' => ['sometimes', 'string', 'max:255'],
            'customer_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', Rule::in(self::ALLOWED_STATUSES)],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'expected_resolution' => ['sometimes', 'nullable', 'string', 'max:255'],
            'evidence' => ['nullable', 'array', 'max:10'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf,mp4,mov', 'max:20480'],
        ];
        $validated = $request->validate($rules);

        $isAdmin = $this->isStaff($request);
        if (!$isAdmin) {
            if (array_key_exists('status', $validated)) {
                return response()->json(['success' => false, 'message' => 'Only admins can change dispute status'], 403);
            }
            if (in_array($item->status, array_merge(['Resolved'], EcommerceDispute::FINAL_STATUSES), true)) {
                return response()->json(['success' => false, 'message' => 'This dispute is closed and can no longer be edited.'], 422);
            }
            // Customers may only correct their own submission details; never case fields or money.
            $validated = array_intersect_key($validated, array_flip([
                'description', 'expected_resolution', 'phone', 'email', 'evidence',
            ]));
        }

        if (isset($validated['issue_type']) && !isset($validated['type'])) {
            $validated['type'] = $validated['issue_type'];
            unset($validated['issue_type']);
        }

        if (Schema::hasColumn((new EcommerceDispute)->getTable(), 'evidence') && $request->hasFile('evidence')) {
            $files = is_array($item->evidence) ? $item->evidence : [];
            foreach ($request->file('evidence') as $file) {
                $files[] = Storage::url($file->store('disputes/evidence', 'public'));
            }
            $validated['evidence'] = $files;
        }

        $newStatus = $validated['status'] ?? null;
        unset($validated['status']);
        $item->update($validated);

        // Status changes go through the case service: activity log, order event and customer email.
        if ($newStatus && $newStatus !== $item->status) {
            app(\App\Services\DisputeCaseService::class)->changeStatus($item, $newStatus, $user, $validated['admin_notes'] ?? null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Dispute updated successfully.',
            'data' => $this->present($request, $item->fresh(['order.items', 'disputeType.questions'])),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        // Customers cannot delete disputes: the record is the audit trail for the case.
        if (!$this->isStaff($request)) {
            return response()->json(['success' => false, 'message' => 'Only admins can delete disputes'], 403);
        }

        $item = $this->resolveDispute($id);
        if (!$item) {
            return response()->json(['success' => false, 'message' => 'Dispute not found'], 404);
        }

        $item->delete();

        return response()->json(['success' => true, 'message' => 'Dispute deleted successfully']);
    }

    private function isStaff(Request $request): bool
    {
        $user = $request->user();

        return $request->is('*admin/*') || ($user && ($user->hasAdminAccess() || $user->isSuperAdmin()));
    }

    private function resolveDispute($id): ?EcommerceDispute
    {
        // Numeric row ids are only accepted from signed-in users, so guests cannot walk sequential ids.
        if (is_numeric($id) && request()->user()) {
            return EcommerceDispute::where('id', (int) $id)
                ->orWhere('dispute_number', (string) $id)
                ->first();
        }

        return EcommerceDispute::where('dispute_number', (string) $id)->first();
    }

    private function canAccess(Request $request, EcommerceDispute $item): bool
    {
        return $this->isStaff($request) || $item->isAccessibleTo($request->user(), $request->input('email'));
    }

    private function present(Request $request, EcommerceDispute $item): EcommerceDispute
    {
        return $this->isStaff($request) ? $item : $item->forCustomer(!$request->user());
    }

    private function generateDisputeNumber(): string
    {
        $date = now()->format('Ymd');
        $random = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        return "DSP-{$date}-{$random}";
    }
}
