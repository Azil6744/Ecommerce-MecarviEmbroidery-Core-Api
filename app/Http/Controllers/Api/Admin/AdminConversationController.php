<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Ecommerce\Concerns\FormatsConversationPayloads;
use App\Models\EcommerceConversation;
use App\Models\EcommerceConversationMessage;
use App\Models\EcommerceConversationNote;
use App\Models\User;
use App\Models\VariableSetting;
use App\Services\AdminFormOptions;
use App\Support\ConversationMessageContent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Admin Messages page: every customer / business conversation. */
class AdminConversationController extends Controller
{
    use FormatsConversationPayloads;

    /** Roles that count as staff for "Assigned To" / transfers (same list as the To-Do staff picker). */
    private const STAFF_ROLES = ['super_admin', 'admin', 'manager', 'staff', 'editor'];

    public function index(Request $request)
    {
        $query = EcommerceConversation::query()
            ->with($this->listRelations())
            ->withCount($this->adminCounts());

        if ($request->filled('status') && strtolower((string) $request->query('status')) !== 'all') {
            $status = (string) $request->string('status')->lower();
            // Legacy statuses (e.g. in_progress) count as pending.
            $status === 'pending'
                ? $query->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['open', 'closed']))
                : $query->where('status', $status);
        }
        if ($request->filled('priority')) {
            $query->where('priority', (string) $request->query('priority'));
        }
        if ($request->filled('category')) {
            $query->where('category', (string) $request->query('category'));
        }
        if ($request->filled('account_type')) {
            $query->where('account_type', (string) $request->query('account_type'));
        }
        if ($request->boolean('unread')) {
            $query->whereHas('messages', fn ($m) => $m->where('sender_type', 'customer')->whereNull('read_at'));
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->query('search'));
            $search = '%' . $term . '%';
            $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($nested) use ($search, $like, $term) {
                $nested->where('subject', $like, $search)
                    ->orWhere('category', $like, $search)
                    ->orWhere('linked_label', $like, $search)
                    ->orWhereHas('user', fn ($user) => $user->where('name', $like, $search)->orWhere('email', $like, $search)->orWhere('customer_account_number', $like, $search))
                    ->orWhereHas('messages', fn ($messages) => $messages->where('message', $like, $search));
                if (preg_match('/^(?:msg-)?(\d{6,})$/i', $term, $m)) {
                    $nested->orWhere('id', (int) $m[1] - 100000);
                }
            });
        }

        $conversations = $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('created_at')
            ->paginate(min(200, max(1, (int) $request->query('per_page', 100))));

        return response()->json([
            'data' => $conversations->getCollection()->map(fn ($conversation) => $this->conversationPayload($conversation, false, true))->values(),
            'meta' => [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
                'stats' => $this->stats(),
            ],
        ]);
    }

    /** Change check polled by the admin page every few seconds (any conversation, message or note). */
    public function sync()
    {
        $conv = EcommerceConversation::query()->selectRaw('count(*) as c, max(updated_at) as u')->first();
        $msg = EcommerceConversationMessage::query()->selectRaw('count(*) as c, max(updated_at) as u, max(id) as m')->first();
        $notes = EcommerceConversationNote::query()->selectRaw('count(*) as c, max(updated_at) as u')->first();

        return response()->json(['data' => [
            'stamp' => md5(implode('|', [$conv->c ?? 0, $conv->u ?? '', $msg->c ?? 0, $msg->u ?? '', $msg->m ?? 0, $notes->c ?? 0, $notes->u ?? ''])),
            'stats' => $this->stats(),
        ]]);
    }

    /** Dropdowns: categories + priorities (Settings > Variables > Messages), departments (Variables) and staff. */
    public function options()
    {
        $staff = User::query()->whereIn('role', self::STAFF_ROLES)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'department', 'job_title', 'avatar']);

        $departments = VariableSetting::query()->where('type', 'departments')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->pluck('name')
            ->merge($staff->pluck('department'))
            ->map(fn ($d) => trim((string) $d))->filter()->unique()->values();

        return response()->json(['data' => [
            'categories' => AdminFormOptions::names('message_categories'),
            'priorities' => AdminFormOptions::names('message_priorities'),
            'statuses' => ['open', 'pending', 'closed'],
            'departments' => $departments,
            'staff' => $staff->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'department' => $u->department,
                'job_title' => $u->job_title,
                'avatar' => $u->avatar,
            ])->values(),
            'file_types' => ConversationMessageContent::FILE_MIMES,
            'max_file_mb' => (int) (ConversationMessageContent::FILE_MAX_KB / 1024),
        ]]);
    }

    /** "Select Customer" search of the Create New Message popup. type=customer|business. */
    public function recipients(Request $request)
    {
        $type = $request->query('type') === 'business' ? 'business' : 'customer';
        $query = User::query()
            ->where(fn ($q) => $q->whereNull('role')->orWhereNotIn('role', array_merge(self::STAFF_ROLES, ['viewer'])));

        if ($type === 'business') {
            $query->whereNotNull('business_name')->where('business_name', '!=', '');
        } else {
            $query->where(fn ($q) => $q->whereNull('business_name')->orWhere('business_name', ''));
        }

        if ($request->filled('search')) {
            $search = '%' . trim((string) $request->query('search')) . '%';
            $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(fn ($q) => $q->where('name', $like, $search)
                ->orWhere('email', $like, $search)
                ->orWhere('customer_account_number', $like, $search)
                ->orWhere('business_name', $like, $search));
        }

        $users = $query->orderBy('name')->limit(25)->get(['id', 'name', 'email', 'business_name', 'customer_account_number']);

        return response()->json(['data' => $users->map(fn ($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'business_name' => $u->business_name ?: null,
            'account_number' => $u->customer_account_number ?: null,
        ])->values()]);
    }

    public function show(EcommerceConversation $conversation)
    {
        $conversation->messages()
            ->where('sender_type', 'customer')
            ->whereNull('read_at')
            ->update(['read_at' => Carbon::now()]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function addMessage(Request $request, EcommerceConversation $conversation)
    {
        $hasFile = ConversationMessageContent::hasFiles($request);

        $validated = $request->validate(array_merge([
            'message' => [$hasFile ? 'nullable' : 'required', 'string', 'max:20000'],
        ], ConversationMessageContent::fileRules()));

        $message = ConversationMessageContent::clean($validated['message'] ?? '');
        if (! $hasFile && ConversationMessageContent::isBlank($message)) {
            return response()->json(['message' => 'Please type your reply.', 'errors' => ['message' => ['Please type your reply.']]], 422);
        }

        $now = Carbon::now();
        $conversation->messages()->create([
            'sender_id' => $request->user()?->id,
            'sender_type' => 'admin',
            'message' => $message,
            'attachments' => ConversationMessageContent::storeFiles(ConversationMessageContent::uploadedFiles($request), $conversation->id) ?: null,
        ]);

        $conversation->update([
            'status' => $conversation->status === 'closed' ? 'open' : $conversation->status,
            'last_admin_message_at' => $now,
            'last_message_at' => $now,
            'closed_at' => null,
        ]);

        $this->notifyCustomer($request, $conversation, $message);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function updateStatus(Request $request, EcommerceConversation $conversation)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:open,pending,closed'],
        ]);

        $conversation->update([
            'status' => $validated['status'],
            'closed_at' => $validated['status'] === 'closed' ? Carbon::now() : null,
        ]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function updatePriority(Request $request, EcommerceConversation $conversation)
    {
        $validated = $request->validate(['priority' => ['required', 'string', 'max:40']]);
        abort_unless(in_array($validated['priority'], AdminFormOptions::names('message_priorities', $conversation->priority), true), 422, 'Unknown priority.');

        $conversation->update(['priority' => $validated['priority']]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function updateCategory(Request $request, EcommerceConversation $conversation)
    {
        $validated = $request->validate([
            'category' => ['required', 'string', 'max:255'],
        ]);

        $conversation->update([
            'category' => $validated['category'],
            'linked_label' => $conversation->linked_type ? $conversation->linked_label : $validated['category'],
        ]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    /**
     * Assign to Department / Transfer to Staff Member / "Assigned To" dropdown.
     * mode=assign: note optional. mode=transfer: handover reason required. mode=quick: dropdown, no note.
     */
    public function assign(Request $request, EcommerceConversation $conversation)
    {
        $mode = (string) $request->input('mode', 'assign');
        $validated = $request->validate([
            'mode' => ['nullable', 'in:assign,transfer,quick'],
            'department' => ['nullable', 'string', 'max:120'],
            'assigned_to_id' => [$mode === 'quick' ? 'nullable' : 'required', 'nullable', 'integer'],
            'note' => [$mode === 'transfer' ? 'required' : 'nullable', 'nullable', 'string', 'max:5000'],
        ]);

        $staff = null;
        if (! empty($validated['assigned_to_id'])) {
            $staff = User::query()->whereIn('role', self::STAFF_ROLES)->find($validated['assigned_to_id']);
            abort_unless($staff, 422, 'Select a staff member.');
        }

        $previous = $conversation->assignee?->name;
        $department = $validated['department'] ?? $staff?->department ?? $conversation->department;

        $conversation->update([
            'assigned_to_id' => $staff?->id,
            'department' => $department,
        ]);

        if ($mode !== 'quick' || $staff) {
            $text = match ($mode) {
                'transfer' => 'Transferred' . ($previous ? " from {$previous}" : '') . ' to ' . ($staff?->name ?? 'Unassigned') . ($department ? " ({$department})" : '') . '.',
                default => 'Assigned to ' . ($staff?->name ?? 'Unassigned') . ($department ? " ({$department})" : '') . '.',
            };
            $note = trim((string) ($validated['note'] ?? ''));
            $conversation->notes()->create([
                'author_id' => $request->user()?->id,
                'author_name' => $request->user()?->name ?: 'Admin',
                'type' => $mode === 'transfer' ? 'transfer' : 'assignment',
                'note' => $note !== '' ? "{$text} {$note}" : $text,
            ]);
        }

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function addNote(Request $request, EcommerceConversation $conversation)
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:5000']]);

        $conversation->notes()->create([
            'author_id' => $request->user()?->id,
            'author_name' => $request->user()?->name ?: 'Admin',
            'type' => 'note',
            'note' => trim($validated['note']),
        ]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'user_id' => ['nullable', 'integer'],
            'email' => ['nullable', 'email'],
            'account_type' => ['nullable', 'in:customer,business'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:20000'],
            'category' => ['nullable', 'string', 'max:120'],
            'priority' => ['nullable', 'string', 'max:40'],
            'linked_type' => ['nullable', 'string', 'max:80'],
            'linked_id' => ['nullable', 'integer'],
            'linked_label' => ['nullable', 'string', 'max:255'],
        ], ConversationMessageContent::fileRules()));

        $recipient = null;
        if (! empty($validated['user_id'])) {
            $recipient = User::find($validated['user_id']);
        } elseif (! empty($validated['email'])) {
            $recipient = User::where('email', $validated['email'])->first();
        }
        if (! $recipient) {
            return response()->json(['message' => 'Select the customer to send this message to.', 'errors' => ['user_id' => ['Select a customer.']]], 422);
        }

        $message = ConversationMessageContent::clean($validated['message']);
        if (ConversationMessageContent::isBlank($message)) {
            return response()->json(['message' => 'Please type your message.', 'errors' => ['message' => ['Please type your message.']]], 422);
        }

        $now = Carbon::now();
        $conversation = EcommerceConversation::create([
            'user_id' => $recipient->id,
            'subject' => $validated['subject'],
            'status' => 'open',
            'category' => $validated['category'] ?? null,
            'priority' => $validated['priority'] ?? 'Medium',
            'account_type' => $validated['account_type'] ?? (! empty($recipient->business_name) ? 'business' : 'customer'),
            'created_by_type' => 'admin',
            'created_by_id' => $request->user()?->id,
            'linked_type' => $validated['linked_type'] ?? null,
            'linked_id' => $validated['linked_id'] ?? null,
            'linked_label' => $validated['linked_label'] ?? null,
            'last_admin_message_at' => $now,
            'last_message_at' => $now,
        ]);

        $conversation->messages()->create([
            'sender_id' => $request->user()?->id,
            'sender_type' => 'admin',
            'message' => $message,
            'attachments' => ConversationMessageContent::storeFiles(ConversationMessageContent::uploadedFiles($request), $conversation->id) ?: null,
        ]);

        $this->notifyCustomer($request, $conversation, $message);

        return response()->json(['data' => $this->freshPayload($conversation)], 201);
    }

    public function destroy(EcommerceConversation $conversation)
    {
        $conversation->notes()->delete();
        $conversation->messages()->delete();
        $conversation->delete();

        return response()->json([
            'message' => 'Conversation deleted successfully.',
            'id' => $conversation->id,
        ]);
    }

    private function adminCounts(): array
    {
        return [
            'messages',
            'messages as unread_customer_messages_count' => fn ($messages) => $messages
                ->where('sender_type', 'customer')
                ->whereNull('read_at'),
        ];
    }

    private function freshPayload(EcommerceConversation $conversation): array
    {
        $conversation->load($this->conversationRelations(true));
        $conversation->loadCount($this->adminCounts());

        return $this->conversationPayload($conversation, true, true);
    }

    /** Total / Open / Pending / Closed boxes in the page header. */
    private function stats(): array
    {
        $rows = EcommerceConversation::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            'total' => (int) $rows->sum(),
            'open' => (int) ($rows['open'] ?? 0),
            'pending' => (int) $rows->sum() - (int) ($rows['open'] ?? 0) - (int) ($rows['closed'] ?? 0),
            'closed' => (int) ($rows['closed'] ?? 0),
            'unread' => EcommerceConversation::query()
                ->whereHas('messages', fn ($m) => $m->where('sender_type', 'customer')->whereNull('read_at'))->count(),
        ];
    }

    private function notifyCustomer(Request $request, EcommerceConversation $conversation, string $message): void
    {
        try {
            $customer = $conversation->user()->first();
            if ($customer && $customer->email) {
                app(\App\Services\EmailNotificationService::class)->sendEvent('message_sent', [
                    'recipient_name' => $customer->name,
                    'sender_name' => optional($request->user())->name ?: 'Mecarvi Support',
                    'message_preview' => Str::limit(ConversationMessageContent::plain($message), 150),
                    'site_name' => config('app.name', 'Mecarvi Embroidery'),
                ], $customer->email);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed sending message_sent email: ' . $e->getMessage());
        }
    }
}
