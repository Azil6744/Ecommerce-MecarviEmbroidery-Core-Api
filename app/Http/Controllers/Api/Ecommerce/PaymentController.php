<?php

namespace App\Http\Controllers\Api\Ecommerce;

use App\Http\Controllers\Controller;
use App\Exceptions\CheckoutPaymentException;
use App\Services\CheckoutCardPaymentService;
use App\Services\OrderPaymentReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Omnipay\Omnipay;
use App\Models\EcommerceOrder;
use App\Models\EcommerceGiftCardOrder;
use App\Models\PaymentGateway;

class PaymentController extends Controller
{
    private $stripeGateway;
    private $paypalGateway;

    public function __construct()
    {
        if (! class_exists(Omnipay::class)) {
            return;
        }

        // Check Stripe Database Gateway first, then fallback to services.stripe config
        // Same Stripe keys as memberships and saved cards (active gateway row, else .env; placeholders skipped).
        $stripeSecret = \App\Services\StripeKeys::secret();

        if (filled($stripeSecret)) {
            $this->stripeGateway = Omnipay::create('Stripe');
            $this->stripeGateway->setApiKey($stripeSecret);
        }

        // Check PayPal Database Gateway first, then fallback to services.paypal config
        $paypalModel = PaymentGateway::where('provider', 'paypal')->first();
        $paypalClientId = ($paypalModel && $paypalModel->is_active && filled($paypalModel->public_key))
            ? $paypalModel->public_key
            : config('services.paypal.client_id');
        $paypalSecret = ($paypalModel && $paypalModel->is_active && filled($paypalModel->secret_key))
            ? $paypalModel->secret_key
            : config('services.paypal.secret');
        $paypalMode = $paypalModel
            ? ($paypalModel->is_test_mode ? 'sandbox' : 'live')
            : config('services.paypal.mode', 'sandbox');

        if (filled($paypalClientId) && filled($paypalSecret)) {
            $this->paypalGateway = Omnipay::create('PayPal_Rest');
            $this->paypalGateway->setClientId($paypalClientId);
            $this->paypalGateway->setSecret($paypalSecret);
            $this->paypalGateway->setTestMode($paypalMode === 'sandbox');
        }
    }

