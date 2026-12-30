<?php

namespace Tests\Feature;

use App\Models\EcommerceCoupon;
use App\Models\EcommerceOrder;
use App\Models\EcommerceLoyaltyTransaction;
use App\Models\EcommerceOrderVerification;
use App\Models\EcommerceReturn;
use App\Models\EcommerceReview;
use App\Models\OrderIntake;
use App\Models\StorePickupLocation;
use App\Models\User;
use App\Support\CustomerEmailTriggers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The order verification, order hold, order intake and review emails, sent by the real actions with the real values. */
class VerificationHoldIntakeReviewEmailsTest extends TestCase
{
    use RefreshDatabase;

    private static int $n = 0;

    private User $customer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        CustomerEmailTriggers::$enabled = true;
        Http::fake(fn () => Http::response([], 500));
        config(['mail.default' => 'array', 'services.internal_notifications.secret' => 'test-secret']);
        Carbon::setTestNow('2027-01-04 15:00:00'); // Monday, 10:00 AM in New York
        $this->customer = User::factory()->create(['name' => 'Marcus Johnson', 'email' => 'buyer@example.test', 'wallet_balance' => 100]);
        $this->admin = User::factory()->create(['role' => 'super_admin', 'email' => 'boss@example.test']);
        \Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
        $this->admin->assignRole('super_admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CustomerEmailTriggers::$enabled = false;
        parent::tearDown();
    }

