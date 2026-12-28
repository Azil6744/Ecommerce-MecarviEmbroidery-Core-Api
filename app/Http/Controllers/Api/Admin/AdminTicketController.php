<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Ecommerce\Concerns\FormatsTicketPayloads;
use App\Models\EcommerceTicket;
use App\Models\EcommerceTicketAttachment;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\SupportTicketService;
use App\Support\CustomerEmailTriggers;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AdminTicketController extends Controller
{
    use FormatsTicketPayloads;

    public function __construct(private SupportTicketService $tickets)
    {
    }

    public function index(Request $request)
    {
        $query = EcommerceTicket::with(['user:id,name,email', 'attachments.user:id,name'])
            ->withCount(['replies', 'attachments']);

        // "In Progress" is everything being handled, so tickets waiting for the customer belong to it.
        $status = SupportTicketService::status($request->query('status'));
        if ($status) {
            $query->whereIn('status', $status === 'in_progress' ? ['in_progress', 'waiting_customer'] : [$status]);
        }

        if ($priority = SupportTicketService::priority($request->query('priority'))) {
            $query->whereIn(\DB::raw('LOWER(priority)'), SupportTicketService::priorityValues($priority));
        }

        $like = fn (string $value) => '%' . addcslashes(mb_strtolower(trim($value)), '%_\\') . '%';

        if (trim((string) $request->query('search', '')) !== '') {
            $term = $like((string) $request->query('search'));
            $query->where(function ($q) use ($term) {
                foreach (['ticket_number', 'subject', 'customer_name', 'contact_email', 'message'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$term]);
                }
                $q->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ? OR LOWER(email) LIKE ?', [$term, $term]));
            });
        }

        if ($request->filled('category') && strtolower((string) $request->category) !== 'all') {
            $query->whereRaw('LOWER(category) LIKE ?', [$like((string) $request->category)]);
        }

        $request->validate(['date_from' => 'nullable|date', 'date_to' => 'nullable|date']);
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', Carbon::parse($request->query('date_from'))->setTimezone(config('app.timezone')));
        }
        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', Carbon::parse($request->query('date_to'))->setTimezone(config('app.timezone')));
        }

        match ((string) $request->query('sort', 'newest')) {
            'oldest' => $query->oldest('created_at'),
            'priority' => $query->orderByRaw("CASE LOWER(COALESCE(priority, 'normal')) WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 WHEN 'medium' THEN 2 ELSE 3 END")->latest('updated_at'),
            'updated' => $query->latest('updated_at'),
            default => $query->latest('created_at'),
        };

        $perPage = max(1, min(100, (int) $request->get('per_page', 15)));
        $tickets = $query->paginate($perPage);

        // Live totals across all tickets (not just this page / filter) for the stat cards.
        $counts = EcommerceTicket::query()
            ->selectRaw("LOWER(REPLACE(REPLACE(COALESCE(status, 'open'), ' ', '_'), '-', '_')) as s, COUNT(*) as c")
            ->groupBy('s')
            ->pluck('c', 's');
        $stats = [
            'total' => (int) $counts->sum(),
            'open' => (int) ($counts['open'] ?? 0),
            'in_progress' => (int) ($counts['in_progress'] ?? 0) + (int) ($counts['waiting_customer'] ?? 0),
            'pending' => (int) ($counts['waiting_customer'] ?? 0),
            'resolved' => (int) ($counts['resolved'] ?? 0),
            'closed' => (int) ($counts['closed'] ?? 0),
        ];

        // Real trend: tickets opened in the last 7 days vs the 7 days before.
        $current = EcommerceTicket::where('created_at', '>=', now()->subDays(7))->count();
        $previous = EcommerceTicket::whereBetween('created_at', [now()->subDays(14), now()->subDays(7)])->count();
        if ($current === $previous) {
            $stats['trend'] = ['label' => 'No change', 'direction' => 'flat', 'period' => 'vs previous 7 days'];
        } elseif ($previous === 0) {
            $stats['trend'] = ['label' => '+' . $current . ' new', 'direction' => 'up', 'period' => 'in the last 7 days'];
        } else {
            $pct = round((($current - $previous) / $previous) * 100, 1);
            $stats['trend'] = [
                'label' => ($pct > 0 ? '↑ ' : '↓ ') . abs($pct) . '%',
                'direction' => $pct > 0 ? 'up' : 'down',
                'period' => 'vs previous 7 days',
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $tickets->through(fn (EcommerceTicket $ticket) => $this->ticketPayload($ticket) + [
                'attachments' => $ticket->attachments->map(fn ($attachment) => $this->attachmentPayload($attachment))->values(),
            ]),
            'stats' => $stats,
        ]);
    }

    public function show(EcommerceTicket $ticket)
    {
        return response()->json([
            'success' => true,
            'data' => $this->ticketPayload($ticket->load($this->detailRelations()), true),
        ]);
    }

    public function updateStatus(Request $request, EcommerceTicket $ticket)
    {
        $this->normalizeInput($request);
        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', SupportTicketService::STATUSES),
            'priority' => 'nullable|in:' . implode(',', SupportTicketService::PRIORITIES),
            'escalate' => 'sometimes|boolean',
        ]);

        $this->changePriority($ticket, $validated['priority'] ?? null, $request->user());
        $this->tickets->changeStatus($ticket, $validated['status'], $request->user());
        if ($request->boolean('escalate')) {
            $this->escalate($ticket, $request->user());
        }

        return $this->detail($ticket);
    }

    public function addReply(Request $request, EcommerceTicket $ticket)
    {
        $validated = $request->validate([
            'message' => 'required|string|max:10000',
            'attachments' => ['sometimes', 'array', 'max:10'],
            'attachments.*' => SupportTicketService::FILE_RULES,
        ], SupportTicketService::FILE_MESSAGES);

        $this->tickets->staffReply($ticket, $request->user(), $validated['message'], $this->files($request));

        return $this->detail($ticket);
    }

    /** Files our team adds to the ticket: the customer finds them under Attachments. */
    public function uploadAttachment(Request $request, EcommerceTicket $ticket)
    {
        $request->validate([
            'attachments' => ['required', 'array', 'min:1', 'max:10'],
            'attachments.*' => SupportTicketService::FILE_RULES,
        ], SupportTicketService::FILE_MESSAGES);

        $files = $this->tickets->storeFiles($ticket, $this->files($request), $request->user()->id);
        $this->tickets->log($ticket, $request->user()->id, 'attachment_added', 'Attachment uploaded', $files->count() . ' file(s) uploaded by support.');
        $this->tickets->notifyPanel($ticket, 'ticket_file');
        $ticket->touch();

        return $this->detail($ticket, 201);
    }

    /** The staff members a ticket can be assigned to. */
    public function agents()
    {
        $staff = ['super_admin', 'admin', 'editor'];

        return response()->json([
            'success' => true,
            'data' => User::query()
                ->where(fn ($q) => $q->whereIn('role', $staff)->orWhereHas('roles', fn ($r) => $r->whereIn('name', $staff)))
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function addNote(Request $request, EcommerceTicket $ticket)
    {
        $validated = $request->validate([
            'note' => 'required|string|max:10000',
            'visibility' => 'nullable|in:public,internal',
        ]);

        $note = $ticket->notes()->create([
            'user_id' => $request->user()->id,
            'note' => $validated['note'],
            'visibility' => $validated['visibility'] ?? 'internal',
        ]);

        $this->tickets->log($ticket, $request->user()->id, 'note_added', 'Note added', Str::limit($validated['note'], 140));

        return response()->json([
            'success' => true,
            'data' => $this->notePayload($note->load('user:id,name,email')),
        ], 201);
    }

    public function store(Request $request)
    {
        $this->normalizeInput($request);
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'message' => 'nullable|string|max:10000',
            'description' => 'nullable|string|max:10000',
            'customer_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:50',
            'department' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
            'priority' => 'nullable|in:' . implode(',', SupportTicketService::PRIORITIES),
            'status' => 'nullable|in:' . implode(',', SupportTicketService::STATUSES),
        ]);

        // The ticket belongs to the account with this email. Without one it has no owner until that person signs up.
        $email = $validated['contact_email'] ?? null;
        $owner = $email ? User::whereRaw('LOWER(email) = ?', [strtolower($email)])->first() : null;
        $status = $validated['status'] ?? 'open';

        $ticket = EcommerceTicket::create([
            'ticket_number' => SupportTicketService::nextNumber(),
            'user_id' => $owner?->id,
            'customer_name' => $validated['customer_name'] ?? $owner?->name ?? 'Customer',
            'contact_email' => $email,
            'contact_phone' => $validated['contact_phone'] ?? null,
            'subject' => $validated['subject'],
            'category' => $validated['department'] ?? $validated['category'] ?? 'General Inquiry',
            'priority' => $validated['priority'] ?? 'normal',
            'status' => $status,
            'message' => $validated['message'] ?? $validated['description'] ?? $validated['subject'],
            'source_page' => 'admin_panel',
            'last_customer_reply_at' => now(),
            'closed_at' => in_array($status, SupportTicketService::DONE, true) ? now() : null,
        ]);

        $this->tickets->log($ticket, $request->user()->id, 'created', 'Ticket created', "Ticket logged by {$request->user()->name}.");

        return $this->detail($ticket, 201);
    }

    public function update(Request $request, EcommerceTicket $ticket)
    {
        $this->normalizeInput($request);
        $validated = $request->validate([
            'subject' => 'sometimes|required|string|max:255',
            'message' => 'nullable|string|max:10000',
            'description' => 'nullable|string|max:10000',
            'department' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:255',
            'priority' => 'nullable|in:' . implode(',', SupportTicketService::PRIORITIES),
            'status' => 'nullable|in:' . implode(',', SupportTicketService::STATUSES),
            'assigned_to' => 'sometimes|nullable|string|max:255',
        ]);
        $staff = $request->user();

        $updates = array_filter([
            'subject' => $validated['subject'] ?? null,
            'category' => $validated['department'] ?? $validated['category'] ?? null,
            'message' => $validated['message'] ?? $validated['description'] ?? null,
        ], 'filled');
        // The page shows "technical" as "Technical": the same category is not a change.
        if (isset($updates['category']) && $updates['category'] === SupportTicketService::label($ticket->category)) {
            unset($updates['category']);
        }
        $ticket->fill($updates);
        if ($ticket->isDirty()) {
            $names = ['subject' => 'subject', 'category' => 'department', 'message' => 'description'];
            $changed = implode(', ', array_map(fn ($c) => $names[$c] ?? $c, array_keys($ticket->getDirty())));
            $ticket->save();
            $this->tickets->log($ticket, $staff->id, 'updated', 'Ticket updated', "{$staff->name} changed the {$changed}.");
        }

        if (array_key_exists('assigned_to', $validated)) {
            $metadata = $ticket->metadata ?: [];
            $to = $validated['assigned_to'] ?: null;
            if (($metadata['assigned_to'] ?? null) !== $to) {
                $ticket->update(['metadata' => array_merge($metadata, ['assigned_to' => $to])]);
                $this->tickets->log($ticket, $staff->id, 'assigned', $to ? 'Ticket assigned' : 'Ticket unassigned', $to ? "Assigned to {$to}." : 'No longer assigned to anyone.');
            }
        }

        $this->changePriority($ticket, $validated['priority'] ?? null, $staff);
        if (filled($validated['status'] ?? null)) {
            $this->tickets->changeStatus($ticket, $validated['status'], $staff);
        }

        return $this->detail($ticket);
    }

    public function close(Request $request, EcommerceTicket $ticket)
    {
        $this->tickets->changeStatus($ticket, 'closed', $request->user());

        return $this->detail($ticket);
    }

    private function changePriority(EcommerceTicket $ticket, ?string $priority, User $staff): void
    {
        if ($priority && $priority !== SupportTicketService::priority($ticket->priority)) {
            $ticket->update(['priority' => $priority]);
            $this->tickets->log($ticket, $staff->id, 'priority_changed', 'Priority changed', 'Priority changed to ' . SupportTicketService::label($priority) . '.');
        }
    }

    /** Escalated once: high priority, in the history, and the customer is told. */
    private function escalate(EcommerceTicket $ticket, User $staff): void
    {
        $metadata = $ticket->metadata ?: [];
        if (! empty($metadata['escalated_at'])) {
            return;
        }
        $this->changePriority($ticket, 'high', $staff);
        $ticket->update(['metadata' => array_merge($metadata, ['escalated_at' => now()->toISOString()])]);
        $this->tickets->log($ticket, $staff->id, 'escalated', 'Ticket escalated', 'The ticket was passed to a senior member of our team.');
        $this->tickets->notifyPanel($ticket, 'ticket_escalated');
        if (CustomerEmailTriggers::$enabled && ($email = CustomerEmailTriggers::ticketEmail($ticket))) {
            EmailNotificationService::queue('ticket_escalated', fn () => \App\Support\EmailModuleData::ticket('ticket_escalated', $ticket) + CustomerEmailTriggers::ticketData($ticket), $email, ['about' => $ticket, 'once' => "ticket-{$ticket->id}-escalated"]);
        }
    }

    private function detail(EcommerceTicket $ticket, int $code = 200)
    {
        return response()->json([
            'success' => true,
            'data' => $this->ticketPayload($ticket->fresh()->load($this->detailRelations()), true),
        ], $code);
    }

    /** "In Progress" and "in_progress" are the same status; "Urgent" is our high priority. */
    private function normalizeInput(Request $request): void
    {
        $request->merge(array_filter([
            'status' => SupportTicketService::status($request->input('status')),
            'priority' => SupportTicketService::priority($request->input('priority')),
        ]));
    }

    /** @return UploadedFile[] */
    private function files(Request $request): array
    {
        $files = $request->file('attachments', []);

        return $files instanceof UploadedFile ? [$files] : (array) $files;
    }

    protected function includeInternalTicketNotes(): bool
    {
        return true;
    }
}
