<?php

namespace App\Services;

use App\Exceptions\CheckoutPaymentException;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Card payments for storefront orders.
 *
 * authorize() only holds the money, capture() takes it and cancel() lets it go. The order is written
 * between the two, so a failed order never charges a card and an unpaid card never leaves a paid order.
 * Card numbers never reach this server: the browser sends a Stripe pm_ id.
 */
class CheckoutCardPaymentService
{
    public const METHODS = ['stripe', 'card', 'saved_card', 'credit_card', 'debit_card', 'apple_pay', 'google_pay'];

    private const TEST_CARDS = ['pm_card_visa', 'tok_visa', 'test_card_4242424242424242'];

    private const NOT_AVAILABLE = 'Card payments are not available right now. Please choose another payment method.';

    public function __construct(private MembershipCardService $cards)
    {
    }

    /** What the checkout page needs to show the card fields. */
    public function config(): array
    {
        $mode = $this->cards->mode();
        $key = $mode === MembershipCardService::MODE_STRIPE ? $this->cards->publishableKey() : '';
        if ($mode === MembershipCardService::MODE_STRIPE && $key === '') {
            $mode = MembershipCardService::MODE_UNAVAILABLE;
        }

        return ['mode' => $mode, 'publishable_key' => $key ?: null];
    }

    /**
     * Hold $amount on the card.
     *
     * @param array $input stripe_payment_method | saved_payment_method_id | payment_intent_id (after the bank's confirmation)
     * @param string $token this checkout's own token: a held payment can only be used by the checkout that made it
     * @return array{reference: string, test: bool}
     */
    public function authorize(?User $user, array $input, float $amount, string $orderNumber, string $token): array
    {
        $amount = round($amount, 2);
        $mode = $this->cards->mode();
        if ($mode === MembershipCardService::MODE_UNAVAILABLE) {
            throw new CheckoutPaymentException(self::NOT_AVAILABLE, 503);
        }
        if ($amount < 0.5) {
            throw new CheckoutPaymentException('A card payment must be at least $0.50.', 422);
        }

        if ($mode === MembershipCardService::MODE_TEST) {
            $card = (string) ($input['stripe_payment_method'] ?? '');
            $saved = $this->savedCard($user, $input);
            if (! $saved && ! in_array($card, self::TEST_CARDS, true)) {
                throw new CheckoutPaymentException('Your card was declined. Test mode only accepts the card 4242 4242 4242 4242.');
            }

            return ['reference' => 'test_stripe_' . substr(sha1($orderNumber), 0, 16), 'test' => true];
        }

        if (filled($input['payment_intent_id'] ?? null)) {
            return $this->confirmed((string) $input['payment_intent_id'], $amount, $token);
        }

        $saved = $this->savedCard($user, $input);
        $method = $saved['payment_method'] ?? trim((string) ($input['stripe_payment_method'] ?? ''));
        if (! str_starts_with($method, 'pm_')) {
            throw new CheckoutPaymentException('Please enter your card details.', 422);
        }

        $payload = [
            'amount' => (int) round($amount * 100),
            'currency' => strtolower((string) env('CASHIER_CURRENCY', 'USD')),
            'payment_method' => $method,
            'payment_method_types[0]' => 'card',
            'capture_method' => 'manual',
            'confirm' => 'true',
            'description' => "Order #{$orderNumber}",
            'metadata[purpose]' => 'store_order',
            'metadata[checkout_token]' => $token,
            'metadata[user_id]' => (string) ($user?->id ?? ''),
        ];
        if (! empty($saved['customer'])) {
            $payload['customer'] = $saved['customer'];
        }

        $response = $this->stripe('post', '/payment_intents', $payload);
        $intent = (array) $response->json();
        $status = $intent['status'] ?? null;

        if ($response->successful() && $status === 'requires_capture') {
            return ['reference' => (string) $intent['id'], 'test' => false];
        }
        if ($response->successful() && $status === 'requires_action') {
            throw new CheckoutPaymentException('Your bank asks you to confirm this payment.', 200, [
                'requires_action' => true,
                'payment_intent_id' => $intent['id'],
                'client_secret' => $intent['client_secret'] ?? null,
            ]);
        }

        throw new CheckoutPaymentException((string) ($response->json('error.message') ?: 'Your card was declined. Please use another card.'));
    }

