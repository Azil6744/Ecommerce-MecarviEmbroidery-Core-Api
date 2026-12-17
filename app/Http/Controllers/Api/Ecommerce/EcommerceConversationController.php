<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Ecommerce\Concerns\FormatsConversationPayloads;
use App\Models\EcommerceConversation;
use App\Models\EcommerceConversationMessage;
use App\Services\AdminFormOptions;
use App\Support\ConversationMessageContent;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Messages page of the user and business panels. */
class EcommerceConversationController extends Controller
{
    use FormatsConversationPayloads;

    public function index(Request $request)
    {
        $user = $request->user();
        $query = EcommerceConversation::query()
            ->where('user_id', $user->id)
            ->with($this->listRelations())
            ->withCount([
                'messages',
                'messages as unread_admin_messages_count' => fn ($m) => $m->where('sender_type', 'admin')->whereNull('read_at'),
            ]);

        if ($request->filled('linked_type')) {
            $query->where('linked_type', $request->string('linked_type'));
        }

        if ($request->filled('linked_id')) {
            $query->where('linked_id', $request->integer('linked_id'));
        }

        $filter = strtolower((string) $request->query('status', ''));
        if ($filter === 'unread') {
            $query->whereHas('messages', fn ($m) => $m->where('sender_type', 'admin')->whereNull('read_at'));
        } elseif ($filter === 'open') {
            // "Open" on the customer side means not closed (open or pending with the team).
            $query->where('status', '!=', 'closed');
        } elseif ($filter !== '' && $filter !== 'all') {
            $query->where('status', $filter);
        }

        if ($request->filled('search')) {
            $search = '%' . trim((string) $request->query('search')) . '%';
            $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($nested) use ($search, $like) {
                $nested->where('subject', $like, $search)
                    ->orWhere('category', $like, $search)
                    ->orWhere('linked_label', $like, $search)
                    ->orWhereHas('messages', fn ($messages) => $messages->where('message', $like, $search));
            });
        }

