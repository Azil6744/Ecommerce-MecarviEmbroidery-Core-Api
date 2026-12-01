<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** With APP_ENV=local, only requests from this computer get the stand-in admin sign-in. */
class LocalDevelopmentShortcutTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://localhost/api/v1/variable-settings/999999';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 401)]);
        User::factory()->create(['role' => 'admin']);
        config(['app.url' => 'http://127.0.0.1:8000']);
    }

    private function asLocal(): void
    {
        config(['app.env' => 'local']);
        $this->app['env'] = 'local';
    }

    private function hit(array $server = [], string $url = self::URL): int
    {
        return $this->call('PUT', $url, [], [], [], $server + ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'application/json'])->status();
    }

    public function test_this_computer_still_gets_the_shortcut(): void
    {
        $this->asLocal();
        // 404 = signed in as admin, record not found.
        $this->assertSame(404, $this->hit());
        $this->assertSame(404, $this->hit(['REMOTE_ADDR' => '::1']));
        $this->assertSame(404, $this->hit(['HTTP_ORIGIN' => 'http://localhost:3000', 'HTTP_REFERER' => 'http://localhost:3000/admin?a=1,2']));
        // The storefront's dev proxy.
        $this->assertSame(404, $this->hit(['HTTP_X_FORWARDED_FOR' => '::ffff:127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'localhost:3000']));
        $this->assertSame(404, $this->hit(['HTTP_AUTHORIZATION' => 'Bearer stale']));
    }

    public function test_anyone_else_is_refused(): void
    {
        $this->asLocal();
        $cases = [
            'other computer' => ['REMOTE_ADDR' => '203.0.113.9'],
            'same network' => ['REMOTE_ADDR' => '192.168.1.20'],
            'fakes its address' => ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'localhost'],
            'through a proxy' => ['HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
            'proxy appends to a fake address' => ['HTTP_X_FORWARDED_FOR' => '127.0.0.1, 203.0.113.9'],
            'cloudflare' => ['HTTP_CF_CONNECTING_IP' => '203.0.113.9'],
            'tunnel' => ['HTTP_X_FORWARDED_HOST' => 'abc.example.test'],
            'another website' => ['HTTP_ORIGIN' => 'https://evil.example.test'],
            'no address' => ['REMOTE_ADDR' => ''],
            'bad token' => ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => 'Bearer nope'],
        ];
        foreach ($cases as $name => $server) {
            $this->assertSame(401, $this->hit($server), $name);
        }
        $this->assertSame(401, $this->hit([], 'http://api.example.test/api/v1/variable-settings/999999'), 'public host');
        config(['app.url' => 'https://api.example.test']);
        $this->assertSame(401, $this->hit(), 'public APP_URL');
    }

    public function test_central_failure_does_not_open_it(): void
    {
        $this->asLocal();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new \RuntimeException('down'));
        $this->assertSame(401, $this->hit(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => 'Bearer x']));
    }

    public function test_the_pin_is_only_skipped_on_this_computer(): void
    {
        $this->asLocal();
        $run = function (array $server, array $body = []): int {
            $request = \Illuminate\Http\Request::create('http://localhost/api/v1/x', 'POST', $body, [], [], $server + ['REMOTE_ADDR' => '127.0.0.1']);

            return (new \App\Http\Middleware\EnsurePinAuthorization())->handle($request, fn () => response('ok'))->getStatusCode();
        };
        $this->assertSame(200, $run([]));
        $this->assertSame(403, $run(['REMOTE_ADDR' => '203.0.113.9']));
        $this->assertSame(403, $run(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1']));
        $this->assertSame(403, $run(['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));
        $this->assertSame(403, $run([], ['pin_authorization_token' => 'made.up']));

        config(['app.env' => 'production']);
        $this->app['env'] = 'production';
        $this->assertSame(403, $run([]));
    }

    public function test_unsigned_stripe_messages_are_only_accepted_on_this_computer(): void
    {
        $this->asLocal();
        config(['services.stripe.webhook_secret' => null]);
        $event = json_encode(['id' => 'evt_lock', 'type' => 'some.unused.event']);
        $send = fn (array $server) => $this->call('POST', 'http://localhost/api/ecommerce/webhooks/stripe', [], [], [], $server + ['REMOTE_ADDR' => '127.0.0.1', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $event)->status();

        $this->assertSame(400, $send(['REMOTE_ADDR' => '203.0.113.9']));
        $this->assertSame(400, $send(['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));
        $this->assertDatabaseMissing('stripe_webhook_events', ['event_id' => 'evt_lock']);
        $this->assertSame(200, $send([]));

        // With a secret set, even this computer must sign.
        config(['services.stripe.webhook_secret' => 'whsec_test']);
        $this->assertSame(400, $send([]));
    }

    public function test_never_outside_local_mode(): void
    {
        $this->assertSame(401, $this->hit());
    }
}
