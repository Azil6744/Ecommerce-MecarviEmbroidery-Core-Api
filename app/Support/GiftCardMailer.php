<?php

namespace App\Support;

use App\Models\EcommerceGiftCard;
use App\Models\EcommerceGiftCardOrder;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\Log;

/** Gift card delivery emails, with the texts of the admin email templates. */
class GiftCardMailer
{
    /** The card itself, to the person receiving it. Sent right away: the caller marks the card as delivered or not. */
    public static function sendIssued(string $email, array $data): bool
    {
        $card = self::card($data);

        return self::send('gift_card_issued', $email, EmailModuleData::giftReceived(self::cardData($data) + [
            'customer_name' => $data['recipient_name'] ?? null,
        ] + EmailModuleData::giftCard($card)), $card, $card ? 'card-' . $card->id : null);
    }

    public static function sendPurchasedToBuyer(string $email, array $data): bool
    {
        $card = self::card($data);
        $order = $card?->order_id ? EcommerceGiftCardOrder::find($card->order_id) : null;

        // Same key as the email of the payment: the buyer gets one purchase email, whichever comes first.
        return self::send('gift_card_purchased', $email, array_filter([
            'customer_name' => $data['sender_name'] ?? null,
            'order_number' => $data['order_number'] ?? null,
            'recipient_name' => $data['recipient_name'] ?? null,
            'recipient_email' => $data['new_owner_email'] ?? null,
        ]) + EmailModuleData::giftPurchase($card, $order), $card, $order ? 'order-' . $order->id : ($card ? 'card-' . $card->id : null));
    }

    /** The buyer asked for the receipt again. $row is a GiftCardPanelService row. */
    public static function sendReceipt(string $email, array $row, ?string $name): bool
    {
        $card = $row['card_id'] ? EcommerceGiftCard::find($row['card_id']) : null;
        $order = EcommerceGiftCardOrder::where('order_number', (string) $row['order_number'])->first();
        // The person who received the card may ask for a receipt too, without the payment of the buyer.
        $buyer = ! empty($row['is_buyer']);

        return self::send('gift_card_purchased', $email, [
            'customer_name' => $row['buyer']['name'] ?: $name,
            'order_number' => $row['order_number'],
            'amount' => CustomerEmailTriggers::money($row['amount']),
            'recipient_name' => $row['recipient']['name'],
            'recipient_email' => $row['recipient']['email'],
            'delivery_date' => CustomerEmailTriggers::day($card?->scheduled_for ?: $row['purchased_at']),
        ] + array_diff_key(EmailModuleData::giftPurchase($card, $order), $buyer ? [] : ['payment_method' => 1, 'transaction_id' => 1]), $card);
    }

    public static function sendTransferredToOldOwner(string $email, array $data): bool
    {
        return self::send('gift_card_delivered', $email, [
            'recipient_name' => $data['new_owner_email'] ?? null,
            'recipient_email' => $data['new_owner_email'] ?? null,
            'amount' => self::money($data),
            'card_amount' => self::money($data),
            'delivery_method' => 'Email',
            'delivered_date' => CustomerEmailTriggers::day(now()),
        ] + EmailModuleData::giftCard(self::card($data)), self::card($data));
    }

    public static function sendTransferredToNewOwner(string $email, array $data): bool
    {
        $from = $data['old_owner_name'] ?? null;

        return self::send('gift_card_issued', $email, EmailModuleData::giftReceived(self::cardData($data) + [
            'sender_name' => $from ?: ($data['old_owner_email'] ?? null),
            'sender_first_name' => $from ? EmailDesignData::firstName($from) : ($data['old_owner_email'] ?? null),
            'recipient_name' => $data['recipient_name'] ?? $email,
            // The message of the first buyer was not meant for this person.
            'message' => null,
        ] + EmailModuleData::giftCard(self::card($data))), self::card($data));
    }

    private static function card(array $data): ?EcommerceGiftCard
    {
        return filled($data['code'] ?? null) ? EcommerceGiftCard::where('code', $data['code'])->first() : null;
    }

    private static function money(array $data): string
    {
        return CustomerEmailTriggers::money($data['balance'] ?? 0);
    }

    private static function cardData(array $data): array
    {
        return array_filter([
            'gift_card_code' => $data['code'] ?? null,
            'gift_card_balance' => self::money($data),
            'card_amount' => self::money($data),
            'sender_name' => $data['sender_name'] ?? null,
            'sender_first_name' => filled($data['sender_name'] ?? null) ? EmailDesignData::firstName($data['sender_name']) : null,
            'personal_message' => $data['message'] ?? null,
            'message' => $data['message'] ?? null,
            'expiry_date' => CustomerEmailTriggers::day($data['expires_at'] ?? null),
        ]);
    }

    private static function send(string $event, string $email, array $data, ?EcommerceGiftCard $card, ?string $once = null): bool
    {
        try {
            $logs = app(EmailNotificationService::class)->sendEvent($event, $data, $email, ['email'], true, array_filter(['about' => $card, 'once' => $once]));

            return collect($logs)->contains(fn ($log) => $log->recipient_type === 'customer' && $log->status === 'sent');
        } catch (\Throwable $e) {
            Log::error("Gift card email [{$event}] failed: " . $e->getMessage());

            return false;
        }
    }
}
