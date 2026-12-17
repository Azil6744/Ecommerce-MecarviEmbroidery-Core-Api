<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcommerceDispute;
use App\Models\EcommerceDisputeMessage;
use App\Services\AdminFormOptions;
use App\Services\DisputeCaseService;
use App\Support\ConversationMessageContent;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin > Disputes Management (2026-12-16 mockups).
 *  GET    /admin/dispute-cases                 cards + stat boxes (search, status, paging)
 *  GET    /admin/dispute-cases/options         Resolution dropdowns (Settings > Variables > Disputes)
 *  GET    /admin/dispute-cases/{id}            Dispute Details popup
 *  PATCH  /admin/dispute-cases/{id}/status     change status (card menu)
 *  POST   /admin/dispute-cases/{id}/messages   conversation message or internal note (rich text + files)
 *  POST   /admin/dispute-cases/{id}/resolution save the resolution
 *  DELETE /admin/dispute-cases/{id}
 */
class AdminDisputeController extends Controller
{
    public function __construct(private DisputeCaseService $cases)
    {
    }

    public function index(Request $request)
    {
        $query = EcommerceDispute::query()->with(['order', 'user']);

        if ($request->filled('status') && $request->input('status') !== 'All') {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('search')) {
            $s = '%' . trim($request->string('search')->toString()) . '%';
            $query->where(function ($q) use ($s) {
                $q->where('dispute_number', 'like', $s)
                    ->orWhere('order_number', 'like', $s)
                    ->orWhere('customer_name', 'like', $s)
                    ->orWhere('email', 'like', $s)
                    ->orWhere('type', 'like', $s)
                    ->orWhere('dispute_type_name', 'like', $s)
                    ->orWhere('reason', 'like', $s)
                    ->orWhere('description', 'like', $s);
            });
        }

        $perPage = max(1, min((int) $request->input('per_page', 6), 100));
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        $counts = EcommerceDispute::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn ($d) => $this->cases->card($d))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'stats' => [
                'total' => (int) $counts->sum(),
                'open' => (int) ($counts['Open'] ?? 0),
                'in_review' => (int) ($counts['Under Review'] ?? 0),
                'escalated' => (int) ($counts['Escalated'] ?? 0),
                'resolved' => (int) ($counts['Resolved'] ?? 0),
                'by_status' => collect(EcommerceDispute::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            ],
            'statuses' => EcommerceDispute::STATUSES,
        ]);
    }

    public function options(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => [
                'resolution_types' => AdminFormOptions::names('dispute_resolution_types', $request->query('resolution_type')),
                'resolution_statuses' => AdminFormOptions::names('dispute_resolution_statuses', $request->query('resolution_status')),
                'refund_methods' => AdminFormOptions::names('dispute_refund_methods', $request->query('refund_method')),
                'statuses' => EcommerceDispute::STATUSES,
            ],
        ]);
    }

    public function show($id)
    {
        $dispute = $this->find($id);
        if (! $dispute) {
            return $this->notFound();
        }

        return response()->json(['success' => true, 'data' => $this->cases->detail($dispute)]);
    }

    public function updateStatus(Request $request, $id)
    {
        $dispute = $this->find($id);
        if (! $dispute) {
            return $this->notFound();
        }

        $data = $request->validate([
            'status' => ['required', Rule::in(EcommerceDispute::STATUSES)],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $changed = $this->cases->changeStatus($dispute, $data['status'], $request->user(), $data['note'] ?? null);

        return response()->json([
            'success' => true,
            'message' => $changed ? "Dispute {$dispute->dispute_number} is now {$data['status']}." : 'Status unchanged.',
            'data' => $this->cases->detail($dispute->fresh()),
        ]);
    }

    public function storeMessage(Request $request, $id)
    {
        $dispute = $this->find($id);
        if (! $dispute) {
            return $this->notFound();
        }

        $request->validate(array_merge([
            'body' => ['nullable', 'string', 'max:20000'],
            'is_internal' => ['sometimes', 'boolean'],
        ], DisputeCaseService::fileRules('files')));

        $html = ConversationMessageContent::clean($request->input('body'));
        $files = array_values(array_filter((array) $request->file('files', [])));
        if (ConversationMessageContent::isBlank($html) && ! $files) {
            return response()->json(['success' => false, 'message' => 'Write a message or attach a file.', 'errors' => ['body' => ['Write a message or attach a file.']]], 422);
        }

        $internal = $request->boolean('is_internal');
        $user = $request->user();
        $plain = ConversationMessageContent::plain($html);
        $attachments = $this->cases->storeFiles($files, $dispute);

        $message = EcommerceDisputeMessage::create([
            'ecommerce_dispute_id' => $dispute->id,
            'user_id' => $user?->id,
            'sender_type' => EcommerceDisputeMessage::SENDER_ADMIN,
            'sender_name' => $user?->name ?: 'Mecarvi Support',
            'sender_department' => $this->cases->department($user),
            // Customer panels read the plain `body`; admin shows `body_html`.
            'body' => $plain !== '' ? $plain : (count($attachments) === 1 ? 'Sent an attachment' : 'Sent attachments'),
            'body_html' => ConversationMessageContent::isBlank($html) ? null : $html,
            'attachments' => $attachments ?: null,
            'is_internal' => $internal,
        ]);

        $this->cases->log(
            $dispute,
            $internal ? 'note' : 'admin_message',
            $internal ? 'Internal Note Added' : 'Message Sent',
            mb_strimwidth($plain !== '' ? $plain : 'Attachment added.', 0, 140, '…'),
            'admin',
            $user?->name ?: 'Mecarvi Support',
            $this->cases->department($user),
        );

        return response()->json([
            'success' => true,
            'message' => $internal ? 'Internal note saved.' : 'Message sent.',
            'data' => $this->cases->detail($dispute->fresh()),
        ], 201);
    }

    public function saveResolution(Request $request, $id)
    {
        $dispute = $this->find($id);
        if (! $dispute) {
            return $this->notFound();
        }

        $data = $request->validate(array_merge([
            'resolution_type' => ['required', 'string', 'max:255'],
            'resolution_status' => ['required', 'string', 'max:255'],
            'resolution_date' => ['nullable', 'date'],
            'resolution_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'refund_method' => ['nullable', 'string', 'max:255'],
            'resolution_message' => ['required', 'string', 'max:5000'],
            'resolution_notes' => ['nullable', 'string', 'max:10000'],
            'keep_files' => ['nullable', 'array'],
            'keep_files.*' => ['nullable', 'string'],
        ], DisputeCaseService::fileRules('files')));

        $isDenied = strcasecmp(trim($data['resolution_type']), 'Dispute Denied') === 0;
        if (! $isDenied && ($data['resolution_amount'] ?? null) === null) {
            return response()->json(['success' => false, 'message' => 'Enter the resolution amount.', 'errors' => ['resolution_amount' => ['Enter the resolution amount.']]], 422);
        }

        $user = $request->user();
        $notes = ConversationMessageContent::clean($data['resolution_notes'] ?? '');

        // Files already on the resolution stay unless the admin removed them.
        $kept = collect((array) ($dispute->resolution_files ?? []));
        if ($request->has('keep_files')) {
            $keep = (array) $request->input('keep_files', []);
            $kept = $kept->filter(fn ($f) => in_array($f['path'] ?? '', $keep, true));
        }
        $files = $kept->values()->all();
        $files = array_merge($files, $this->cases->storeFiles(array_values(array_filter((array) $request->file('files', []))), $dispute));

        $isNew = ! $dispute->resolution_type;
        $dispute->fill([
            'resolution_type' => trim($data['resolution_type']),
            'resolution_status' => trim($data['resolution_status']),
            'resolution_date' => $data['resolution_date'] ?? null,
            'resolution_amount' => $isDenied ? null : $data['resolution_amount'],
            'refund_method' => $isDenied ? null : ($data['refund_method'] ?? null),
            'resolution_message' => trim($data['resolution_message']),
            'resolution_notes' => ConversationMessageContent::isBlank($notes) ? null : $notes,
            'resolution_files' => $files ?: null,
            'resolved_by' => $user?->name,
            'resolution_updated_at' => now(),
        ])->save();

        $summary = $isDenied
            ? 'Dispute denied.'
            : sprintf('%s of $%s · %s.', $dispute->resolution_type, number_format((float) $dispute->resolution_amount, 2), $dispute->resolution_status);
        $this->cases->log($dispute, 'resolution', $isNew ? 'Resolution Added' : 'Resolution Updated', $summary, 'admin', $user?->name, $this->cases->department($user));

        // The case follows its resolution.
        $target = $isDenied
            ? 'Denied'
            : (strcasecmp($dispute->resolution_status, 'Completed') === 0 ? 'Resolved' : 'Resolution In Progress');
        if (! in_array($dispute->status, ['Completed', 'Cancelled'], true)) {
            $this->cases->changeStatus($dispute, $target, $user, $dispute->resolution_message);
        }

        return response()->json([
            'success' => true,
            'message' => 'Resolution saved.',
            'data' => $this->cases->detail($dispute->fresh()),
        ]);
    }

    public function destroy($id)
    {
        $dispute = $this->find($id);
        if (! $dispute) {
            return $this->notFound();
        }
        $number = $dispute->dispute_number;
        $dispute->delete();

        return response()->json(['success' => true, 'message' => "Dispute {$number} deleted."]);
    }

    private function find($id): ?EcommerceDispute
    {
        return EcommerceDispute::query()
            ->where('dispute_number', (string) $id)
            ->when(is_numeric($id), fn ($q) => $q->orWhere('id', (int) $id))
            ->first();
    }

    private function notFound()
    {
        return response()->json(['success' => false, 'message' => 'Dispute not found.'], 404);
    }
}
