<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\EcommerceDispute;
use App\Models\EcommerceDisputeMessage;
use Illuminate\Http\Request;

/**
 * Two-way message thread on a dispute.
 *  - Customers see (and post) customer-visible messages on their own disputes.
 *  - Admins see everything, including internal notes, and can post either kind.
 */
class EcommerceDisputeMessageController extends Controller
{
    public function __construct(private \App\Services\DisputeCaseService $cases)
    {
    }

    public function index(Request $request, $disputeId)
    {
        $dispute = $this->resolveDispute($disputeId);
        if (!$dispute) {
            return response()->json(['success' => false, 'message' => 'Dispute not found'], 404);
        }

        $staff = $this->isStaff($request);
        if (!$staff && !$dispute->isAccessibleTo($request->user(), $request->input('email'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $query = $dispute->messages()->with('user:id,name');
        if (!$staff) {
            $query->where('is_internal', false);
        }

        $messages = $query->get();

        return response()->json([
            'success' => true,
            'data' => $staff ? $messages : $this->cases->customerThread($dispute, $messages),
        ]);
    }

    public function store(Request $request, $disputeId)
    {
        $dispute = $this->resolveDispute($disputeId);
        if (!$dispute) {
            return response()->json(['success' => false, 'message' => 'Dispute not found'], 404);
        }

        $staff = $this->isStaff($request);
        if (!$staff && !$dispute->isAccessibleTo($request->user(), $request->input('email'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!$staff && in_array($dispute->status, EcommerceDispute::FINAL_STATUSES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'This dispute is closed. Please open a new dispute if you still need help.',
            ], 422);
        }

        $validated = $request->validate(array_merge([
            'body' => ['nullable', 'string', 'max:5000'],
            'is_internal' => ['sometimes', 'boolean'],
        ], \App\Services\DisputeCaseService::fileRules('files')), [
            'files.*.mimes' => 'Attach a JPG, PNG, PDF, Word or Excel file.',
            'files.*.max' => 'Each file can be up to 10 MB.',
            'files.max' => 'You can attach up to 5 files at a time.',
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        $files = array_values(array_filter((array) $request->file('files', [])));
        if ($body === '' && !$files) {
            return response()->json([
                'success' => false,
                'message' => 'Write a message or attach a file.',
                'errors' => ['body' => ['Write a message or attach a file.']],
            ], 422);
        }
        $attachments = $this->cases->storeFiles($files, $dispute);

        // Only staff can write internal notes; customers can never create them.
        $isInternal = $staff && (bool) ($validated['is_internal'] ?? false);

        $user = $request->user();
        $message = EcommerceDisputeMessage::create([
            'ecommerce_dispute_id' => $dispute->id,
            'user_id' => $user?->id,
            'sender_type' => $staff ? EcommerceDisputeMessage::SENDER_ADMIN : EcommerceDisputeMessage::SENDER_CUSTOMER,
            'sender_name' => $staff
                ? ($user?->name ?: 'Mecarvi Support')
                : ($dispute->customer_name ?: ($user?->name ?: 'Customer')),
            'body' => $body !== '' ? $body : (count($attachments) === 1 ? 'Sent an attachment' : 'Sent attachments'),
            'attachments' => $attachments ?: null,
            'is_internal' => $isInternal,
        ]);

        $cases = $this->cases;
        if (!$isInternal) {
            $dispute->touch();
        }
        if (!$staff) {
            $cases->logCustomerResponse($dispute, $message->body);
            // A customer answering an "Awaiting Customer Response" case moves it back into review.
            if ($dispute->status === 'Awaiting Customer Response') {
                $cases->changeStatus($dispute, 'Under Review', null, null, 'Customer responded; dispute is back in review.');
            }
        } else {
            $cases->log($dispute, $isInternal ? 'note' : 'admin_message', $isInternal ? 'Internal Note Added' : 'Message Sent', mb_strimwidth($message->body, 0, 140, '…'), 'admin', $message->sender_name, $cases->department($user));
        }

        return response()->json([
            'success' => true,
            'message' => $isInternal ? 'Internal note added.' : 'Message sent.',
            'data' => $staff ? $message->load('user:id,name') : $this->cases->customerMessage($message),
        ], 201);
    }

    private function isStaff(Request $request): bool
    {
        $user = $request->user();

        return $request->is('*admin/*') || ($user && ($user->hasAdminAccess() || $user->isSuperAdmin()));
    }

    private function resolveDispute($id): ?EcommerceDispute
    {
        if (is_numeric($id) && request()->user()) {
            return EcommerceDispute::where('id', (int) $id)
                ->orWhere('dispute_number', (string) $id)
                ->first();
        }

        return EcommerceDispute::where('dispute_number', (string) $id)->first();
    }
}
