<?php

namespace Tests\Feature;

use App\Models\EcommerceGiftCard;
use App\Models\EcommerceOrder;
use App\Models\EcommerceReturn;
use App\Models\EcommerceVoucher;
use App\Models\EcommerceWalletTransaction;
use App\Models\User;
use App\Services\OrderPaymentReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** A refund goes back to where the order was paid from, and its email names only those methods. */
class RefundEmailsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $admin;
    private int $stripeStatus = 200;
    private array $stripeBody = ['id' => 're_1', 'status' => 'succeeded'];
    /** @var float[] amounts asked from Stripe */
    private array $stripe = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.stripe.com')) {
                $this->stripe[] = $request['amount'] / 100;

                return Http::response($this->stripeBody, $this->stripeStatus);
            }

            return Http::response([], 500);
        });
        config(['mail.default' => 'array', 'services.stripe.key' => 'pk_test_' . str_repeat('a1B2', 8), 'services.stripe.secret' => 'sk_test_' . str_repeat('a1B2', 8)]);
        $this->customer = User::factory()->create(['email' => 'buyer@example.test', 'wallet_balance' => 0]);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'email' => 'boss@example.test']);
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $this->admin->assignRole('super_admin');
    }

    private function as(User $user)
    {
        app('auth')->forgetGuards();
        $token = $user->createToken('t')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function order(array $meta = [], array $more = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($more + [
            'user_id' => $this->customer->id, 'order_number' => 'ORD-RM-' . random_int(1000, 9999), 'subtotal' => 100, 'total_amount' => 100, 'payment_status' => 'paid',
            'payment_method' => 'card', 'status' => 'processing', 'customer_name' => 'Marcus Johnson', 'customer_email' => 'buyer@example.test', 'order_date' => now(),
            'metadata' => $meta + ['card_brand' => 'visa', 'card_last_four' => '4242'],
        ]);
        $order->items()->create(['product_name' => 'Hoodie', 'product_sku' => 'H1', 'quantity' => 2, 'unit_price' => 50, 'total_price' => 100]);
        $order->transactions()->create(['user_id' => $this->customer->id, 'type' => 'payment', 'amount' => 100, 'status' => 'completed', 'payment_method' => 'card', 'reference_id' => 'pi_test_1']);
        OrderPaymentReference::set($order, 'stripe', 'pi_test_1', 100);

        return $order->fresh();
    }

    /** Paid $40 with Mecarvi Cash and $60 by card. */
    private function mixed(array $meta = []): EcommerceOrder
    {
        $order = $this->order($meta + ['wallet_amount' => 40, 'wallet_secondary_method' => 'card', 'wallet_secondary_amount' => 60], ['payment_method' => 'wallet']);
        EcommerceWalletTransaction::create(['user_id' => $this->customer->id, 'type' => 'debit', 'amount' => -40, 'balance_after' => 0, 'description' => 'Order', 'reference_id' => $order->order_number]);

        return $order;
    }

    private function inspected(EcommerceOrder $order, float $amount = 100): EcommerceReturn
    {
        return EcommerceReturn::create([
            'user_id' => $this->customer->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'return_number' => '#RTN-2026-' . random_int(10000, 99999), 'reason' => 'Wrong size',
            'status' => 'inspection', 'refund_amount' => $amount, 'refund_origin' => 'return_refund', 'received_at' => now(), 'inspection_condition' => 'Good',
            'return_items' => [['order_item_id' => $order->items()->first()->id, 'quantity' => 2, 'price' => 50]],
        ]);
    }

    private function approve(EcommerceReturn $r, array $body)
    {
        return $this->as($this->admin)->postJson("/api/ecommerce/admin/refunds/{$r->id}/approve", $body);
    }

    private function cancel(EcommerceOrder $order, array $body)
    {
        return $this->as($this->admin)->putJson("/api/ecommerce/admin/orders/{$order->id}/status", $body + ['status' => 'cancelled', 'cancellation_reason' => 'Duplicate Order', 'note' => 'Ordered twice.', 'notify_email' => true]);
    }

    /** Texts of the emails to the customer, by subject. */
    private function mails(): array
    {
        $out = [];
        foreach (Mail::mailer('array')->getSymfonyTransport()->messages() as $m) {
            $e = $m->getOriginalMessage();
            if ($e->getTo()[0]->getAddress() === 'buyer@example.test') {
                $this->assertStringNotContainsString('{{', $e->getHtmlBody());
                $out[$e->getSubject()][] = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace(['/<style.*?<\/style>/s', '/<(br|\/td|\/tr|\/div|\/p|\/h1)[^>]*>/'], [' ', ' '], $e->getHtmlBody())))));
            }
        }

        return $out;
    }

    private function has(string $text, array $parts, array $not = []): void
    {
        foreach ($parts as $p) {
            $this->assertStringContainsString($p, $text);
        }
        foreach ($not as $p) {
            $this->assertStringNotContainsString($p, $text);
        }
    }

    private function cash(): float
    {
        return (float) EcommerceWalletTransaction::where('user_id', $this->customer->id)->where('amount', '>', 0)->sum('amount');
    }

    private const ISSUED = 'Your Mecarvi order refund has been issued';
    private const PART_FAILED = 'Part of your Mecarvi order refund failed';
    private const FAILED = 'Your Mecarvi order refund failed';

    public function test_card_only_order_shows_only_the_card(): void
    {
        $r = $this->inspected($this->order());
        $this->approve($r, ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'])->assertOk();
        $this->assertSame([100], $this->stripe);
        $text = $this->mails()[self::ISSUED][0];
        $this->has($text, ['Visa ending in 4242', '$100.00 USD', 'Full refund', ltrim($r->return_number, '#'), 'Wrong size', 'to your original payment method.'], ['Mecarvi Cash', 'oucher', 'ift card', 'PayPal', 'Bank transfer', 'Store Credit']);
    }

    public function test_mixed_order_is_split_and_both_parts_are_named(): void
    {
        $order = $this->mixed();
        $this->approve($this->inspected($order), ['approved_amount' => 50, 'refund_method' => 'Original Payment Method'])->assertOk();
        $this->assertSame([30], $this->stripe);
        $this->assertEquals(20.0, $this->cash());
        $this->has($this->mails()[self::ISSUED][0], ['Visa ending in 4242', '$30.00 USD', 'Mecarvi Cash', '$20.00 USD', 'Partial refund', '$50.00', 'original payment methods.'], ['oucher', 'PayPal']);
        // The rest goes back in the same way and never more than was paid with each.
        $this->approve($this->inspected($order), ['approved_amount' => 50, 'refund_method' => 'Original Payment Method'])->assertOk();
        $this->assertSame([30, 30], $this->stripe);
        $this->assertEquals(40.0, $this->cash());
    }

    public function test_declined_card_still_refunds_the_rest_and_the_retry_sends_only_the_card(): void
    {
        $this->stripeStatus = 402;
        $this->stripeBody = ['error' => ['message' => 'Card closed']];
        $r = $this->inspected($this->mixed());
        $body = ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'];
        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'manual_payout_required']);
        $this->assertEquals(40.0, $this->cash());
        $this->has($this->mails()[self::PART_FAILED][0], ['$60.00 USD', 'Visa ending in 4242', 'Failed', 'The payment processor could not complete the card refund.', 'Mecarvi Cash', '$40.00 USD', '$100.00 USD'], ['oucher', 'Card closed']);
        $this->assertNotSame('refunded', $r->fresh()->status);

        $this->approve($r, $body)->assertStatus(422);
        $this->assertEquals(40.0, $this->cash());
        $this->assertCount(1, $this->mails()[self::PART_FAILED]);

        $this->stripeStatus = 200;
        $this->stripeBody = ['id' => 're_2', 'status' => 'succeeded'];
        $this->approve($r, $body)->assertOk();
        $this->assertEquals(40.0, $this->cash());
        $this->assertSame([60, 60, 60], $this->stripe);
        $this->assertSame('refunded', $r->fresh()->status);
        $this->has($this->mails()[self::ISSUED][0], ['$60.00 USD', '$40.00 USD', 'Full refund']);
        $this->approve($r, $body)->assertStatus(422)->assertJson(['code' => 'already_refunded']);
    }

    public function test_declined_card_on_a_card_order_says_the_whole_refund_failed(): void
    {
        $this->stripeStatus = 402;
        $this->stripeBody = ['error' => ['message' => 'No']];
        $r = $this->inspected($this->order());
        $this->approve($r, ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'])->assertStatus(422);
        $mails = $this->mails();
        $this->has($mails[self::FAILED][0], ['We were unable to complete your order refund.', '$100.00 USD'], ['Successfully refunded', 'Mecarvi Cash', 'part of']);
        $this->assertArrayNotHasKey(self::ISSUED, $mails);
        // Sent by hand instead.
        $this->approve($r, ['approved_amount' => 100, 'refund_method' => 'Original Payment Method', 'manual_payout_confirmed' => true])->assertOk();
        $this->has($this->mails()[self::ISSUED][0], ['Visa ending in 4242', '$100.00 USD']);
    }

    public function test_an_unclear_answer_sends_no_failed_email(): void
    {
        $this->stripeStatus = 500;
        $r = $this->inspected($this->mixed());
        $this->approve($r, ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'])->assertStatus(422);
        $this->assertSame([], array_filter(array_keys($this->mails()), fn ($s) => str_contains($s, 'refund')));
        $this->assertEquals(0.0, $this->cash());
        // Checked by hand: the card part went through, now only the wallet part is sent.
        $this->approve($r, ['approved_amount' => 100, 'refund_method' => 'Original Payment Method', 'manual_payout_confirmed' => true])->assertOk();
        $this->assertEquals(40.0, $this->cash());
        $this->assertCount(1, $this->stripe);
        $this->has($this->mails()[self::ISSUED][0], ['$60.00 USD', '$40.00 USD']);
    }

    public function test_gift_card_and_voucher_parts_are_named(): void
    {
        $order = $this->order([], ['total_amount' => 60]);
        $card = EcommerceGiftCard::create(['code' => 'GC-AAAA-7788', 'initial_balance' => 50, 'current_balance' => 25, 'status' => 'partially used', 'recipient_email' => 'buyer@example.test', 'recipient_name' => 'M', 'sender_name' => 'S', 'issue_type' => 'Manual', 'currency' => 'USD']);
        $card->transactions()->create(['transaction_type' => 'Redemption', 'amount' => -25, 'order_id' => $order->id]);
        $voucher = EcommerceVoucher::create(['code' => 'VCH-TEST-6721', 'user_id' => $this->customer->id, 'holder_type' => 'customer', 'holder_name' => 'M', 'holder_email' => 'buyer@example.test', 'amount' => 15, 'balance' => 0, 'status' => 'used', 'usage_type' => 'single', 'issued_at' => now(), 'expires_at' => now()->addYear(), 'currency' => 'USD', 'issue_category' => 'Other', 'issued_by_name' => 'Admin']);
        $order->update(['metadata' => $order->metadata + ['vouchers_applied' => [['code' => $voucher->code, 'amount' => 15]]]]);
        $this->approve($this->inspected($order->fresh()), ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'])->assertOk();
        $new = EcommerceVoucher::where('refunded_from_voucher_id', $voucher->id)->sole();
        $this->has($this->mails()[self::ISSUED][0], ['Visa ending in 4242', '$60.00 USD', 'Gift card ending in 7788', '$25.00 USD', 'Voucher ending in ' . substr(str_replace('-', '', $new->code), -4), '$15.00 USD', 'Valid through ' . now()->addYear()->format('M j, Y'), 'Full refund', '$100.00'], ['Mecarvi Cash']);
    }

    public function test_store_credit_comes_as_a_new_gift_card(): void
    {
        $this->approve($this->inspected($this->order()), ['approved_amount' => 100, 'refund_method' => 'Store Credit (Gift Card)'])->assertOk();
        $card = EcommerceGiftCard::sole();
        $this->has($this->mails()[self::ISSUED][0], ['New gift card ending in ' . substr($card->code, -4), '$100.00 USD', 'Sent to you as a new gift card', 'Your order refund has been issued.'], ['Visa', 'original payment', 'Restored']);
    }

    public function test_cancelling_sends_the_cancellation_and_the_refund_email(): void
    {
        $order = $this->mixed();
        $this->cancel($order, ['refund_action' => 'full', 'refund_method' => 'original'])->assertOk();
        $this->assertSame([60], $this->stripe);
        $this->assertEquals(40.0, $this->cash());
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $mails = $this->mails();
        $this->assertCount(1, $mails[self::ISSUED]);
        $this->assertNotEmpty(array_filter(array_keys($mails), fn ($s) => stripos($s, 'cancel') !== false));
        $this->has($mails[self::ISSUED][0], ['$60.00 USD', '$40.00 USD', 'Full refund', 'Order cancelled: Duplicate Order']);
    }

    public function test_cancelling_with_a_declined_card(): void
    {
        $this->stripeStatus = 402;
        $order = $this->mixed();
        $this->cancel($order, ['refund_action' => 'full', 'refund_method' => 'original'])->assertOk();
        $this->assertEquals(40.0, $this->cash());
        $this->assertSame(['cancelled', 'partially_refunded'], [$order->fresh()->status, $order->fresh()->payment_status]);
        $mails = $this->mails();
        $this->has($mails[self::PART_FAILED][0], ['$60.00 USD', '$40.00 USD']);
        $this->assertArrayNotHasKey(self::ISSUED, $mails);
        // Finished later in Refund Requests: only the card part is sent.
        $this->stripeStatus = 200;
        $this->approve(EcommerceReturn::where('order_id', $order->id)->sole(), ['approved_amount' => 100, 'refund_method' => 'Original Payment Method'])->assertOk();
        $this->assertEquals(40.0, $this->cash());
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->has($this->mails()[self::ISSUED][0], ['$60.00 USD', '$40.00 USD']);
    }

    public function test_no_refund_means_no_refund_email(): void
    {
        $this->cancel($this->order(), ['refund_action' => 'none'])->assertOk();
        $this->assertSame([], array_filter(array_keys($this->mails()), fn ($s) => str_contains($s, 'refund')));
    }

    public function test_customer_cancel_of_a_mixed_order(): void
    {
        $order = $this->mixed();
        $this->as($this->customer)->postJson("/api/ecommerce/orders/{$order->id}/cancel", ['reason' => 'Changed my mind'])->assertOk();
        $this->assertEquals(40.0, $this->cash());
        $this->assertArrayNotHasKey(self::ISSUED, $this->mails()); // the card part still waits for the team
        $r = EcommerceReturn::where('order_id', $order->id)->sole();
        $this->approve($r, ['approved_amount' => 60, 'refund_method' => 'Original Payment Method'])->assertOk();
        $this->assertSame([60], $this->stripe);
        $this->assertEquals(40.0, $this->cash());
        $this->has($this->mails()[self::ISSUED][0], ['$60.00 USD', '$40.00 USD', '$100.00', 'Full refund']);
    }

    public function test_customer_cancel_of_a_wallet_order(): void
    {
        $order = $this->order([], ['payment_method' => 'wallet']);
        EcommerceWalletTransaction::create(['user_id' => $this->customer->id, 'type' => 'debit', 'amount' => -100, 'balance_after' => 0, 'description' => 'Order', 'reference_id' => $order->order_number]);
        $this->as($this->customer)->postJson("/api/ecommerce/orders/{$order->id}/cancel", ['reason' => 'Changed my mind'])->assertOk();
        $this->assertEquals(100.0, $this->cash());
        $this->has($this->mails()[self::ISSUED][0], ['Mecarvi Cash', '$100.00 USD', 'Full refund', 'RFN-'], ['Visa', 'ending in']);
    }
}