        $conversations = $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('created_at')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 50))));

        return response()->json([
            'data' => $conversations->getCollection()->map(fn ($conversation) => $this->conversationPayload($conversation, false))->values(),
            'meta' => [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
                'counts' => $this->customerCounts($user->id),
            ],
        ]);
    }

    /** Category / priority dropdowns of the Create Message popup (Settings > Variables > Messages). */
    public function options()
    {
        return response()->json(['data' => [
            'categories' => AdminFormOptions::names('message_categories'),
            'priorities' => AdminFormOptions::names('message_priorities'),
            'file_types' => ConversationMessageContent::FILE_MIMES,
            'max_file_mb' => (int) (ConversationMessageContent::FILE_MAX_KB / 1024),
        ]]);
    }

    /**
     * Cheap change check the page polls every few seconds: the stamp changes whenever any of the
     * customer's conversations or messages is created, updated (status, priority, read) or deleted.
     */
    public function sync(Request $request)
    {
        $userId = $request->user()->id;
        $conv = EcommerceConversation::query()->where('user_id', $userId)
            ->selectRaw('count(*) as c, max(updated_at) as u')->first();
        $msg = EcommerceConversationMessage::query()
            ->whereIn('conversation_id', EcommerceConversation::query()->select('id')->where('user_id', $userId))
            ->selectRaw('count(*) as c, max(updated_at) as u, max(id) as m')->first();

        return response()->json(['data' => [
            'stamp' => md5(implode('|', [$conv->c ?? 0, $conv->u ?? '', $msg->c ?? 0, $msg->u ?? '', $msg->m ?? 0])),
            'counts' => $this->customerCounts($userId),
        ]]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate(array_merge([
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:20000'],
            'category' => ['nullable', 'string', 'max:120'],
            'priority' => ['nullable', 'string', 'max:40'],
            'linked_type' => ['nullable', 'string', 'max:80'],
            'linked_id' => ['nullable', 'integer'],
            'linked_label' => ['nullable', 'string', 'max:255'],
        ], ConversationMessageContent::fileRules()));

        $message = ConversationMessageContent::clean($validated['message']);
        if (ConversationMessageContent::isBlank($message)) {
            return response()->json(['message' => 'Please type your message.', 'errors' => ['message' => ['Please type your message.']]], 422);
        }

        $now = Carbon::now();
        $user = $request->user();
        $userId = $user->id;

        // A conversation started from an order/product page reuses the existing thread for that item.
        $conversation = null;
        if (isset($validated['linked_type']) && isset($validated['linked_id'])) {
            $conversation = EcommerceConversation::where('user_id', $userId)
                ->where('linked_type', $validated['linked_type'])
                ->where('linked_id', $validated['linked_id'])
                ->first();
        }

        if ($conversation) {
            $conversation->update([
                'status' => 'open',
                'subject' => $validated['subject'] ?? $conversation->subject ?? 'General Support',
                'category' => $validated['category'] ?? $conversation->category,
                'priority' => $validated['priority'] ?? $conversation->priority,
                'linked_label' => $validated['linked_label'] ?? $conversation->linked_label,
                'last_customer_message_at' => $now,
                'last_message_at' => $now,
                'closed_at' => null,
            ]);
        } else {
            $conversation = EcommerceConversation::create([
                'user_id' => $userId,
                'subject' => $validated['subject'] ?? 'General Support',
                'status' => 'open',
                'category' => $validated['category'] ?? null,
                'priority' => $validated['priority'] ?? 'Medium',
                'account_type' => ! empty($user->business_name) ? 'business' : 'customer',
                'created_by_type' => 'customer',
                'created_by_id' => $userId,
                'linked_type' => $validated['linked_type'] ?? null,
                'linked_id' => $validated['linked_id'] ?? null,
                'linked_label' => $validated['linked_label'] ?? null,
                'last_customer_message_at' => $now,
                'last_message_at' => $now,
            ]);
        }

        $conversation->messages()->create([
            'sender_id' => $userId,
            'sender_type' => 'customer',
            'message' => $message,
            'attachments' => ConversationMessageContent::storeFiles(ConversationMessageContent::uploadedFiles($request), $conversation->id) ?: null,
        ]);

        $this->notifyTeam($user, $message);

        return response()->json(['data' => $this->freshPayload($conversation)], 201);
    }

    public function show(Request $request, EcommerceConversation $conversation)
    {
        $this->authorizeCustomer($request, $conversation);

        // Opening the conversation marks the team's replies as read (shows the double tick to the admin).
        $conversation->messages()
            ->where('sender_type', 'admin')
            ->whereNull('read_at')
            ->update(['read_at' => Carbon::now()]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function addMessage(Request $request, EcommerceConversation $conversation)
    {
        $this->authorizeCustomer($request, $conversation);
        $hasFile = ConversationMessageContent::hasFiles($request);

        $validated = $request->validate(array_merge([
            'message' => [$hasFile ? 'nullable' : 'required', 'string', 'max:20000'],
        ], ConversationMessageContent::fileRules()));

        $message = ConversationMessageContent::clean($validated['message'] ?? '');
        if (! $hasFile && ConversationMessageContent::isBlank($message)) {
            return response()->json(['message' => 'Please type your message.', 'errors' => ['message' => ['Please type your message.']]], 422);
        }

        $now = Carbon::now();
        $conversation->messages()->create([
            'sender_id' => $request->user()->id,
            'sender_type' => 'customer',
            'message' => $message,
            'attachments' => ConversationMessageContent::storeFiles(ConversationMessageContent::uploadedFiles($request), $conversation->id) ?: null,
        ]);

        $conversation->update([
            'status' => $conversation->status === 'closed' ? 'open' : $conversation->status,
            'last_customer_message_at' => $now,
            'last_message_at' => $now,
            'closed_at' => null,
        ]);

        $this->notifyTeam($request->user(), $message);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    /** "Change Priority" in the Message Details panel. */
    public function updatePriority(Request $request, EcommerceConversation $conversation)
    {
        $this->authorizeCustomer($request, $conversation);
        $validated = $request->validate([
            'priority' => ['required', 'string', 'max:40'],
        ]);

        abort_unless(in_array($validated['priority'], AdminFormOptions::names('message_priorities', $conversation->priority), true), 422, 'Unknown priority.');

        $conversation->update(['priority' => $validated['priority']]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    public function close(Request $request, EcommerceConversation $conversation)
    {
        $this->authorizeCustomer($request, $conversation);
        $conversation->update([
            'status' => 'closed',
            'closed_at' => Carbon::now(),
        ]);

        return response()->json(['data' => $this->freshPayload($conversation)]);
    }

    private function freshPayload(EcommerceConversation $conversation): array
    {
        $conversation->load($this->conversationRelations());
        $conversation->loadCount([
            'messages',
            'messages as unread_admin_messages_count' => fn ($m) => $m->where('sender_type', 'admin')->whereNull('read_at'),
        ]);

        return $this->conversationPayload($conversation);
    }

    /** Numbers for the All / Unread / Open / Closed tabs. */
    private function customerCounts(int $userId): array
    {
        $base = EcommerceConversation::query()->where('user_id', $userId);

        return [
            'all' => (clone $base)->count(),
            'unread' => (clone $base)->whereHas('messages', fn ($m) => $m->where('sender_type', 'admin')->whereNull('read_at'))->count(),
            'unread_messages' => EcommerceConversationMessage::query()
                ->whereIn('conversation_id', (clone $base)->select('id'))
                ->where('sender_type', 'admin')->whereNull('read_at')->count(),
            'open' => (clone $base)->where('status', '!=', 'closed')->count(),
            'closed' => (clone $base)->where('status', 'closed')->count(),
        ];
    }

    private function notifyTeam($user, string $message): void
    {
        try {
            app(\App\Services\EmailNotificationService::class)->sendEvent('message_from_customer', [
                'customer_name' => $user->name,
                'customer_email' => $user->email,
                'message_preview' => Str::limit(ConversationMessageContent::plain($message), 150),
                'site_name' => config('app.name', 'Mecarvi Embroidery'),
            ], $user->email);
        } catch (\Throwable $e) {
            Log::warning('Failed sending message_from_customer email: ' . $e->getMessage());
        }
    }

    private function authorizeCustomer(Request $request, EcommerceConversation $conversation): void
    {
        abort_unless((int) $conversation->user_id === (int) $request->user()->id, 403, 'You cannot access this conversation.');
    }
}
