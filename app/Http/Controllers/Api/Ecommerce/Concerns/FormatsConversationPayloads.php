<?php

namespace App\Http\Controllers\Api\Ecommerce\Concerns;

use App\Models\EcommerceConversation;
use App\Models\EcommerceConversationMessage;
use App\Models\EcommerceConversationNote;
use App\Support\ConversationMessageContent;

trait FormatsConversationPayloads
{
    protected function conversationRelations(bool $forAdmin = false): array
    {
        $relations = [
            'user:id,name,email,phone,business_name,customer_account_number,created_at',
            'latestMessage.sender:id,name,email',
            'messages.sender:id,name,email',
            'assignee:id,name,email,department,job_title,avatar',
            'creator:id,name,email',
        ];
        if ($forAdmin) {
            $relations[] = 'notes';
        }

        return $relations;
    }

    /** Relations for list rows (no full message history). */
    protected function listRelations(): array
    {
        return array_values(array_filter($this->conversationRelations(), fn ($r) => ! str_starts_with($r, 'messages.') && $r !== 'notes'));
    }

    /**
     * @param bool $forAdmin admin payloads add internal notes and staff details; customer payloads never do.
     */
    protected function conversationPayload(EcommerceConversation $conversation, bool $includeMessages = true, bool $forAdmin = false): array
    {
        $latestMessage = $conversation->relationLoaded('latestMessage') ? $conversation->latestMessage : null;
        $user = $conversation->user;
        $creator = $conversation->relationLoaded('creator') ? $conversation->creator : null;
        $assignee = $conversation->relationLoaded('assignee') ? $conversation->assignee : null;
        $isBusiness = $conversation->account_type === 'business' || ($conversation->account_type === null && ! empty($user?->business_name));

        $createdByName = $creator?->name;
        if (! $createdByName) {
            $createdByName = ($conversation->created_by_type ?? 'customer') === 'admin' ? 'Mecarvi Support' : ($user?->name ?? null);
        }

        $payload = [
            'id' => $conversation->id,
            'reference' => $conversation->reference,
            'subject' => $conversation->subject,
            'status' => in_array($conversation->status, ['open', 'closed'], true) ? $conversation->status : 'pending',
            'category' => $conversation->category ?: $conversation->linked_label,
            'priority' => $conversation->priority ?: 'Medium',
            'department' => $conversation->department,
            'account_type' => $isBusiness ? 'business' : 'customer',
            'assigned_to' => $assignee ? [
                'id' => $assignee->id,
                'name' => $assignee->name,
                'department' => $assignee->department,
            ] : null,
            'created_by' => [
                'type' => $conversation->created_by_type ?? 'customer',
                'name' => $createdByName,
            ],
            'linked_type' => $conversation->linked_type,
            'linked_id' => $conversation->linked_id,
            'linked_label' => $conversation->linked_label,
            'last_customer_message_at' => optional($conversation->last_customer_message_at)->toISOString(),
            'last_admin_message_at' => optional($conversation->last_admin_message_at)->toISOString(),
            'last_message_at' => optional($conversation->last_message_at)->toISOString(),
            'closed_at' => optional($conversation->closed_at)->toISOString(),
            'created_at' => optional($conversation->created_at)->toISOString(),
            'updated_at' => optional($conversation->updated_at)->toISOString(),
            'customer' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone ?: null,
                'business_name' => $user->business_name ?: null,
                'account_number' => $user->customer_account_number ?: null,
            ] : null,
            'latest_message' => $latestMessage ? $this->messagePayload($latestMessage) : null,
            'messages_count' => $conversation->messages_count ?? ($conversation->relationLoaded('messages') ? $conversation->messages->count() : null),
            'unread_customer_messages_count' => (int) ($conversation->unread_customer_messages_count ?? 0),
            'unread_admin_messages_count' => (int) ($conversation->unread_admin_messages_count ?? 0),
        ];

        if ($includeMessages) {
            $messages = $conversation->relationLoaded('messages')
                ? $conversation->messages->sortBy([['created_at', 'asc'], ['id', 'asc']])->values()
                : collect();
            $payload['messages'] = $messages->map(fn ($message) => $this->messagePayload($message))->values();
            $payload['attachments'] = $messages->flatMap(fn ($message) => collect($this->messageAttachments($message))
                ->map(fn ($a) => $a + ['message_id' => $message->id, 'sender_type' => $message->sender_type]))->values();
        }

        if ($forAdmin) {
            $payload['notes'] = $conversation->relationLoaded('notes')
                ? $conversation->notes->map(fn ($note) => $this->notePayload($note))->values()
                : [];
            $payload['notes_count'] = $conversation->relationLoaded('notes') ? $conversation->notes->count() : 0;
        }

        return $payload;
    }

    protected function messagePayload(EcommerceConversationMessage $message): array
    {
        return [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender_id' => $message->sender_id,
            'sender_type' => $message->sender_type,
            'message' => $message->message,
            'body' => ConversationMessageContent::body($message->message),
            'preview' => $this->messagePreview($message),
            'attachments' => $this->messageAttachments($message),
            'read_at' => optional($message->read_at)->toISOString(),
            'created_at' => optional($message->created_at)->toISOString(),
            'updated_at' => optional($message->updated_at)->toISOString(),
            'sender' => $message->sender ? [
                'id' => $message->sender->id,
                'name' => $message->sender->name,
                'email' => $message->sender->email,
            ] : null,
        ];
    }

    protected function messageAttachments(EcommerceConversationMessage $message): array
    {
        $stored = collect($message->attachments ?? [])->map(fn ($a) => [
            'name' => (string) ($a['name'] ?? 'Attachment'),
            'size' => (string) ($a['size'] ?? ''),
            'type' => (string) ($a['type'] ?? 'file'),
            'url' => $a['url'] ?? null,
        ])->all();

        return array_values(array_merge(ConversationMessageContent::legacyAttachments($message->message), $stored));
    }

    protected function messagePreview(EcommerceConversationMessage $message): string
    {
        $text = ConversationMessageContent::plain($message->message);
        if ($text !== '') {
            return \Illuminate\Support\Str::limit(preg_replace('/\s+/', ' ', $text), 140);
        }
        $files = $this->messageAttachments($message);

        return $files ? ('📎 ' . $files[0]['name']) : '';
    }

    protected function notePayload(EcommerceConversationNote $note): array
    {
        return [
            'id' => $note->id,
            'type' => $note->type,
            'note' => $note->note,
            'author_id' => $note->author_id,
            'author_name' => $note->author_name ?: 'Admin',
            'created_at' => optional($note->created_at)->toISOString(),
        ];
    }
}
