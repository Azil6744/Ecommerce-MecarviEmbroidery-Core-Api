<?php

namespace Tests\Feature;

use App\Models\EcommerceAddress;
use App\Models\EcommerceMembership;
use App\Models\EcommercePaymentMethod;
use App\Models\EmailNotificationLog;
use App\Models\EmailTemplate;
use App\Models\SalesDocument;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\MembershipNotifier;
use App\Support\EmailDesigns;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmailDesignsTest extends TestCase
{
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! str_ends_with((string) config('database.connections.' . config('database.default') . '.database'), '_testing')) {
            $this->markTestSkipped('Runs only on a testing database.');
        }
        config(['mail.default' => 'array']);
        \App\Support\CustomerEmailTriggers::$enabled = true; // switched off in other tests
        app(EmailNotificationService::class)->ensureDefaultTemplates();
    }

    protected function tearDown(): void
    {
        \App\Support\CustomerEmailTriggers::$enabled = false;
        foreach (array_reverse($this->made) as $model) {
            $model::withoutEvents(fn () => $model->delete());
        }
        parent::tearDown();
    }

    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(function ($m) {
            $email = $m->getOriginalMessage();
            $html = $email->getHtmlBody();
            return ['to' => $email->getTo()[0]->getAddress(), 'subject' => $email->getSubject(), 'html' => $html,
                'text' => preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace(['/<style.*?<\/style>/s', '/<(br|\/td|\/tr|\/div|\/p|\/h1)[^>]*>/'], [' ', ' '], $html)))), 'email' => $email];
        })->all();
    }

    private function last(): array
    {
        $all = $this->sent();
        $this->assertNotEmpty($all, 'No email was sent.');

        return end($all);
    }

    private function user(array $more = []): User
    {
        $user = User::create($more + ['name' => 'Marcus Thomas', 'email' => 'design-' . Str::random(8) . '@example.test', 'password' => 'Secret-123456']);
        $this->made[] = $user;

        return $user;
    }

    public function test_every_design_is_sent_for_both_audiences_without_open_variables(): void
    {
        $this->assertCount(150, EmailDesigns::all());
        $service = app(EmailNotificationService::class);
        foreach (array_keys(EmailDesigns::all()) as $event) {
            foreach (['customer', 'business'] as $audience) {
                $log = $service->sendTest('test@example.test', ['event_key' => $event, 'audience' => $audience]);
                $this->assertSame('sent', $log->status, $event . ': ' . $log->error_message);
                $this->made[] = $log;
                $mail = $this->last();
                $this->assertStringNotContainsString('{{', $mail['html'], $event);
                $this->assertDoesNotMatchRegularExpression('/Example [a-z]/', $mail['text'], $event);
                $this->assertStringContainsString($audience === 'business' ? 'Hi Thomas Creative LLC,' : 'Hi Marcus,', $mail['text'], $event);
                // Emails whose button already opens support only name the company below.
                $footer = trim(strtok(preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', EmailDesigns::content($event, $audience)['footer_text']), "\n"));
                $this->assertStringContainsString($footer, $mail['text'], $event);
                $this->assertStringContainsString('cid:', $mail['html'], $event);
                $this->assertGreaterThan(0, count($mail['email']->getAttachments()), $event);
                foreach ($mail['email']->getAttachments() as $picture) {
                    $this->assertStringEndsWith('.png', (string) $picture->getFilename(), $event);
                }
                $plain = preg_replace('/ \(https?:[^)]*\)/', '', (string) $mail['email']->getTextBody()); // link addresses stand behind their text
                $this->assertStringContainsString($footer, $plain, $event);
                $this->assertDoesNotMatchRegularExpression('/<\w|\{\{/', $plain, $event);
            }
        }
    }

    public function test_admin_edits_are_used_and_restore_brings_the_start_back(): void
    {
        $admin = $this->user(['role' => 'super_admin']);
        $template = EmailTemplate::where('event_key', 'invoice_overdue')->where('audience', 'customer')->first();
        $before = $template->getAttributes();
        $controller = app(\App\Http\Controllers\Api\Admin\EmailNotificationController::class);
        $save = fn (array $v) => $controller->updateTemplate(tap(\Illuminate\Http\Request::create('/', 'PUT', $v), fn ($r) => $r->setUserResolver(fn () => $admin)), $template->fresh());

        $body = str_replace(['Hi {{first_name}},', 'Outstanding balance: {{outstanding_balance}} {{currency}}', 'Late fees may apply'], ['Dear {{customer_name}},', 'You still owe: {{outstanding_balance}} {{currency}}', 'Extra fees may apply'], $template->body_text) . "\n\nA new line from the admin.";
        $this->assertSame(200, $save(['subject' => 'Pay {{document_number}} now', 'heading' => 'My heading', 'body_text' => $body, 'button_text' => 'Open it', 'footer_text' => 'My footer'])->status());
        app(EmailNotificationService::class)->sendTest('test@example.test', ['event_key' => 'invoice_overdue']);
        $mail = $this->last();
        $this->assertSame('Pay INV-2026-00846 now', $mail['subject']);
        foreach (['My heading', 'Dear Marcus Thomas,', 'You still owe', '$535.00', 'Extra fees may apply', 'A new line from the admin.', 'Open it', 'My footer', '5 days overdue'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }
        $this->assertStringNotContainsString('Need assistance', $mail['text']);

        $controller->restoreTemplate($template->fresh());
        $fresh = $template->fresh();
        foreach (['subject', 'heading', 'body_text', 'button_text', 'button_url', 'footer_text'] as $field) {
            $this->assertSame(EmailDesigns::content('invoice_overdue', 'customer')[$field], $fresh->{$field}, $field);
        }
        $fresh->update(['logo_position' => 'hidden']);
        app(EmailNotificationService::class)->sendTest('test@example.test', ['event_key' => 'invoice_overdue']);
        $this->assertStringNotContainsString('alt="Mecarvi Embroidery"', $this->last()['html']);
        EmailTemplate::where('id', $template->id)->update(array_diff_key($before, ['id' => 1]));
    }

    public function test_invoice_emails_show_the_real_invoice(): void
    {
        $user = $this->user();
        $step = fn (array $details, string $action, ?string $note = null) => SalesDocument::withActivity($details, $action, $action, $note, $user);
        $doc = new SalesDocument([
            'type' => 'invoice', 'number' => 'INV-T' . random_int(1000, 9999), 'status' => 'unpaid', 'user_id' => $user->id, 'currency' => 'USD', 'total' => 107,
            'customer' => ['customer_name' => 'Marcus Thomas', 'email' => $user->email, 'account_number' => 'ME-26000001'],
            'items' => [['name' => 'Polo shirt', 'qty' => 5, 'unit_price' => 20, 'line_total' => 100]],
            'totals' => ['subtotal' => 100, 'shipping' => 0, 'extra_charges' => 0, 'discount' => 0, 'tax' => 7, 'total' => 107],
            'details' => $step(['invoice_date' => '2026-12-20', 'valid_until' => '2027-01-06', 'payment_terms' => 'Net 14'], 'created'),
        ]);
        $doc->save();
        $this->made[] = $doc;
        $mail = $this->last();
        $this->assertSame('Your Mecarvi invoice is ready', $mail['subject']);
        foreach (['Hi Marcus,', 'Amount due', '$107.00', 'Due Jan 6, 2027', 'Polo shirt', $doc->number, 'ME-26000001', 'Net 14', 'Subtotal $100.00', 'Tax $7.00', 'Bill to Marcus Thomas'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }
        $this->assertStringNotContainsString('Discount', $mail['text']);
        $this->assertStringContainsString('?download=1', $mail['html']);

        $doc->update(['total' => 128.4, 'items' => [['name' => 'Polo shirt', 'qty' => 6, 'unit_price' => 20, 'line_total' => 120]], 'totals' => ['subtotal' => 120, 'tax' => 8.4, 'total' => 128.4], 'details' => $step($doc->details, 'edited')]);
        $mail = $this->last();
        $this->assertSame('Your revised Mecarvi invoice is ready', $mail['subject']);
        foreach (['Polo shirt quantity 5 6', 'Subtotal $100.00 $120.00', 'Invoice total $107.00 $128.40'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }

        $doc->update(['status' => 'paid', 'details' => $step(['payment' => ['paid_date' => '2026-12-22', 'method' => 'Bank Transfer', 'reference' => 'BT-77']] + $doc->details, 'status_paid')]);
        $mail = $this->last();
        foreach (['Payment successful', 'Paid in full', 'Bank Transfer', 'BT-77', 'Dec 22, 2026', 'Outstanding balance $0.00'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }

        $details = $doc->details;
        unset($details['payment']);
        $doc->update(['status' => 'unpaid', 'details' => $step($details, 'status_unpaid', 'Bank returned it')]);
        $mail = $this->last();
        $this->assertSame('Your Mecarvi invoice payment has been reversed', $mail['subject']);
        foreach (['BT-77', 'Dec 22, 2026', 'Bank returned it', 'Full payment reversed'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }

        $doc->update(['status' => 'cancelled', 'details' => $step(['cancelled' => ['reason' => 'Issued in error']] + $doc->details, 'status_cancelled')]);
        $mail = $this->last();
        foreach (['VOIDED', 'Issued in error', '$128.40 USD'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }
    }

    public function test_address_and_card_emails_show_old_and_new_values(): void
    {
        $user = $this->user();
        $this->actingAs($user);
        $base = ['user_id' => $user->id, 'type' => 'shipping', 'first_name' => 'Marcus', 'last_name' => 'Thomas', 'country' => 'United States', 'state' => 'GA', 'city' => 'Atlanta', 'postal_code' => '30303', 'address_line_1' => '100 Sample Avenue'];
        $address = EcommerceAddress::create($base);
        $this->made[] = $address;
        $this->assertStringContainsString('100 Sample Avenue Atlanta, GA 30303 United States', $this->last()['text']);
        $address->update(['address_line_1' => '200 Example Drive', 'postal_code' => '30318']);
        $mail = $this->last();
        $this->assertSame('Your Mecarvi address has been updated', $mail['subject']);
        $this->assertStringContainsString('Previous address 100 Sample Avenue Atlanta, GA 30303', $mail['text']);
        $this->assertStringContainsString('200 Example Drive Atlanta, GA 30318', $mail['text']);

        $card = EcommercePaymentMethod::create(['user_id' => $user->id, 'provider' => 'stripe', 'provider_payment_method_id' => 'pm_' . Str::random(8), 'brand' => 'visa', 'last4' => '0186', 'exp_month' => 8, 'exp_year' => 2027]);
        $this->made[] = $card;
        $this->assertStringContainsString('Visa ending in 0186', $this->last()['text']);
        $this->assertStringContainsString('08/2027', $this->last()['text']);
        $card->update(['exp_year' => 2029]);
        $this->assertStringContainsString('Expiration date 08/2027 08/2029', $this->last()['text']);
    }

    public function test_account_emails(): void
    {
        $user = $this->user();
        \App\Services\AccountEmails::send('account_password_changed', $user);
        $this->assertSame('Your Mecarvi password has been changed', $this->last()['subject']);
        $this->assertStringNotContainsString('reset', strtolower($this->last()['text']));

        config(['services.internal_notifications.secret' => 'test-secret']);
        $post = fn (string $event, array $data) => $this->postJson('/api/v1/internal/notifications/account-email', ['event' => $event, 'email' => $user->email, 'name' => $user->name, 'audience' => 'customer', 'ip' => '192.0.2.42', 'data' => $data,
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'], ['X-Internal-Notification-Secret' => 'test-secret'])->assertOk()->assertJson(['sent' => true]);
        $post('account_locked', ['failed_attempts' => '3', 'locked_for' => '5 minutes']);
        foreach (['3', 'Try again in 5 minutes', 'Android phone', 'Chrome', '192.0.2.42'] as $text) {
            $this->assertStringContainsString($text, $this->last()['text']);
        }
        $post('account_password_reset_requested', ['reset_url' => 'https://example.test/reset?token=abc', 'expires_in' => '60 minutes']);
        $this->assertStringContainsString('https://example.test/reset?token=abc', $this->last()['html']);
        $this->assertStringNotContainsString('token=abc', json_encode(EmailNotificationLog::latest('id')->first()->payload));
        $post('account_email_otp', ['verification_code' => '482916', 'expires_in' => '10 minutes']);
        $this->assertStringContainsString('4 8 2 9 1 6', $this->last()['text']);
        $post('account_phone_updated', ['old_phone' => 'None', 'new_phone' => '+1 (404) 555-0186']);
        $this->assertStringContainsString('+1 (404) 555-0186', $this->last()['text']);
    }

    public function test_membership_emails_use_the_members_own_membership(): void
    {
        $user = $this->user();
        $m = EcommerceMembership::create(['user_id' => $user->id, 'plan_name' => 'Platinum One', 'status' => 'Active', 'price' => 19.99, 'billing_cycle' => 'Monthly', 'next_billing_date' => '2027-01-21']);
        $this->made[] = $m;
        MembershipNotifier::notify($user, 'upgrade', ['from_plan' => 'Gold', 'to_plan' => 'Platinum One', 'amount' => 10]);
        foreach (['Previous plan Gold', 'New plan Platinum One', 'MEM-', 'Next renewal Jan 21, 2027', 'Monthly', '$10.00', '$19.99'] as $text) {
            $this->assertStringContainsString($text, $this->last()['text']);
        }
        MembershipNotifier::notify($user, 'refund', ['plan_name' => 'Platinum One', 'amount' => 5, 'refund_method' => 'wallet', 'refund_reference' => 'REF-9']);
        foreach (['Mecarvi Vault wallet', 'REF-9', '$5.00'] as $text) {
            $this->assertStringContainsString($text, $this->last()['text']);
        }
        $this->assertStringNotContainsString('original payment method', $this->last()['text']);
        MembershipNotifier::notify($user, 'reactivate', ['plan_name' => 'Platinum One', 'previous_status' => 'canceled']);
        $this->assertStringContainsString('Previous status Cancelled', $this->last()['text']);
        MembershipNotifier::notify($user, 'expiring_soon', ['plan_name' => 'Platinum One', 'date' => now('America/New_York')->addDays(7)->toDateString()]);
        $this->assertStringContainsString('7 days', $this->last()['text']);
    }

    public function test_question_and_credit_memo_emails(): void
    {
        $user = $this->user();
        $product = \App\Models\Product::create(['name' => 'Classic Structured Cap', 'sku' => 'T-' . Str::random(8), 'price' => 10, 'stock_quantity' => 1, 'attributes' => [['name' => 'Brand', 'value' => 'Mecarvi Basics']]]);
        $this->made[] = $product;
        $question = \App\Models\EcommerceProductQuestion::create(['product_id' => $product->id, 'user_id' => $user->id, 'customer_name' => 'Marcus Thomas', 'customer_email' => $user->email, 'question' => 'Can I add a logo?', 'moderation_status' => 'approved']);
        $this->made[] = $question;
        $reply = fn (array $v) => $this->made[] = \App\Models\EcommerceProductQuestionReply::create($v + ['product_question_id' => $question->id, 'moderation_status' => 'approved']);
        $reply(['role' => 'admin', 'name' => 'Admin', 'content' => '<p>Yes &amp; it looks great.</p>']);
        $mail = $this->last();
        foreach (['New response to your question', 'Classic Structured Cap', 'Mecarvi Basics', 'Can I add a logo?', 'Mecarvi Embroidery Staff', 'Yes & it looks great.'] as $text) {
            $this->assertStringContainsString($text, $mail['text']);
        }
        $reply(['role' => 'customer', 'name' => 'Jordan Lee', 'content' => 'Works well.']);
        $this->assertStringContainsString('Jordan L. Customer', $this->last()['text']);

        $doc = new SalesDocument(['type' => 'credit_memo', 'number' => 'CM-T' . random_int(1000, 9999), 'status' => 'issued', 'user_id' => $user->id, 'currency' => 'USD', 'total' => 50,
            'customer' => ['customer_name' => 'Marcus Thomas', 'email' => $user->email], 'items' => [], 'totals' => ['total' => 50],
            'details' => SalesDocument::withActivity(['reason' => 'Billing correction', 'invoice_number' => 'INV-1', 'credit_date' => '2026-12-20', 'description' => 'Overbilled'], 'created', 'created', null, $user)]);
        $doc->save();
        $this->made[] = $doc;
        foreach (['Credit amount $50.00 USD', 'INV-1', 'Billing correction', 'Overbilled'] as $text) {
            $this->assertStringContainsString($text, $this->last()['text']);
        }
        $doc->update(['status' => 'partially_used', 'details' => SalesDocument::withActivity(['usage' => [['amount' => 20, 'date' => '2026-12-22', 'reference' => 'INV-9']]] + $doc->details, 'credit_applied', 'x', null, $user)]);
        foreach (['Credit applied $20.00 USD', 'INV-9', 'Remaining credit memo balance $30.00'] as $text) {
            $this->assertStringContainsString($text, $this->last()['text']);
        }
    }

    public function test_deposit_comes_from_the_payment_terms(): void
    {
        $data = fn (string $terms) => \App\Support\CustomerEmailTriggers::documentData((new SalesDocument)->forceFill(['id' => 1, 'type' => 'estimate', 'number' => 'EST-T1', 'status' => 'pending', 'currency' => 'USD', 'total' => 485,
            'customer' => [], 'items' => [], 'totals' => [], 'details' => ['payment_terms' => $terms]]));
        $this->assertSame(['$242.50', '$242.50'], [$data('50% Deposit')['deposit_amount'], $data('50% Deposit')['remaining_after_deposit']]);
        foreach (['Net 30 Days', '2/10 Net 30', '2% discount in 10 days', 'Due on Receipt'] as $terms) {
            $this->assertNull($data($terms)['deposit_amount'], $terms);
        }
    }

    public function test_download_button_downloads_the_pdf(): void
    {
        $links = 0;
        foreach (['invoice_issued', 'invoice_revised', 'invoice_payment_received', 'estimate_issued', 'credit_memo_issued'] as $event) {
            $this->made[] = app(EmailNotificationService::class)->sendTest('test@example.test', ['event_key' => $event]);
            preg_match('/href="([^"]*documents[^"]*download=1)"/', $this->last()['html'], $m);
            $this->assertNotEmpty($m, $event);
            $response = $this->get(parse_url($m[1], PHP_URL_PATH) . '?download=1')->assertOk();
            $this->assertStringStartsWith('attachment; filename="', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringStartsWith('%PDF', $response->getContent());
            $links++;
        }
        $this->assertSame(5, $links);
        $this->get('/api/v1/public/documents/sample/1/' . str_repeat('a', 40))->assertNotFound();
    }
}
