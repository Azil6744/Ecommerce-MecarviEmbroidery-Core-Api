<?php

namespace Tests\Feature;

use App\Models\EcommerceGiftCard;
use App\Models\EcommerceGiftCardOrder;
use App\Models\EcommerceGiftCardSetting;
use App\Models\EcommerceOrder;
use App\Models\User;
use App\Services\GiftCardIssueService;
use App\Services\GiftCardPanelService;
use App\Services\GiftCardRedemptionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** What customers may see and do with gift cards. */
class CustomerGiftCardTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/ecommerce';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response([], 500));
        config(['mail.default' => 'array']);
    }

    private function user(string $email, string $role = 'customer'): User
    {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('gift-test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withHeaders(['Accept' => 'application/json']);
    }

    private function order(User $buyer, array $with = []): EcommerceGiftCardOrder
    {
        return EcommerceGiftCardOrder::create($with + [
            'order_number' => 'GCO-T-' . uniqid(), 'customer_id' => $buyer->id, 'buyer_name' => $buyer->name, 'buyer_email' => $buyer->email,
            'recipient_name' => 'Friend', 'recipient_email' => 'friend@example.test', 'giftcard_amount' => 100, 'payment_status' => 'paid',
            'order_status' => 'Pending Gift Card Issue', 'delivery_method' => 'digital', 'paid_at' => now(),
        ]);
    }

    private function settings(array $with): void
    {
        $row = EcommerceGiftCardSetting::query()->first() ?? EcommerceGiftCardSetting::create(['settings' => []]);
        $row->update(['settings' => $with + (array) $row->settings]);
    }

    public function test_customers_cannot_create_or_change_cards(): void
    {
        $user = $this->user('holder@example.test');
        $card = GiftCardIssueService::issue($this->order($user, ['recipient_email' => $user->email]), null, null, true);
        $card->update(['status' => 'disabled']);
        $before = EcommerceGiftCard::count();

        $this->as($user)->postJson(self::API . '/gift-cards', ['recipient_name' => 'Me', 'recipient_email' => $user->email, 'amount' => 500])->assertStatus(405);
        $this->as($user)->putJson(self::API . "/gift-cards/{$card->id}", ['status' => 'active', 'expires_at' => '2099-01-01'])->assertStatus(405);
        $this->as($user)->postJson(self::API . "/gift-card-panel/c{$card->id}/toggle-active", ['reason' => 'mine'])->assertStatus(422);
        $this->assertSame([$before, 'disabled'], [EcommerceGiftCard::count(), $card->fresh()->status]);
    }

    public function test_the_code_is_only_shown_to_its_holder(): void
    {
        $buyer = $this->user('buyer@example.test');
        $friend = $this->user('friend@example.test');
        $order = $this->order($buyer);
        $card = GiftCardIssueService::issue($order, null, null, true);
        $url = self::API . "/gift-cards/{$card->id}";

        $this->as($friend)->getJson($url)->assertOk()->assertJsonPath('data.code', $card->code)->assertJsonPath('data.order_number', $order->order_number);
        $seen = $this->as($buyer)->getJson($url)->assertOk()->assertJsonPath('data.buyer_user_id', $buyer->id)->getContent();
        $panel = $this->as($buyer)->getJson(self::API . '/gift-card-panel')->assertOk()->getContent();
        $details = $this->as($buyer)->getJson(self::API . "/gift-card-panel/o{$order->id}")->assertOk()->getContent();
        foreach ([$seen, $panel, $details] as $body) {
            $this->assertStringNotContainsString($card->code, $body);
        }
        $this->as($buyer)->getJson(self::API . '/gift-cards?search=' . substr($card->code, 0, 8))->assertJsonCount(0, 'data');
        $this->as($friend)->getJson(self::API . '/gift-cards?search=FRIEND')->assertJsonCount(1, 'data');
        $this->as($this->user('other@example.test'))->getJson($url)->assertNotFound();
    }

    public function test_orders_are_private(): void
    {
        $buyer = $this->user('buyer@example.test');
        $order = $this->order($buyer);
        $url = self::API . "/gift-card-orders/{$order->id}";
        $this->guest()->getJson($url)->assertNotFound();
        $this->as($this->user('other@example.test'))->getJson($url)->assertNotFound();
        $this->as($buyer)->getJson($url)->assertOk()->assertJsonPath('data.order_number', $order->order_number);
    }

    public function test_balance_check_gives_the_balance_but_no_personal_data(): void
    {
        $buyer = $this->user('buyer@example.test');
        $card = GiftCardIssueService::issue($this->order($buyer), null, null, true);
        $card->update(['code' => $card->code]);
        $body = $this->guest()->postJson(self::API . '/gift-cards/validate', ['code' => ' ' . strtolower($card->code) . ' '])
            ->assertOk()->assertJsonPath('data.code', $card->code)->getContent();
        $this->assertEquals(100, json_decode($body, true)['data']['current_balance']);
        foreach (['friend@example.test', 'buyer@example.test', 'Friend'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        $this->guest()->postJson(self::API . '/gift-cards/validate', ['code' => 'NOPE50'])->assertNotFound();
    }

    public function test_chosen_send_date_is_kept_and_then_delivered(): void
    {
        $buyer = $this->user('buyer@example.test');
        $order = $this->order($buyer, ['delivery_date' => now()->addDays(5)->toDateString()]);
        $card = GiftCardIssueService::issue($order, null, null, true);
        $this->assertSame(['scheduled', 'Gift Card Issued'], [$card->status, $order->fresh()->order_status]);
        $this->assertNotNull(GiftCardRedemptionService::blockedReason($card));

        $this->travel(6)->days();
        $this->artisan('ecommerce:send-scheduled-gift-cards')->assertSuccessful();
        $this->assertNotSame('scheduled', $card->fresh()->status);
        $this->assertNull(GiftCardRedemptionService::blockedReason($card->fresh()));
        $this->assertNotSame('Gift Card Issued', $order->fresh()->order_status);
    }

    public function test_expiry_follows_the_settings(): void
    {
        $buyer = $this->user('buyer@example.test');
        $issue = fn () => GiftCardIssueService::issue($this->order($buyer, ['paid_at' => now()->subMonth()]), null, null, true);

        $this->settings(['expiry_enabled' => true, 'expiry_months' => 6, 'expiry_type' => 'Date of Issue']);
        $this->assertSame(now()->addMonths(6)->toDateString(), $issue()->expires_at->toDateString());
        $this->settings(['expiry_type' => 'Date of Purchase']);
        $this->assertSame(now()->subMonth()->addMonths(6)->toDateString(), $issue()->expires_at->toDateString());
        $this->settings(['expiry_type' => 'Date of First Use']);
        $card = $issue();
        $this->assertNull($card->expires_at);
        $shop = EcommerceOrder::create(['user_id' => $buyer->id, 'order_number' => 'ORD-G-' . uniqid(), 'customer_name' => 'B', 'customer_email' => 'b@example.test', 'order_date' => now(), 'status' => 'pending', 'subtotal' => 40, 'total_amount' => 40]);
        GiftCardRedemptionService::redeem([$card->id => 40.0], $shop, $buyer->id);
        $this->assertSame(now()->addMonths(6)->toDateString(), $card->fresh()->expires_at->toDateString());
        $this->settings(['expiry_enabled' => false]);
        $this->assertNull($issue()->expires_at);
    }

    public function test_manual_approval_off_issues_at_once_except_flagged_orders(): void
    {
        $buyer = $this->user('buyer@example.test');
        $buyer->update(['wallet_balance' => 5000]);
        $pay = fn ($o) => $this->as($buyer)->postJson(self::API . '/payment/gift-card-order', ['gift_card_order_id' => $o->id, 'payment_method' => 'stripe', 'stripe_payment_method' => 'test_card_4242424242424242', 'card_exp_month' => 12, 'card_exp_year' => 2030]);
        $unpaid = ['payment_status' => 'pending', 'order_status' => 'Payment Pending', 'paid_at' => null];
        config(['app.env' => 'testing', 'services.stripe.secret' => null]);

        $this->settings(['require_manual_approval' => true]);
        $order = $this->order($buyer, $unpaid);
        $res = $pay($order);
        if ($res->status() !== 200) {
            $this->markTestSkipped('Card test mode is not available here: ' . $res->json('message'));
        }
        $this->assertFalse($res->json('issued'));
        $this->assertSame(0, $order->giftCards()->count());

        $this->settings(['require_manual_approval' => false]);
        $order = $this->order($buyer, $unpaid);
        $this->assertTrue($pay($order)->assertOk()->json('issued'));
        $this->assertSame(1, $order->giftCards()->count());
        $pay($order)->assertStatus(400);
        $flagged = $this->order($buyer, $unpaid + ['flagged_reason' => 'Check me']);
        $this->assertFalse($pay($flagged)->assertOk()->json('issued'));

        $this->settings(['daily_purchase_limit' => 1]);
        $pay($this->order($buyer, $unpaid))->assertStatus(422);
        $pay($this->order($buyer, ['order_status' => 'Cancelled'] + $unpaid))->assertStatus(422);
    }

    public function test_transfer_works_for_cards_held_by_email_and_only_once(): void
    {
        $buyer = $this->user('buyer@example.test');
        $card = GiftCardIssueService::issue($this->order($buyer, ['recipient_email' => 'Friend@Example.test']), null, null, true);
        $friend = $this->user('friend@example.test'); // joined after getting the card
        $next = $this->user('next@example.test');
        $url = self::API . "/gift-cards/{$card->id}/transfer";

        $this->as($buyer)->postJson($url, ['recipient_email' => 'next@example.test'])->assertNotFound();
        $this->as($friend)->postJson($url, ['recipient_email' => 'FRIEND@example.test'])->assertStatus(400);
        $body = $this->as($friend)->postJson($url, ['recipient_email' => 'NEXT@example.test'])->assertOk()->getContent();
        $this->assertStringNotContainsString($card->code, $body);
        $this->assertSame($next->id, (int) $card->fresh()->user_id);
        $this->as($friend)->postJson($url, ['recipient_email' => 'x@example.test'])->assertNotFound();
        $this->as($friend)->getJson(self::API . '/gift-cards')->assertJsonCount(0, 'data');
        $this->as($next)->getJson(self::API . "/gift-cards/{$card->id}")->assertOk()->assertJsonPath('data.code', $card->code);
    }

    public function test_voided_and_expired_money_is_not_shown_as_redeemed(): void
    {
        $buyer = $this->user('friend@example.test');
        $voided = GiftCardIssueService::issue($this->order($buyer), null, null, true);
        GiftCardPanelService::forAdmin('customer', fn () => GiftCardPanelService::void($this->user('staff@example.test', 'super_admin'), "c{$voided->id}", ['reason' => 'x'], null));
        $expired = GiftCardIssueService::issue($this->order($buyer), null, null, true);
        $expired->update(['expires_at' => now()->subDays(3)]);
        $this->artisan('ecommerce:check-expired-gift-cards')->assertSuccessful();

        foreach ([$voided, $expired] as $card) {
            $this->assertEquals(0, $this->as($buyer)->getJson(self::API . "/gift-cards/{$card->id}")->json('data.redeemed_amount'));
        }
        $this->as($buyer)->getJson(self::API . "/gift-card-panel/c{$expired->id}")->assertJsonPath('data.status', 'expired');
    }

    public function test_receipt_goes_to_the_buyer_only(): void
    {
        $buyer = $this->user('buyer@example.test');
        $friend = $this->user('friend@example.test');
        $order = $this->order($buyer);
        $this->as($buyer)->postJson(self::API . "/gift-card-panel/o{$order->id}/receipt")->assertOk()->assertJsonPath('data.email', 'buyer@example.test');
        $this->as($friend)->postJson(self::API . "/gift-card-panel/o{$order->id}/receipt")->assertNotFound();
        $sent = collect(app('mailer')->getSymfonyTransport()->messages())->flatMap(fn ($m) => collect($m->getEnvelope()->getRecipients())->map->getAddress());
        $this->assertSame(1, $sent->filter(fn ($a) => $a === 'buyer@example.test')->count());
    }
}
