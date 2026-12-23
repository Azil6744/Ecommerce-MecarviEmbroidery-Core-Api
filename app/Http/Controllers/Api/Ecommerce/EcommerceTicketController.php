<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Ecommerce\Concerns\FormatsTicketPayloads;
use App\Models\EcommerceOrder;
use App\Models\EcommerceTicket;
use App\Models\EcommerceTicketAttachment;
use App\Services\SupportTicketService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class EcommerceTicketController extends Controller
{
    use FormatsTicketPayloads;

    public function __construct(private SupportTicketService $tickets)
    {
    }

    public function index(Request $request)
    {
        $query = EcommerceTicket::query()
            ->with(['user:id,name,email', 'replies' => fn ($q) => $q->select('id', 'ecommerce_ticket_id', 'message', 'admin_reply', 'created_at')->oldest('id')])
            ->withCount(['replies', 'attachments'])
            ->where('user_id', $request->user()->id);

        if ($status = SupportTicketService::status($request->query('status'))) {
            $query->where('status', $status);
        }

        if ($priority = SupportTicketService::priority($request->query('priority'))) {
            $query->whereIn(\DB::raw('LOWER(priority)'), SupportTicketService::priorityValues($priority));
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $term = '%' . addcslashes(mb_strtolower($search), '%_\\') . '%';
            $query->where(function ($q) use ($term) {
                foreach (['ticket_number', 'subject', 'message'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$term]);
                }
            });
        }

        $sort = (string) $request->query('sort', 'latest');
        match ($sort) {
            'oldest' => $query->oldest(),
            'updated' => $query->latest('updated_at'),
            default => $query->latest(),
        };

        $perPage = min(max((int) $request->query('per_page', 15), 1), 200);
        $tickets = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $tickets->through(fn (EcommerceTicket $ticket) => $this->ticketPayload($ticket) + [
                'replies' => $ticket->replies->map(fn ($reply) => [
                    'id' => $reply->id,
                    'message' => Str::limit((string) $reply->message, 200),
                    'admin_reply' => (bool) $reply->admin_reply,
                    'created_at' => optional($reply->created_at)->toISOString(),
                ])->values(),
            ]),
            'summary' => $this->summaryForUser($request),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:3000'],
            'category' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', 'string'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'preferred_contact_method' => ['nullable', 'in:email,phone'],
            'is_urgent' => ['sometimes', 'boolean'],
            'isUrgent' => ['sometimes', 'boolean'],
            'order_number' => ['nullable', 'string', 'max:100'],
            'attachments' => ['sometimes', 'array', 'max:10'],
            'attachments.*' => SupportTicketService::FILE_RULES,
        ], SupportTicketService::FILE_MESSAGES);

        $user = $request->user();
        $priority = SupportTicketService::priority($validated['priority'] ?? null) ?: 'normal';
        $isUrgent = (bool) ($validated['isUrgent'] ?? $validated['is_urgent'] ?? false);
        if ($isUrgent) {
            $priority = 'high';
        }
        // "Priority Support" in the customer's membership plan: their tickets start as high priority.
        if ($priority !== 'high'
            && \App\Services\MembershipBenefitService::perksFor($user)['priority_support']) {
            $priority = 'high';
        }

        $ticket = EcommerceTicket::create([
            'ticket_number' => SupportTicketService::nextNumber(),
            'user_id' => $user->id,
            // Only an order of the customer's own can be linked.
            'order_id' => filled($validated['order_number'] ?? null)
                ? EcommerceOrder::where('user_id', $user->id)->where('order_number', $validated['order_number'])->value('id')
                : null,
            'customer_name' => $validated['customer_name'] ?? $user->name,
            'contact_email' => $validated['contact_email'] ?? $user->email,
            'contact_phone' => $validated['contact_phone'] ?? $user->phone ?? null,
            'preferred_contact_method' => $validated['preferred_contact_method'] ?? 'email',
            'subject' => $validated['subject'],
            'category' => $validated['category'] ?? null,
            'priority' => $priority,
            'is_urgent' => $isUrgent,
            'status' => 'open',
            'message' => $validated['message'],
            'source_page' => 'user_panel',
            'last_customer_reply_at' => now(),
        ]);

        $this->tickets->log($ticket, $user->id, 'created', 'Ticket created', $ticket->subject);
        $this->tickets->storeFiles($ticket, $this->files($request), $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Ticket created successfully.',
            'data' => $this->ticketPayload($ticket->fresh()->load($this->detailRelations())),
        ], 201);
    }

    public function publicStore(Request $request)
    {
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
            'source_page' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'metadata' => ['nullable', 'array', 'max:30'],
        ]);

        $user = $request->user();
        $email = $validated['customer_email'] ?? $user?->email;

        $ticket = EcommerceTicket::create([
            'ticket_number' => SupportTicketService::nextNumber(),
            'user_id' => $user?->id,
            'product_id' => $validated['product_id'] ?? null,
            'customer_name' => $validated['customer_name'] ?? $user?->name ?? 'Product detail visitor',
            'contact_email' => $email,
            'subject' => $validated['subject'] ?? 'Product support request',
            'message' => $validated['message'] ?? 'Customer requested help from the product detail page.',
            'source_page' => $validated['source_page'] ?? 'product_detail',
            'category' => $validated['category'] ?? 'product_report',
            'status' => 'open',
            'priority' => 'normal',
            'metadata' => array_merge($validated['metadata'] ?? [], [
                'customer_email' => $email,
            ]),
            'last_customer_reply_at' => now(),
        ]);

        $this->tickets->log($ticket, $user?->id, 'created', 'Ticket created', $ticket->subject);

        return response()->json(['success' => true, 'data' => $this->ticketPayload($ticket)], 201);
    }

    public function show(Request $request, EcommerceTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        return response()->json([
            'success' => true,
            'data' => $this->ticketPayload($ticket->load($this->detailRelations()), true),
        ]);
    }

    public function update(Request $request, EcommerceTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $validated = $request->validate([
            'status' => ['sometimes', 'string'],
            'priority' => ['sometimes', 'string'],
        ]);

        $user = $request->user();
        $updates = [];
        $history = [];

        // Customers close their ticket or open it again; the other steps belong to our team.
        if (array_key_exists('status', $validated)) {
            $status = SupportTicketService::status($validated['status']);
            abort_if(! in_array($status, ['open', 'resolved', 'closed'], true), 422, 'You can close this ticket or open it again.');
            if ($status !== SupportTicketService::status($ticket->status)) {
                $updates += $this->tickets->statusFields($ticket, $status);
                $history[] = $status === 'open'
                    ? ['status_changed', 'Ticket reopened', 'Customer opened the ticket again.']
                    : [$status === 'closed' ? 'closed' : 'status_changed', 'Ticket ' . $status, "Customer marked the ticket as {$status}."];
                if ($status === 'open') {
                    $updates['last_customer_reply_at'] = now();
                }
            }
        }

        if (array_key_exists('priority', $validated)) {
            $priority = SupportTicketService::priority($validated['priority']);
            abort_if(! $priority, 422, 'Invalid priority.');
            if ($priority !== SupportTicketService::priority($ticket->priority)) {
                $updates['priority'] = $priority;
                $history[] = ['priority_changed', 'Priority changed', 'Customer changed the priority to ' . SupportTicketService::label($priority) . '.'];
            }
        }

        if ($updates) {
            $ticket->update($updates);
            foreach ($history as $line) {
                $this->tickets->log($ticket, $user->id, ...$line);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $this->ticketPayload($ticket->fresh()->load($this->detailRelations()), true),
        ]);
    }

    public function addReply(Request $request, EcommerceTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:10000'],
            'attachments' => ['sometimes', 'array', 'max:10'],
            'attachments.*' => SupportTicketService::FILE_RULES,
        ], SupportTicketService::FILE_MESSAGES);

        $this->tickets->customerReply($ticket, $request->user(), $validated['message'], $this->files($request));

        return response()->json([
            'success' => true,
            'message' => 'Reply added successfully.',
            'data' => $this->ticketPayload($ticket->fresh()->load($this->detailRelations()), true),
        ]);
    }

    public function uploadAttachment(Request $request, EcommerceTicket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $request->validate([
            'attachments' => ['required', 'array', 'min:1', 'max:10'],
            'attachments.*' => SupportTicketService::FILE_RULES,
        ], SupportTicketService::FILE_MESSAGES);

        $attachments = $this->tickets->storeFiles($ticket, $this->files($request), $request->user()->id);
        $this->tickets->log($ticket, $request->user()->id, 'attachment_added', 'Attachment uploaded', count($attachments) . ' file(s) uploaded.');
        $ticket->touch();

        return response()->json([
            'success' => true,
            'data' => $attachments->map(fn (EcommerceTicketAttachment $attachment) => $this->attachmentPayload($attachment)),
        ], 201);
    }

    /** @return UploadedFile[] */
    private function files(Request $request): array
    {
        $files = $request->file('attachments', []);

        return $files instanceof UploadedFile ? [$files] : (array) $files;
    }

    private function summaryForUser(Request $request): array
    {
        $counts = EcommerceTicket::where('user_id', $request->user()->id)
            ->selectRaw('LOWER(status) as status_key, COUNT(*) as total')
            ->groupBy('status_key')
            ->pluck('total', 'status_key');

        $open = (int) ($counts['open'] ?? 0);
        $inProgress = (int) ($counts['in_progress'] ?? 0);
        $waitingCustomer = (int) ($counts['waiting_customer'] ?? 0);
        $resolved = (int) ($counts['resolved'] ?? 0);
        $closed = (int) ($counts['closed'] ?? 0);

        return [
            'open' => $open,
            'in_progress' => $inProgress,
            'waiting_customer' => $waitingCustomer,
            'resolved' => $resolved,
            'closed' => $closed,
            'total' => $open + $inProgress + $waitingCustomer + $resolved + $closed,
        ];
    }

    private function authorizeTicket(Request $request, EcommerceTicket $ticket): void
    {
        $user = $request->user();
        abort_if((int) $ticket->user_id !== (int) $user->id && ! $user->isSuperAdmin(), 403, 'Unauthorized');
    }
}
