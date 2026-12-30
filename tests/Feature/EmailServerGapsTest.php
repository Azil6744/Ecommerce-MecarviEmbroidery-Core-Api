<?php

namespace Tests\Feature;

use App\Models\EmailTemplate;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What went wrong on the server: the first text of a template was kept, and pictures were not uploaded. */
class EmailServerGapsTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'migrations/2026_12_29_100000_oldest_order_and_gift_card_email_texts.php';

    public function test_the_first_texts_are_replaced_and_edited_texts_stay(): void
    {
        app(EmailNotificationService::class)->ensureDefaultTemplates();
        $migration = require database_path(self::FILE);
        $first = (new \ReflectionClass($migration))->getConstant('FIRST');
        $row = fn (string $key) => EmailTemplate::where('event_key', $key)->where('audience', 'customer')->firstOrFail();
        foreach ($first as $key => [$subject, $body]) {
            $row($key)->update(['subject' => $subject, 'body_text' => $body, 'heading' => 'Old heading']);
        }
        $migration->up();
        foreach (array_keys($first) as $key) {
            $new = EmailNotificationService::defaultContent($key, 'customer');
            $this->assertSame([$new['subject'], $new['heading'], $new['body_text']], [$row($key)->subject, $row($key)->heading, $row($key)->body_text]);
        }

        [$subject, $body] = $first['order_shipped'];
        $row('order_shipped')->update(['subject' => $subject, 'body_text' => $body . ' Our own words.']);
        $migration->up();
        $this->assertStringContainsString('Our own words.', $row('order_shipped')->body_text);
    }

    public function test_a_missing_picture_never_shows_as_a_broken_box(): void
    {
        $service = app(EmailNotificationService::class);
        $service->ensureDefaultTemplates();
        config(['mail.default' => 'array']);
        $real = public_path();
        try {
            $this->app->usePublicPath(sys_get_temp_dir() . '/no-email-pictures');
            foreach (array_keys(\App\Support\EmailDesigns::all()) as $key) {
                $html = (new \ReflectionMethod($service, 'renderHtml'))->invoke($service, EmailNotificationService::template($key, 'customer'), ['customer_name' => 'Marcus', 'order_number' => 'ORD-1']);
                $this->assertStringNotContainsString('missing-picture', $html, $key);
                $this->assertDoesNotMatchRegularExpression('#<img[^>]+images/email/#', $html, $key);
                $this->assertStringContainsString('Mecarvi Embroidery</span>', $html, $key);
            }
            $this->artisan('emails:check')->assertFailed();
        } finally {
            $this->app->usePublicPath($real);
        }
        $this->artisan('emails:check')->assertSuccessful();
    }
}
