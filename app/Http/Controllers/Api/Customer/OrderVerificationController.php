<?php

namespace App\Http\Controllers\Api\Customer;

use App\Exceptions\OrderRuleException;
use App\Http\Controllers\Controller;
use App\Models\EcommerceOrderVerification;
use App\Models\User;
use App\Services\OrderVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderVerificationController extends Controller
{
    /** The customer's own verifications, or those of guest orders placed with their email. */
    private function ownedBy(User $user)
    {
        $email = strtolower(trim((string) $user->email));

        return EcommerceOrderVerification::with(['order.items.product'])->where(function ($q) use ($user, $email) {
            $q->where('user_id', $user->id)
                ->orWhereHas('order', function ($order) use ($user, $email) {
                    $order->where('user_id', $user->id);
                    if ($email !== '') {
                        $order->orWhere(fn ($guest) => $guest->whereNull('user_id')->whereRaw('LOWER(customer_email) = ?', [$email]));
                    }
                });
        });
    }

    private function findOwned(Request $request, $id): EcommerceOrderVerification
    {
        $user = $request->user();
        if (! $user) {
            throw new OrderRuleException('Unauthenticated.', 401);
        }
        $clean = ltrim((string) $id, '#');
        $found = $this->ownedBy($user)
            ->where(function ($q) use ($clean) {
                $q->whereIn('order_number', [$clean, '#' . $clean]);
                if (ctype_digit($clean)) {
                    $q->orWhere('id', (int) $clean);
                }
            })
            ->latest('id')->first();
        if (! $found) {
            throw new OrderRuleException('Verification request not found.', 404);
        }

        return $found;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $all = $user ? $this->ownedBy($user)->latest()->get() : collect();
        $groups = [
            'completed' => OrderVerificationService::PASSED,
            'pending' => ['pending', 'pending_documents', 'reviewing', 'submitted', 'under_review'],
            'action_required' => ['action_required', 'expired'],
            'declined' => ['declined'],
        ];
        $groups['pending_documents'] = $groups['pending'];

        $rows = $all;
        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            $rows = $all->whereIn('status', $groups[$status] ?? [$status]);
        }

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn ($v) => OrderVerificationService::customerPayload($v))->values(),
            'stats' => [
                'total_requests' => $all->count(),
                'pending_documents' => $all->whereIn('status', $groups['pending'])->count(),
                'completed' => $all->whereIn('status', $groups['completed'])->count(),
                'action_required' => $all->whereIn('status', $groups['action_required'])->count(),
                'declined' => $all->whereIn('status', $groups['declined'])->count(),
            ],
        ]);
    }

    public function show(Request $request, $id)
    {
        return response()->json(['success' => true, 'data' => OrderVerificationService::customerPayload($this->findOwned($request, $id))]);
    }

    public function uploadDocuments(Request $request, $id)
    {
        $owned = $this->findOwned($request, $id);
        $request->validate([
            'document_type' => 'nullable|string|max:150',
            'note' => 'nullable|string|max:2000',
            'files' => 'required|array|min:1|max:20',
            'files.*' => 'required|file|mimes:jpg,jpeg,png,webp,heic,heif,pdf|max:15360',
            'file_types' => 'nullable|array',
            'file_types.*' => 'nullable|string|max:150',
            'file_labels.*' => 'nullable|string|max:100',
        ], [
            'files.required' => 'Choose at least one document to upload.',
            'files.*.mimes' => 'Documents must be images (JPG, PNG, WEBP, HEIC) or PDF files.',
            'files.*.max' => 'Each document must be 15 MB or smaller.',
        ]);

        $v = DB::transaction(function () use ($request, $owned) {
            $v = EcommerceOrderVerification::whereKey($owned->id)->lockForUpdate()->first();
            if (! in_array($v->status, OrderVerificationService::OPEN, true)) {
                throw new OrderRuleException('This verification is closed, so documents can no longer be uploaded.');
            }
            if ($v->deadline_at?->isPast()) {
                throw new OrderRuleException('The deadline for this verification has passed. Please contact us.');
            }

            $documents = array_values((array) ($v->submitted_documents ?? []));
            $added = [];
            foreach ($request->file('files') as $i => $file) {
                $category = trim((string) ($request->input("file_types.{$i}") ?: $request->input('document_type') ?: 'Supporting Document'));
                $label = trim((string) $request->input("file_labels.{$i}"));
                $added[] = array_merge(OrderVerificationService::placeholder($category, 'doc_' . Str::lower(Str::random(12))), [
                    'name' => $category . ($label !== '' ? " [{$label}]" : '') . ' (' . $file->getClientOriginalName() . ')',
                    'label' => $label ?: null,
                    'path' => $file->store("verifications/{$v->id}", 'local'),
                    'status' => 'submitted',
                    'submitted_at' => Carbon::now()->format('M d, Y • h:i A'),
                ]);
            }
            // A file takes the place of the empty or rejected entry it was asked for.
            $sent = array_map(fn ($d) => strtolower($d['category']), $added);
            $documents = array_values(array_filter($documents, fn ($d) => ! in_array($d['status'] ?? '', ['pending', 'rejected'], true)
                || ! in_array(strtolower((string) ($d['category'] ?? $d['name'] ?? '')), $sent, true)));
            $documents = array_merge($documents, $added);

            $missing = OrderVerificationService::missing($v, $documents);
            if ($missing && $v->allow_partial === false) {
                throw new OrderRuleException('All required documents must be uploaded together. Missing: ' . implode(', ', $missing) . '.');
            }

            $v->update([
                'submitted_documents' => $documents,
                'status' => $missing ? 'action_required' : 'under_review',
                'customer_notes' => $request->filled('note') ? $request->input('note') : $v->customer_notes,
                'timeline' => OrderVerificationService::timeline($v, $missing ? 'Some Documents Submitted' : 'Customer Response Submitted'),
            ]);
            $v->order?->recordStatusEvent('verification_submitted', 'Verification documents submitted');

            return $v;
        });

        $missing = OrderVerificationService::missing($v);
        OrderVerificationService::notify(
            $v,
            'order_verification_submitted',
            "Documents received for {$v->order_number}",
            $missing ? 'We received your documents. Still needed: ' . implode(', ', $missing) . '.' : 'We received your documents and will review them.'
        );

        return response()->json([
            'success' => true,
            'message' => $missing ? 'Documents uploaded. Still needed: ' . implode(', ', $missing) . '.' : 'Verification documents uploaded successfully!',
            'data' => OrderVerificationService::customerPayload($v->fresh()),
        ]);
    }

    public function addNote(Request $request, $id)
    {
        $v = $this->findOwned($request, $id);
        $validated = $request->validate(['note' => 'required|string|max:2000']);
        if (! in_array($v->status, array_merge(OrderVerificationService::OPEN, ['expired']), true)) {
            throw new OrderRuleException('This verification is closed.');
        }
        $v->update([
            'customer_notes' => $validated['note'],
            'internal_notes' => OrderVerificationService::notes($v, $validated['note'], 'Customer Note'),
        ]);
        $v->order?->logActivity('verification_customer_note', 'Verification Note from Customer', $validated['note']);

        return response()->json(['success' => true, 'message' => 'Note added successfully!', 'data' => OrderVerificationService::customerPayload($v->fresh())]);
    }

    /** Signed, short-lived link to one private document. */
    public function document(EcommerceOrderVerification $verification, string $document)
    {
        return OrderVerificationService::file($verification, $document);
    }
}