    public function showOrder($order)
    {
        if (request()->query('type') === 'gift_card') {
            $query = EcommerceGiftCardOrder::query();
            if (is_numeric($order)) {
                $query->where(function ($q) use ($order) {
                    $q->where('id', $order)->orWhere('order_number', $order);
                });
            } else {
                $query->where('order_number', $order);
            }
            $item = $query->firstOrFail();

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $item->id,
                    'order_number' => $item->order_number,
                    'status' => strtolower(str_replace(' ', '_', $item->order_status)),
                    'payment_status' => $item->payment_status,
                    'payment_method' => 'card',
                    'currency' => 'USD',
                    'total_amount' => (float) $item->giftcard_amount,
                    'subtotal' => (float) $item->giftcard_amount,
                    'shipping_amount' => 0.0,
                    'discount_amount' => 0.0,
                    'tax_amount' => 0.0,
                    'shipping_address' => null,
                    'billing_address' => null,
                    'shipping_method' => 'Email',
                    'loyalty_points_earned' => 0,
                    'estimated_delivery_at' => null,
                    'created_at' => optional($item->created_at)->toIso8601String(),
                    'items' => [
                        [
                            'id' => $item->id,
                            'name' => 'Gift Card Purchase',
                            'product' => [
                                'name' => 'Gift Card Purchase',
                                'price' => (float) $item->giftcard_amount,
                                'thumbnail' => '/assets/images/logo.webp'
                            ],
                            'quantity' => 1,
                            'unit_price' => (float) $item->giftcard_amount,
                            'total_price' => (float) $item->giftcard_amount,
                        ]
                    ],
                ],
            ]);
        }

        $query = EcommerceOrder::with(['items.product.category']);

        if (is_numeric($order)) {
            $query->where(function ($q) use ($order) {
                $q->where('id', $order)->orWhere('order_number', $order);
            });
        } else {
            $query->where('order_number', $order);
        }

        $item = $query->firstOrFail();
        \App\Support\OrderAccess::assert(request(), $item);
        $subtotal = (float) ($item->subtotal ?: $item->items->sum('total_price'));

        return response()->json([
            'success' => true,
            'data' => array_merge([
                'id' => $item->id,
                'order_number' => $item->order_number,
                'status' => strtolower((string) $item->status),
                'payment_status' => $item->payment_status,
                'payment_method' => $item->payment_method,
                'currency' => $item->currency ?? 'USD',
                'total_amount' => (float) $item->total_amount,
                'subtotal' => round($subtotal, 2),
                'shipping_amount' => (float) ($item->shipping_amount ?? 0),
                'discount_amount' => (float) ($item->discount_amount ?? 0),
                'customer_name' => $item->customer_name,
                'customer_email' => $item->customer_email,
                'customer_phone' => $item->customer_phone,
                'shipping_address' => $item->shipping_address,
                'billing_address' => $item->billing_address,
                'shipping_method' => $item->shipping_method,
                'shipping_type' => $item->shipping_type ?? ($item->metadata['checkout_payload']['shipping_type'] ?? null),
                'shipping_groups' => $item->metadata['checkout_payload']['shipping_groups'] ?? [],
                'packages' => $item->metadata['packages'] ?? ($item->metadata['checkout_payload']['packages'] ?? []),
                'packaging_mode' => $item->metadata['packaging_mode'] ?? 'together',
                'packaging_style' => $item->metadata['packaging_style'] ?? 'standard',
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'donation_amount' => (float) ($item->donation_amount ?? 0),
                'packaging_amount' => (float) ($item->metadata['packaging_amount'] ?? 0),
                'membership_plan_name' => $item->membership_plan_name,
                'metadata' => \App\Support\OrderAccess::customerMetadata($item->metadata),
                'transaction_id' => ($item->order_number ? 'tx_' . strtolower(str_replace(['-', ' '], '', $item->order_number)) : null),
                'loyalty_points_earned' => (int) ($item->loyalty_points_earned ?? 0),
                'tip_amount' => (float) ($item->tip_amount ?? 0),
                'estimated_delivery_at' => optional($item->estimated_delivery_at)->toIso8601String(),
                'created_at' => optional($item->created_at)->toIso8601String(),
                'items' => $item->items,
            ], \App\Services\OrderConfirmationPresenter::extras($item)),
        ]);
    }

    /**
     * Process a payment using token or redirect.
     */
    public function process(Request $request)
    {
        $isGiftCard = $request->input('type') === 'gift_card';

        $request->validate([
            'order_id' => 'required',
            'payment_method' => 'required|in:stripe,paypal,wallet',
            'payment_token' => ($isGiftCard ? 'required_if:payment_method,stripe|' : 'nullable|') . 'string',
        ]);

        if ($isGiftCard) {
            if (! $request->user()) {
                return response()->json(['success' => false, 'message' => 'Please sign in to pay for a gift card.'], 401);
            }
            $order = EcommerceGiftCardOrder::findOrFail($request->order_id);

            if ($order->payment_status === 'paid') {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is already paid.'
                ], 400);
            }
        } else {
            $order = EcommerceOrder::findOrFail($request->order_id);
            \App\Support\OrderAccess::assert($request, $order);

            if (in_array(strtolower((string) $order->status), ['cancelled', 'canceled'], true)) {
                return response()->json(['success' => false, 'message' => 'This order was cancelled and can no longer be paid.'], 422);
            }
            // A saved payment reference means the money was really taken: never charge twice.
            if ($order->status === 'paid' || $order->payment_status === 'paid' || filled(OrderPaymentReference::get($order))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is already paid.'
                ], 400);
            }
        }

        if ($request->payment_method === 'stripe' && ! $isGiftCard && blank($request->payment_token)) {
            try {
                return response()->json(['success' => true, 'redirect_url' => app(CheckoutCardPaymentService::class)->startHosted($order, $this->returnSite($request, $order))]);
            } catch (CheckoutPaymentException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus);
            }
        }

        if ($request->payment_method === 'stripe') {
            if ($this->shouldUseStripeTestMode()) {
                return $this->processStripeTestPayment($order, $request->payment_token, $isGiftCard);
            }

            if (! $this->stripeGateway) {
                return response()->json([
                    'success' => false,
                    'message' => 'Stripe payment gateway is not configured.',
                ], 503);
            }

            return $this->processStripe($order, $request->payment_token, $isGiftCard);
        } else if ($request->payment_method === 'paypal') {
            if (! $this->paypalGateway) {
                return response()->json([
                    'success' => false,
                    'message' => 'PayPal payment gateway is not configured.',
                ], 503);
            }

            return $this->processPayPal($order, $isGiftCard);
        } else if ($request->payment_method === 'wallet') {
            // Two clicks at the same moment must not take the money twice.
            $lock = Cache::lock('order-wallet-payment-' . ($isGiftCard ? 'gift-' : '') . $order->id, 60);
            if (! $lock->get()) {
                return response()->json(['success' => false, 'message' => 'This payment is already being processed. Please wait a moment.'], 409);
            }
            try {
                $order->refresh();
                if ($order->payment_status === 'paid' || (! $isGiftCard && in_array(strtolower((string) $order->status), ['cancelled', 'canceled'], true))) {
                    return response()->json(['success' => false, 'message' => 'This order was already paid or cancelled.'], 400);
                }

                return $this->processWallet($request, $order, $isGiftCard);
            } finally {
                $lock->release();
            }
        }
    }

    /** The customer is back from Stripe's payment page. */
    public function stripeSuccess(Request $request)
    {
        $order = EcommerceOrder::findOrFail((int) $request->input('order_id'));
        try {
            $this->settleHosted($order, (string) $request->input('session_id'));
        } catch (CheckoutPaymentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus);
        }

        return response()->json(['success' => true, 'message' => 'Payment successful.', 'data' => ['order_number' => $order->order_number]]);
    }

    /** Called by the customer's return and by Stripe's webhook; whichever comes second changes nothing. */
    public function settleHosted(EcommerceOrder $order, string $sessionId): void
    {
        $cards = app(CheckoutCardPaymentService::class);
        $paid = $cards->hostedPayment($order, $sessionId);

        $refund = DB::transaction(function () use ($order, $paid) {
            $order = EcommerceOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $known = OrderPaymentReference::get($order);
            if ($known === $paid['reference']) {
                return false;
            }
            if ($order->payment_status === 'paid' || $known !== '' || in_array(strtolower((string) $order->status), ['cancelled', 'canceled'], true)) {
                return true;
            }
            $this->markPaid($order);
            $order->payment_method = 'stripe';
            OrderPaymentReference::set($order, 'stripe', $paid['reference'], (float) $order->total_amount);
            $order->save();

            return false;
        });
        if ($refund) {
            $cards->undo($paid);
            throw new CheckoutPaymentException('This order was already paid or cancelled, so this second payment is being returned to your card.', 409);
        }
    }

    /** Where to send the customer after paying: only one of our own sites. */
    private function returnSite(Request $request, EcommerceOrder $order): string
    {
        $sites = array_map(fn ($url) => rtrim((string) $url, '/'), array_filter([
            config('services.user_panel.url'), config('services.business_panel.url'), config('services.website.url'),
        ]));
        $origin = rtrim((string) $request->header('Origin'), '/');
        $local = app()->environment(['local', 'testing']) && in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1'], true);
        if ($origin !== '' && ($local || in_array($origin, $sites, true))) {
            return $origin;
        }

        return rtrim((string) config($order->user?->role === 'business' ? 'services.business_panel.url' : 'services.user_panel.url'), '/');
    }

    /**
     * Process Stripe Payment
     */
    private function processStripe($order, $token, bool $isGiftCard = false)
    {
        try {
            $amount = $isGiftCard ? $order->giftcard_amount : $order->total_amount;
            $response = $this->stripeGateway->purchase([
                'amount' => $amount,
                'currency' => env('CASHIER_CURRENCY', 'USD'),
                'token' => $token,
                'description' => ($isGiftCard ? 'Gift Card Order #' : 'Order #') . $order->order_number,
                'metadata' => [
                    'order_id' => $order->id,
                    'type' => $isGiftCard ? 'gift_card' : 'order',
                ]
            ])->send();

            if ($response->isSuccessful()) {
                if ($isGiftCard) {
                    $order->payment_status = 'paid';
                    $order->order_status = 'Pending Gift Card Issue';
                    $order->payment_method = 'stripe';
                    // Stripe charge id (ch_…): GiftCardPaymentRefundService refunds against it.
                    $order->transaction_id = (string) $response->getTransactionReference();
                    $order->paid_at = now();
                } else {
                    $this->markPaid($order);
                    $order->payment_method = 'stripe';
                    // Stripe charge id (ch_…): refunds are made against it.
                    OrderPaymentReference::set($order, 'stripe', (string) $response->getTransactionReference(), (float) $amount);
                }
                $order->save();

                if ($isGiftCard) {
                    \App\Services\LoyaltyService::awardPointsForGiftCard(
                        $order->customer_id,
                        (float) $order->giftcard_amount,
                        $order->id,
                        $order->order_number,
                        'pending'
                    );
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Payment successful.',
                    'transaction_reference' => $response->getTransactionReference(),
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $response->getMessage()
                ], 400);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    private function shouldUseStripeTestMode(): bool
    {
        return app()->environment(['local', 'testing']) && blank(\App\Services\StripeKeys::secret());
    }

    private function processStripeTestPayment($order, string $token, bool $isGiftCard = false)
    {
        $allowedPrefixes = ['test_card_4242424242424242', 'tok_visa', 'test_card_success'];
        $isApprovedToken = collect($allowedPrefixes)->contains(fn ($prefix) => str_starts_with($token, $prefix));

        if (! $isApprovedToken) {
            return response()->json([
                'success' => false,
                'message' => 'Local Stripe test mode only accepts the 4242 4242 4242 4242 test card.',
            ], 400);
        }

        $testReference = 'test_stripe_' . $order->id . '_' . now()->timestamp;
        if ($isGiftCard) {
            $order->payment_status = 'paid';
            $order->order_status = 'Pending Gift Card Issue';
            $order->payment_method = 'stripe';
            $order->transaction_id = $testReference;
            $order->paid_at = now();
            $order->save();

            \App\Services\LoyaltyService::awardPointsForGiftCard(
                $order->customer_id,
                (float) $order->giftcard_amount,
                $order->id,
                $order->order_number,
                'pending'
            );
        } else {
            $this->markPaid($order);
            $order->payment_method = 'stripe';
            $order->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Test payment successful.',
            'transaction_reference' => $testReference,
            'test_mode' => true,
        ]);
    }

    /** A paid order that was only waiting moves on; an order on hold or in production keeps its status. */
    private function markPaid(EcommerceOrder $order): void
    {
        $order->payment_status = 'paid';
        if (in_array(strtolower((string) $order->status), ['', 'pending', 'payment_pending'], true)) {
            $order->status = 'confirmed';
        }
    }

    public function paypalReady(): bool
    {
        return (bool) $this->paypalGateway;
    }

    /** The PayPal page where the customer approves the payment of this order. */
    public function startPaypal(EcommerceOrder $order): string
    {
        $answer = $this->processPayPal($order)->getData(true);
        if (empty($answer['redirect_url'])) {
            throw new \App\Exceptions\CheckoutPaymentException('PayPal could not start the payment. Please try again or choose another payment method.');
        }

        return $answer['redirect_url'];
    }

    /**
     * Process PayPal Payment
     */
    private function processPayPal($order, bool $isGiftCard = false)
    {
        try {
            $origin = request()->header('Origin') ?: (request()->header('Referer') ? parse_url(request()->header('Referer'), PHP_URL_SCHEME) . '://' . parse_url(request()->header('Referer'), PHP_URL_HOST) : null);
            $frontendUrl = env('FRONTEND_URL') ?: ($origin ?: (config('app.frontend_url') ?: (app()->environment('production') ? 'https://mecarviembroidery.com' : 'http://localhost:3000')));
            $frontendUrl = rtrim($frontendUrl, '/');
            $amount = $isGiftCard ? $order->giftcard_amount : $order->total_amount;
            $typeParam = $isGiftCard ? '&type=gift_card' : '';

            $response = $this->paypalGateway->purchase([
                'amount' => $amount,
                'currency' => env('CASHIER_CURRENCY', 'USD'),
                'description' => ($isGiftCard ? 'Gift Card Order #' : 'Order #') . $order->order_number,
                'returnUrl' => $frontendUrl . '/checkout/payment/success?order_id=' . $order->id . $typeParam,
                'cancelUrl' => $frontendUrl . '/checkout/payment/cancel?order_id=' . $order->id . $typeParam,
            ])->send();

            if ($response->isRedirect()) {
                // The approval is only good for this order.
                Cache::put('order_paypal_' . $response->getTransactionReference(), [
                    'type' => $isGiftCard ? 'gift_card' : 'order', 'id' => $order->id, 'amount' => (float) $amount,
                ], now()->addHours(3));

                return response()->json([
                    'success' => true,
                    'redirect_url' => $response->getRedirectUrl(),
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $response->getMessage()
                ], 400);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Handle PayPal Success
     */
    public function paypalSuccess(Request $request)
    {
        $paymentId = $request->query('paymentId');
        $payerId = $request->query('PayerID');
        $orderId = $request->query('order_id');
        $isGiftCard = $request->query('type') === 'gift_card';

        if (!$paymentId || !$payerId || !$orderId) {
            return response()->json(['success' => false, 'message' => 'Invalid PayPal callback parameters'], 400);
        }

        $order = $isGiftCard ? EcommerceGiftCardOrder::findOrFail($orderId) : EcommerceOrder::findOrFail($orderId);

        $started = Cache::get('order_paypal_' . $paymentId);
        if (! $started || $started['type'] !== ($isGiftCard ? 'gift_card' : 'order') || (int) $started['id'] !== (int) $order->id
            || abs($started['amount'] - (float) ($isGiftCard ? $order->giftcard_amount : $order->total_amount)) > 0.009) {
            return response()->json(['success' => false, 'message' => 'This PayPal payment does not belong to this order.'], 422);
        }

        // Checked before the money is taken: a cancelled or already paid order takes no second payment.
        $lock = Cache::lock('order-paypal-payment-' . ($isGiftCard ? 'gift-' : '') . $order->id, 60);
        if (! $lock->get()) {
            return response()->json(['success' => false, 'message' => 'This payment is already being processed. Please wait a moment.'], 409);
        }
        try {
            $order->refresh();
            if ($order->payment_status === 'paid') {
                return response()->json(['success' => true, 'message' => 'This order is already paid.']);
            }
            if (! $isGiftCard && in_array(strtolower((string) $order->status), ['cancelled', 'canceled'], true)) {
                return response()->json(['success' => false, 'message' => 'This order was cancelled, so no payment was taken.'], 422);
            }
            $response = $this->paypalGateway->completePurchase([
                'payer_id' => $payerId,
                'transactionReference' => $paymentId,
            ])->send();

            if ($response->isSuccessful()) {
                if ($isGiftCard) {
                    $order->payment_status = 'paid';
                    $order->order_status = 'Pending Gift Card Issue';
                    $order->payment_method = 'paypal';
                    // PayPal sale id: refunds are made against it.
                    $order->transaction_id = (string) ($response->getTransactionReference() ?: $paymentId);
                    $order->paid_at = now();
                } else {
                    $this->markPaid($order);
                    $order->payment_method = 'paypal';
                    // PayPal sale id: refunds are made against it.
                    OrderPaymentReference::set($order, 'paypal', (string) ($response->getTransactionReference() ?: $paymentId), (float) $order->total_amount);
                }
                $order->save();

                if ($isGiftCard) {
                    \App\Services\LoyaltyService::awardPointsForGiftCard(
                        $order->customer_id,
                        (float) $order->giftcard_amount,
                        $order->id,
                        $order->order_number,
                        'pending'
                    );
                }

                return response()->json([
                     'success' => true,
                     'message' => 'PayPal payment successful.'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => $response->getMessage()
                ], 400);
            }
        } catch (\Exception $e) {
             return response()->json([
                 'success' => false,
                 'message' => $e->getMessage()
              ], 500);
        } finally {
            $lock->release();
        }
    }

    /**
     * Handle PayPal Cancel
     */
    public function paypalCancel(Request $request)
    {
        return response()->json([
            'success' => false,
            'message' => 'User cancelled the PayPal payment.',
        ]);
    }

    /**
     * Process Wallet Payment
     */
    private function processWallet(Request $request, $order, bool $isGiftCard = false)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required to pay with wallet.'
            ], 401);
        }

        $token = $request->header('X-Central-Auth-Token') ?? $request->bearerToken();
        $walletBalance = \App\Services\WalletService::getWalletBalance($user, $token);

        $amount = $isGiftCard ? $order->giftcard_amount : $order->total_amount;

        if ($walletError = \App\Services\MecarviCashService::validateWalletSpend($user, (float) $amount, $walletBalance)) {
            return response()->json(['success' => false, 'message' => $walletError], 422);
        }

        if ($walletBalance < $amount) {
            return response()->json([
                'success' => false,
                'message' => "Insufficient wallet balance. You need $" . number_format($amount, 2) . " but only have $" . number_format($walletBalance, 2) . "."
            ], 400);
        }

        $debitSuccess = \App\Services\WalletService::adjustWallet(
            $user->id,
            $amount,
            'debit',
            "Payment for order #{$order->order_number}",
            $order->order_number
        );

        if (!$debitSuccess) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to deduct payment from your wallet. Please try again.'
            ], 500);
        }

        if ($isGiftCard) {
            $order->payment_status = 'paid';
            $order->order_status = 'Pending Gift Card Issue';
        } else {
            $this->markPaid($order);
        }
        $order->payment_method = 'wallet';
        $order->save();

        if ($isGiftCard) {
            \App\Services\LoyaltyService::awardPointsForGiftCard(
                $order->customer_id,
                (float) $order->giftcard_amount,
                $order->id,
                $order->order_number,
                'pending'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment successful via Wallet.',
            'transaction_reference' => 'wallet_' . $order->order_number,
        ]);
    }
}