    private function admin()
    {
        app('auth')->forgetGuards();
        $token = $this->admin->createToken('t')->plainTextToken;

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function order(string $status, array $more = []): EcommerceOrder
    {
        $order = EcommerceOrder::create($more + [
            'user_id' => $this->customer->id, 'order_number' => 'ORD-2026-203892', 'subtotal' => 95, 'total_amount' => 95, 'payment_status' => 'paid', 'payment_method' => 'card', 'status' => $status,
            'customer_name' => 'Marcus Johnson', 'customer_email' => 'buyer@example.test', 'order_date' => '2026-12-22 15:00:00',
            'shipping_address' => json_encode(['name' => 'Marcus Johnson', 'street' => '456 Sample Street', 'suite' => 'Apt 2', 'city' => 'Brooklyn', 'state' => 'NY', 'zip' => '11201', 'country' => 'United States', 'phone' => '(678) 555-0198']),
        ]);
        $order->items()->create(['product_name' => 'Polo', 'product_sku' => 'P', 'quantity' => 6, 'unit_price' => 15, 'total_price' => 90]);

        return $order;
    }

    private function to(EcommerceOrder $order, string $status, array $data = [])
    {
        return $this->admin()->putJson("/api/ecommerce/admin/orders/{$order->id}/status", $data + ['status' => $status, 'note' => 'Step done.'])->assertOk();
    }

    /** The text of the last email with this subject. */
    private function mail(string $subject): string
    {
        $all = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->filter(fn ($e) => $e->getTo()[0]->getAddress() !== 'boss@example.test')->values();
        $found = $all->last(fn ($e) => $e->getSubject() === $subject);
        $this->assertNotNull($found, "No \"{$subject}\". Sent: " . $all->map(fn ($e) => $e->getSubject())->implode(' / '));
        $this->assertStringNotContainsString('{{', $found->getHtmlBody());
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace(['/<style.*?<\/style>/s', '/<(br|\/td|\/tr|\/div|\/p|\/h1)[^>]*>/'], [' ', ' '], $found->getHtmlBody())))));
        if ($dir = getenv('MAIL_HTML')) {
            $html = $found->getHtmlBody();
            foreach ($found->getAttachments() as $a) {
                $html = str_replace('cid:' . $a->getContentId(), 'data:' . $a->getMediaType() . '/' . $a->getMediaSubtype() . ';base64,' . base64_encode($a->getBody()), $html);
            }
            file_put_contents($dir . '/' . ++self::$n . '.html', $html);
        }
        if ($file = getenv('MAIL_TEXTS')) {
            file_put_contents($file, "## {$subject}\n{$text}\n\n", FILE_APPEND);
        }

        return $text;
    }

    private function subjects(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
    }

    private function has(string $text, array $parts, array $not = []): void
    {
        $plain = fn (string $s) => str_replace([':', '−'], ['', '-'], $s); // the designs put names and values apart
        $text = $plain($text);
        foreach ($parts as $p) {
            $this->assertStringContainsString($plain($p), $text);
        }
        foreach ($not as $p) {
            $this->assertStringNotContainsString($plain($p), $text);
        }
    }

    private function start(EcommerceOrder $order, array $more = []): int
    {
        return $this->admin()->postJson('/api/v1/admin/order-verifications', $more + ['order_number' => $order->order_number, 'required_documents' => ['Payment Card Verification'], 'deadline_days' => 2])->assertSuccessful()->json('data.id');
    }

    public function test_verification_emails(): void
    {
        $order = $this->order('processing');
        $id = $this->start($order);
        $this->has($this->mail('Verification required for your Mecarvi order'), ['Hi Marcus,', 'ORD-2026-203892', 'Order date Dec 22, 2026', 'Awaiting verification', 'Submit by Jan 6, 2027 10:00 AM ET', 'Verify order']);

        Carbon::setTestNow('2027-01-05 16:00:00');
        $this->artisan('emails:send-reminders');
        $this->has($this->mail('Reminder: Verify your Mecarvi order'), ['Verification requested on Jan 4, 2027', 'Wednesday, Jan 6, 2027 10:00 AM ET']);

        $this->admin()->postJson("/api/v1/admin/order-verifications/{$id}/request-additional", ['requested_documents' => ['Government-Issued Photo ID', 'Purchase authorization'], 'deadline_days' => 3])->assertOk();
        $this->has($this->mail('Additional information needed to verify your Mecarvi order'), ['Awaiting information', 'Government-Issued Photo ID Driver’s license, passport', 'Purchase authorization', 'Respond by Jan 8, 2027'], ['Note from our team', 'Payment Card']);
        $this->admin()->postJson("/api/v1/admin/order-verifications/{$id}/request-additional", ['requested_documents' => ['Utility Bill'], 'reason_text' => 'The first photo was blurred.'])->assertOk();
        $this->has($this->mail('Additional information needed to verify your Mecarvi order'), ['Utility Bill Document showing your name', 'Note from our team The first photo was blurred.']);

        $this->admin()->postJson("/api/v1/admin/order-verifications/{$id}/approve", ['override_reason' => 'Verified by phone'])->assertOk();
        $this->has($this->mail('Your Mecarvi order verification has been approved'), ['Approved', 'Approved on Jan 5, 2027 11:00 AM ET', 'ORD-2026-203892', 'Dec 22, 2026']);
        $this->assertSame('processing', $order->fresh()->status);
    }

    public function test_declined_cancels_the_order_and_asks_for_the_refund(): void
    {
        $order = $this->order('processing');
        $id = $this->start($order);
        $message = $this->admin()->postJson("/api/v1/admin/order-verifications/{$id}/decline", ['decline_reason' => 'The card does not match.'])->assertOk()->json('message');
        $this->assertStringContainsString('Refund Requests', $message);
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('paid', $order->payment_status);
        $refund = EcommerceReturn::where('order_id', $order->id)->sole();
        $this->assertEquals(95, $refund->refund_amount);
        $this->assertSame('processing', $refund->status);
        $this->has($this->mail('Your Mecarvi order verification has been declined'), ['Reason for decline', 'The card does not match.', 'Order status Cancelled', 'Cancelled on Jan 4, 2027 10:00 AM ET', 'separate refund notification']);
        $this->assertCount(2, $this->subjects(), implode(' / ', $this->subjects())); // required + declined

        // Nothing was paid: cancelled without a refund request.
        $free = $this->order('processing', ['order_number' => 'ORD-2', 'payment_status' => 'unpaid']);
        $this->admin()->postJson('/api/v1/admin/order-verifications/' . $this->start($free) . '/decline', ['decline_reason' => 'No answer.'])->assertOk()->assertJsonPath('message', 'Verification declined and the order was cancelled.');
        $this->assertSame('cancelled', $free->fresh()->status);
        $this->assertSame(1, EcommerceReturn::count());
    }

    public function test_expired_keeps_the_order_on_hold(): void
    {
        $order = $this->order('processing');
        $id = $this->start($order);
        Carbon::setTestNow('2027-01-07 15:00:00');
        $this->artisan('order-verifications:expire-overdue');
        $this->assertSame('expired', EcommerceOrderVerification::find($id)->status);
        $this->assertSame('on_hold', $order->fresh()->status);
        $this->has($this->mail('Your Mecarvi verification deadline has expired'), ['Verification deadline Jan 6, 2027 10:00 AM ET', 'Order status On hold', 'On hold since Jan 4, 2027', 'stays on hold'], ['Cancelled']);
    }

    public function test_hold_and_release_emails(): void
    {
        $order = $this->order('processing');
        $order->items()->first()->update(['product_options' => ['color' => 'Black', 'size' => 'L']]);
        $item = $order->items()->first()->id;
        $hold = ['hold_reason' => 'Inventory / Materials Delay', 'note' => 'Internal supplier note.', 'next_action' => 'Awaiting Materials', 'resolution_type' => 'date', 'resolution_date' => '2027-01-08', 'customer_action_required' => false, 'notify_email' => true];
        $url = "/api/ecommerce/admin/orders/{$order->id}/status";
        $this->admin()->putJson($url, $hold + ['status' => 'on_hold', 'affected_item_id' => $item, 'unavailable_quantity' => 7])->assertStatus(422);
        $this->admin()->putJson($url, $hold + ['status' => 'on_hold', 'affected_item_id' => $item])->assertStatus(422);
        $this->admin()->putJson($url, $hold + ['status' => 'on_hold', 'affected_item_id' => 999999, 'unavailable_quantity' => 1])->assertStatus(422);
        $this->to($order, 'on_hold', $hold + ['affected_item_id' => $item, 'unavailable_quantity' => 2]);
        $this->has($this->mail('Your Mecarvi order is on hold'), ['an item is currently out of stock', 'On hold since Jan 4, 2027 10:00 AM ET', 'Affected item Polo Black • L', 'Unavailable quantity 2 of 6 units', 'Estimated restock Jan 8, 2027', 'No action is required if you prefer to wait'], ['Reason for the hold', 'supplier']);

        $release = ['release_outcome' => 'Hold Released – Proceed with Order', 'note' => 'Go.', 'revised_delivery_date' => '2027-01-12', 'notify_email' => true];
        $this->to($order, 'processing', $release + ['release_reason' => 'Materials / inventory received.']);
        $this->has($this->mail('Your Mecarvi order hold has been released'), ['back in stock', 'Hold released on Jan 4, 2027', 'Restocked item Polo Black • L', 'Available quantity 6 of 6 units', 'Updated estimated delivery Jan 12, 2027']);
        $this->assertCount(2, $this->subjects(), implode(' / ', $this->subjects()));

        // Another reason: the words fit it, and no item is shown.
        $this->to($order, 'on_hold', ['hold_reason' => 'Payment Issue', 'note' => 'The card was refused.', 'resolution_type' => 'until_further_notice', 'customer_action_required' => true, 'customer_action' => 'Update your card.'] + $hold);
        $this->has($this->mail('Your Mecarvi order is on hold'), ['because of a payment issue', 'Reason for the hold Payment Issue', 'The card was refused.', 'Action needed from you Update your card.', 'Questions about your order? Contact support'], ['out of stock', 'Affected item', 'No action is required', 'Prefer not to wait', 'once the item']);
        $this->to($order, 'processing', ['revised_delivery_date' => null, 'release_reason' => 'Payment received.'] + $release);
        $this->has($this->mail('Your Mecarvi order hold has been released'), ['We received your payment, and your order can now proceed.'], ['Restocked', 'back in stock', 'Updated estimated']);
    }

    public function test_intake_emails(): void
    {
        StorePickupLocation::create(['name' => 'Mecarvi Main', 'code' => 'MAIN', 'address' => '233 Stray Way Circle, McDonough, GA 30253', 'status' => true, 'is_pickup_enabled' => true]);
        $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $order = $this->order('processing');
        $intake = OrderIntake::create(['order_number' => $order->order_number, 'order_type' => 'Embroidery', 'order_date' => '2026-12-22', 'status' => 'Pending', 'drop_off' => [], 'pick_up' => [],
            'customer' => ['name' => 'Marcus Johnson', 'email' => 'buyer@example.test', 'phone' => '(212) 555-0148', 'customerNumber' => 'ME-1'],
            'items' => [['title' => 'T-shirt', 'brand' => 'Port & Company', 'color' => 'White', 'size' => 'XL', 'condition' => 'Good', 'notes' => '-', 'receivedQty' => 3, 'pickedUpQty' => 3, 'photos' => [$pixel]], ['title' => 'Gildan hoodie', 'brand' => 'Gildan', 'color' => 'Navy', 'size' => 'L', 'condition' => 'Fair', 'notes' => 'Minor cuff wear', 'receivedQty' => 3, 'pickedUpQty' => 1]]]);
        $intake->update(['drop_off' => ['customerSignature' => 'x', 'byCustomer' => 'Marcus Johnson', 'byStaff' => 'Anna Thomas', 'date' => '2027-01-04']]);
        $this->has($this->mail('Your Mecarvi item drop-off is confirmed'), ['Customer name Marcus Johnson', 'buyer@example.test', 'ME-1', '(212) 555-0148', 'Order date Dec 22, 2026', 'Jan 4, 2027 • 10:00 AM ET', 'Mecarvi Main 233 Stray Way Circle McDonough, GA 30253', 'Received by Anna Thomas', '6 total', 'Port & Company T-shirt White • XL', 'Good', 'None', 'Gildan hoodie Navy • L', 'Minor cuff wear', 'View order'], ['Gildan Gildan']);
        $intake->update(['pick_up' => ['customerSignature' => 'x', 'byCustomer' => 'Dana Johnson', 'byStaff' => 'Anna Thomas', 'date' => '2027-01-03']]);
        $this->has($this->mail('Your Mecarvi item pickup is confirmed'), ['Picked up on Jan 3, 2027', '4 of 6', 'Picked up by Dana Johnson', 'Released by Anna Thomas', '3 picked up', '1 picked up'], ['AM ET']);
        // A number that is not an order of this customer: no button.
        $other = $intake->replicate()->fill(['order_number' => 'WALK-IN-1', 'drop_off' => []]);
        $other->save();
        $other->update(['drop_off' => ['customerSignature' => 'x']]);
        $this->has($this->mail('Your Mecarvi item drop-off is confirmed'), ['WALK-IN-1'], ['View order']);
    }

    private function review(User $by, array $more = []): EcommerceReview
    {
        return EcommerceReview::create($more + ['user_id' => $by->id, 'customer_name' => $by->name, 'customer_email' => $by->email, 'product_id' => $this->product(), 'rating' => 4, 'comment' => 'Great quality.', 'status' => 'pending']);
    }

    private function product(string $sku = 'P'): int
    {
        return \App\Models\Product::firstOrCreate(['sku' => $sku], ['name' => 'Classic Polo', 'price' => 15, 'product_type' => 'physical'])->id;
    }

    public function test_review_email_points_and_coupon(): void
    {
        $order = $this->order('delivered');
        $order->items()->first()->update(['product_id' => $this->product(), 'product_options' => ['color' => 'Black', 'size' => 'L']]);
        $review = $this->review($this->customer, ['order_number' => $order->order_number]);
        $this->assertSame([], $this->subjects());
        $this->assertSame(0, EcommerceCoupon::count());
        $review->update(['status' => 'approved']);
        $points = (int) EcommerceLoyaltyTransaction::where('user_id', $this->customer->id)->sum('points');
        $coupon = EcommerceCoupon::sole();
        $this->assertMatchesRegularExpression('/^REV10-[A-Z2-9]{4}$/', $coupon->code);
        $this->assertSame(1, $coupon->usage_limit);
        $this->has($this->mail('Your Mecarvi review has been submitted'), ['Classic Polo Black • L', '4 out of 5', 'Submitted on Jan 4, 2027', 'Great quality.', '$10 OFF', $coupon->code, 'Valid until Feb 4, 2027', ...($points ? ["+{$points}"] : [])]);

        // Hidden and shown again, or a second review: no second coupon, no second email about the same review.
        $review->update(['status' => 'hidden']);
        $review->update(['status' => 'approved']);
        $this->assertCount(1, $this->subjects());
        $this->review($this->customer, ['product_id' => $this->product('P2')])->update(['status' => 'approved']);
        $this->assertSame(1, EcommerceCoupon::count());
        $this->has($this->mail('Your Mecarvi review has been submitted'), ['Classic Polo'], ['$10 OFF', 'REV10']);

        // Only for its owner, and not in public lists.
        $other = User::factory()->create(['email' => 'other@example.test']);
        $this->assertTrue($coupon->isUsableFor(50, ['user_id' => $this->customer->id]));
        $this->assertTrue($coupon->isUsableFor(50, ['customer_email' => 'BUYER@example.test']));
        $this->assertFalse($coupon->isUsableFor(50, ['user_id' => $other->id, 'customer_email' => 'buyer@example.test']));
        $this->assertFalse($coupon->isUsableFor(50, ['customer_email' => 'other@example.test']));
        $this->assertSame(10.0, $coupon->discountFor(50, ['user_id' => $this->customer->id]));
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->assertStringNotContainsString($coupon->code, $this->getJson('/api/ecommerce/coupons')->assertOk()->getContent());
        $this->getJson('/api/ecommerce/coupons/validate?subtotal=50&code=' . $coupon->code)->assertOk()->assertJsonPath('data.discount_amount', 10);
        $this->admin()->putJson("/api/ecommerce/admin/coupons/{$coupon->id}", ['code' => $coupon->code, 'title' => 'New title', 'discount_type' => 'fixed', 'discount_value' => 10, 'metadata' => ['apply_scope' => 'all_products']])->assertOk();
        $this->assertSame($this->customer->id, $coupon->fresh()->metadata['owner_user_id']);

        // A guest gets the thank-you without rewards.
        $this->review($other, ['user_id' => null, 'customer_name' => 'Dana Smith', 'customer_email' => 'dana@example.test'])->update(['status' => 'approved']);
        $this->has($this->mail('Your Mecarvi review has been submitted'), ['Hi Dana,', 'Thank you for sharing your feedback.'], ['rewards', 'loyalty points', 'OFF']);
        $this->assertSame(1, EcommerceCoupon::count());
    }

    public function test_business_accounts_get_their_own_version(): void
    {
        $this->customer->update(['role' => 'business', 'business_name' => 'Johnson LLC']);
        $order = $this->order('processing');
        $this->start($order);
        $this->mail('Verification required for your Mecarvi order');
        $this->review($this->customer)->update(['status' => 'approved']);
        $this->mail('Your Mecarvi review has been submitted');
        $this->assertSame(['business'], \App\Models\EmailNotificationLog::with('template')->where('recipient_type', 'customer')->get()->pluck('template.audience')->unique()->values()->all());
    }
}