    /** Take the held money. Throws when it was not taken. */
    public function capture(array $held): void
    {
        if ($held['test']) {
            return;
        }
        $path = '/payment_intents/' . rawurlencode($held['reference']);
        try {
            $response = $this->stripe('post', $path . '/capture', [], 'capture_' . $held['reference']);
            if ($response->successful() && $response->json('status') === 'succeeded') {
                return;
            }
        } catch (\Throwable $e) {
            Log::error("Capture of {$held['reference']} did not answer: " . $e->getMessage());
        }
        // No clear answer: ask Stripe what really happened before giving up.
        try {
            if ($this->stripe('get', $path)->json('status') === 'succeeded') {
                return;
            }
        } catch (\Throwable $e) {
            Log::critical("Payment {$held['reference']} has an unknown outcome and needs a manual check in Stripe: " . $e->getMessage());
        }

        throw new CheckoutPaymentException('The payment could not be completed. You were not charged. Please try again.');
    }

    /** Give the money back or release the hold, when the order could not be placed after all. */
    public function undo(array $held): void
    {
        if ($held['test']) {
            return;
        }
        $ref = $held['reference'];
        try {
            $status = $this->stripe('get', '/payment_intents/' . rawurlencode($ref))->json('status');
            $done = $status === 'succeeded'
                ? $this->stripe('post', '/refunds', ['payment_intent' => $ref], 'undo_' . $ref)->successful()
                : $this->stripe('post', '/payment_intents/' . rawurlencode($ref) . '/cancel')->successful();
            if (! $done) {
                Log::critical("Payment {$ref} of a failed checkout could not be released; check it in Stripe.");
            }
        } catch (\Throwable $e) {
            Log::critical("Payment {$ref} of a failed checkout could not be released; check it in Stripe. " . $e->getMessage());
        }
    }

    private function confirmed(string $id, float $amount, string $token): array
    {
        if (! str_starts_with($id, 'pi_') || $token === '') {
            throw new CheckoutPaymentException('This payment could not be confirmed.', 422);
        }
        $response = $this->stripe('get', '/payment_intents/' . rawurlencode($id));
        $ok = $response->successful()
            && $response->json('status') === 'requires_capture'
            && (int) $response->json('amount') === (int) round($amount * 100)
            && hash_equals($token, (string) $response->json('metadata.checkout_token'));
        if (! $ok) {
            throw new CheckoutPaymentException('Your bank did not confirm this payment. Please try again.');
        }

        return ['reference' => $id, 'test' => false];
    }

    /** Only the signed-in customer's own card. */
    private function savedCard(?User $user, array $input): ?array
    {
        if (! filled($input['saved_payment_method_id'] ?? null)) {
            return null;
        }
        if (! $user) {
            throw new CheckoutPaymentException('Please sign in to use a saved card.', 401);
        }
        try {
            return $this->cards->resolveForPurchase($user, ['saved_payment_method_id' => $input['saved_payment_method_id']]);
        } catch (ValidationException $e) {
            throw new CheckoutPaymentException(collect($e->errors())->flatten()->first() ?: 'This saved card cannot be charged.', 422);
        }
    }

    private function stripe(string $method, string $path, array $data = [], ?string $idempotencyKey = null)
    {
        $request = Http::asForm()->withBasicAuth(StripeKeys::secret(), '')->timeout(20);
        if ($idempotencyKey) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        try {
            return $method === 'get'
                ? $request->get('https://api.stripe.com/v1' . $path, $data)
                : $request->post('https://api.stripe.com/v1' . $path, $data);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new CheckoutPaymentException('The payment service did not answer. Please try again in a moment.', 503);
        }
    }
}
