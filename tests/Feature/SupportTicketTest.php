<?php

namespace Tests\Feature;

use App\Models\EcommerceOrder;
use App\Models\EcommerceTicket;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupportTicketTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/ecommerce';

    protected function setUp(): void
    {
        parent::setUp();
        // The central sign-in service is not part of these tests: local tokens are used.
        Http::fake(fn () => Http::response([], 500));
        Storage::fake('public');
    }

    private function customer(string $email = 'owner@example.test'): User
    {
        return User::factory()->create(['email' => $email, 'role' => 'customer']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'name' => 'Staff Person', 'email' => 'staff@example.test']);
        $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']));

        return $admin;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $token = $user->createToken('ticket-test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Central-Auth-Token' => $token, 'Accept' => 'application/json']);
    }

    private function ticket(User $user, array $with = []): EcommerceTicket
    {
        return EcommerceTicket::create($with + [
            'ticket_number' => 'SUP-TEST-' . strtoupper(uniqid()), 'user_id' => $user->id, 'customer_name' => $user->name,
            'contact_email' => $user->email, 'subject' => 'Late Parcel', 'message' => 'Where is it?', 'status' => 'open', 'priority' => 'normal',
        ]);
    }

    public function test_customer_creates_a_ticket_with_files_and_own_order(): void
    {
        $user = $this->customer();
        $order = EcommerceOrder::create(['user_id' => $user->id, 'order_number' => 'ORD-T-' . uniqid(), 'order_date' => now(), 'status' => 'pending', 'subtotal' => 1, 'total_amount' => 1, 'customer_name' => 'Owner', 'customer_email' => 'owner@example.test']);
        $body = ['subject' => 'Help', 'message' => 'Hi', 'category' => 'technical', 'priority' => 'Normal', 'is_urgent' => '1', 'customer_name' => '', 'order_number' => $order->order_number,
            'attachments' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')]];
        $res = $this->as($user)->post(self::API . '/tickets', $body)->assertCreated()->json('data');
        $ticket = EcommerceTicket::find($res['id']);
        $this->assertSame([$order->id, 'high', $user->name, 2], [(int) $ticket->order_id, $ticket->priority, $ticket->customer_name, $ticket->attachments()->count()]);
        $this->assertSame('Technical', $res['category']);

        $other = $this->customer('other@example.test');
        $id = $this->as($other)->post(self::API . '/tickets', ['order_number' => $order->order_number, 'subject' => 'x', 'message' => 'y'])->assertCreated()->json('data.id');
        $this->assertNull(EcommerceTicket::find($id)->order_id);
    }

    public function test_dangerous_files_are_refused_everywhere(): void
    {
        $user = $this->customer();
        $ticket = $this->ticket($user);
        $bad = fn () => [UploadedFile::fake()->createWithContent('page.html', '<html><script>1</script></html>')];
        // A real upload: its type is read from the content, not from the name.
        $php = function () {
            file_put_contents($path = tempnam(sys_get_temp_dir(), 'tkt'), '<?php echo 1;');

            return [new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true)];
        };
        $this->as($user)->post(self::API . '/tickets', ['subject' => 'x', 'message' => 'y', 'attachments' => $bad()])->assertStatus(422);
        $this->as($user)->post(self::API . "/tickets/{$ticket->id}/attachments", ['attachments' => $php()])->assertStatus(422);
        $this->as($user)->post(self::API . "/tickets/{$ticket->id}/reply", ['message' => 'm', 'attachments' => $bad()])->assertStatus(422);
        $this->as($this->admin())->post(self::API . "/admin/tickets/{$ticket->id}/attachments", ['attachments' => $bad()])->assertStatus(422);
        $this->assertSame(0, $ticket->attachments()->count());
    }

    public function test_customers_only_reach_their_own_tickets_and_cannot_delete(): void
    {
        $ticket = $this->ticket($this->customer());
        $other = $this->customer('other@example.test');
        $this->getJson(self::API . "/tickets/{$ticket->id}")->assertStatus(401);
        $this->as($other)->getJson(self::API . "/tickets/{$ticket->id}")->assertStatus(403);
        $this->as($other)->postJson(self::API . "/tickets/{$ticket->id}/reply", ['message' => 'x'])->assertStatus(403);
        $this->as($other)->putJson(self::API . "/tickets/{$ticket->id}", ['status' => 'closed'])->assertStatus(403);
        $this->as($other)->getJson(self::API . '/admin/tickets')->assertStatus(403);
        $this->as($ticket->user)->deleteJson(self::API . "/tickets/{$ticket->id}")->assertStatus(405);
        $this->assertNotNull($ticket->fresh());
    }

    public function test_customer_can_close_and_reopen_but_not_take_staff_steps(): void
    {
        $user = $this->customer();
        $ticket = $this->ticket($user);
        $url = self::API . "/tickets/{$ticket->id}";
        $this->as($user)->putJson($url, ['status' => 'in_progress'])->assertStatus(422);
        $this->as($user)->putJson($url, ['assigned_to' => 'Me'])->assertOk();
        $this->assertNull($ticket->fresh()->metadata);
        $this->as($user)->putJson($url, ['status' => 'closed'])->assertOk()->assertJsonPath('data.status_key', 'closed')->assertJsonPath('data.health_score', 100);
        $this->assertNotNull($ticket->fresh()->closed_at);
        $this->as($user)->putJson($url, ['status' => 'open'])->assertOk();
        $this->assertNull($ticket->fresh()->closed_at);
        $this->as($user)->putJson($url, ['priority' => 'high'])->assertOk()->assertJsonPath('data.priority', 'High');
    }

    public function test_replies_move_the_ticket_and_reach_the_panel(): void
    {
        $user = $this->customer();
        $ticket = $this->ticket($user);
        $admin = $this->admin();
        $staffUrl = self::API . "/admin/tickets/{$ticket->id}";
        $url = self::API . "/tickets/{$ticket->id}";

        $this->as($admin)->postJson("$staffUrl/reply", ['message' => 'Hello'])->assertOk()->assertJsonPath('data.status', 'Waiting Customer');
        $note = UserNotification::where('user_id', $user->id)->where('type', 'ticket_response')->sole();
        $this->assertSame("/support-tickets/{$ticket->id}", $note->link);

        $this->as($user)->postJson("$url/reply", ['message' => 'Thanks'])->assertOk()->assertJsonPath('data.status_key', 'open');
        $this->as($admin)->putJson("$staffUrl/status", ['status' => 'In Progress'])->assertOk();
        $this->as($user)->postJson("$url/reply", ['message' => 'More'])->assertOk()->assertJsonPath('data.status_key', 'in_progress');
        $this->as($admin)->postJson("$staffUrl/close")->assertOk();
        $this->as($admin)->postJson("$staffUrl/reply", ['message' => 'Closing words'])->assertOk()->assertJsonPath('data.status_key', 'closed');
        $this->as($user)->postJson("$url/reply", ['message' => 'Still broken'])->assertOk()->assertJsonPath('data.status_key', 'open')->assertJsonPath('data.closed_at', null);

        $data = $this->as($user)->getJson($url)->json('data');
        $this->assertSame(['Hello', 'Thanks', 'More', 'Closing words', 'Still broken'], array_column($data['replies'], 'message'));
        $this->assertSame(1, UserNotification::where('user_id', $user->id)->where('type', 'ticket_closed')->count());
    }

    public function test_customer_never_sees_notes_assignment_or_staff_emails(): void
    {
        $user = $this->customer();
        $ticket = $this->ticket($user);
        $admin = $this->admin();
        $staffUrl = self::API . "/admin/tickets/{$ticket->id}";
        $this->as($admin)->postJson("$staffUrl/notes", ['note' => 'secret-note'])->assertCreated();
        $this->as($admin)->putJson($staffUrl, ['assigned_to' => 'Secret Agent'])->assertOk()->assertJsonPath('data.assigned_to', 'Secret Agent');
        $this->as($admin)->postJson("$staffUrl/reply", ['message' => 'Hello'])->assertOk();
        $body = $this->as($user)->getJson(self::API . "/tickets/{$ticket->id}")->assertOk()->getContent();
        foreach (['secret-note', 'Secret Agent', 'staff@example.test'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body);
        }
    }

    public function test_admin_creates_edits_and_escalates(): void
    {
        $user = $this->customer();
        $admin = $this->admin();
        $url = self::API . '/admin/tickets';
        $id = $this->as($admin)->postJson($url, ['subject' => 'Phone call', 'customer_name' => 'Caller', 'contact_email' => 'OWNER@example.test', 'priority' => 'normal', 'status' => 'in progress'])->assertCreated()->json('data.id');
        $this->assertSame([$user->id, 'in_progress'], [(int) EcommerceTicket::find($id)->user_id, EcommerceTicket::find($id)->status]);
        $guest = $this->as($admin)->postJson($url, ['subject' => 'No email', 'customer_name' => 'Walk in'])->assertCreated()->json('data.id');
        $this->assertNull(EcommerceTicket::find($guest)->user_id);

        $this->as($admin)->putJson("$url/$id", ['subject' => 'Phone call 2', 'description' => 'Text', 'department' => 'Shipping', 'priority' => 'urgent', 'status' => 'waiting customer'])
            ->assertOk()->assertJsonPath('data.priority', 'High')->assertJsonPath('data.status_key', 'waiting_customer')->assertJsonPath('data.category', 'Shipping');
        $this->as($admin)->putJson("$url/$id/status", ['status' => 'waiting_customer', 'priority' => 'high', 'escalate' => true])->assertOk();
        $this->as($admin)->putJson("$url/$id/status", ['status' => 'waiting_customer', 'priority' => 'high', 'escalate' => true])->assertOk();
        $this->assertSame(1, UserNotification::where('user_id', $user->id)->where('type', 'ticket_escalated')->count());
        $this->assertContains('Staff Person', array_column($this->as($admin)->getJson("$url/agents")->assertOk()->json('data'), 'name'));
        $this->assertNotContains($user->name, array_column($this->as($admin)->getJson("$url/agents")->json('data'), 'name'));
    }

    public function test_admin_list_search_filters_and_counts(): void
    {
        $user = $this->customer();
        $admin = $this->admin();
        $url = self::API . '/admin/tickets';
        $before = $this->as($admin)->getJson($url)->json('stats');
        $this->ticket($user, ['subject' => 'ZebraCase One', 'priority' => 'Medium', 'category' => 'Billing & Accounts']);
        $this->ticket($user, ['subject' => 'zebracase two', 'status' => 'waiting_customer', 'priority' => 'urgent']);
        $old = $this->ticket($user, ['subject' => 'zebracase old']);
        EcommerceTicket::whereKey($old->id)->update(['created_at' => now()->subDays(40)]);
        $find = fn (string $q) => $this->as($admin)->getJson("$url?search=ZEBRAcase&$q")->assertOk()->json('data.total');
        $this->assertSame([3, 3, 1, 2, 1, 1, 2], [$find('per_page=2'), $find('status=all'), $find('status=in_progress'), $find('priority=normal'), $find('priority=high'), $find('category=billing'), $find('date_from=' . urlencode(now()->subDays(6)->toISOString()))]);
        $this->assertSame(0, $this->as($admin)->getJson("$url?search=" . urlencode('zebra%one'))->json('data.total'));
        $after = $this->as($admin)->getJson($url)->json('stats');
        $this->assertSame([$before['in_progress'] + 1, $before['open'] + 2], [$after['in_progress'], $after['open']]);
        $this->assertSame(3, $this->as($user)->getJson(self::API . '/tickets?search=ZEBRA')->json('data.total'));
    }

    public function test_reply_from_the_customer_profile_follows_the_same_rules(): void
    {
        $user = $this->customer();
        $ticket = $this->ticket($user);
        $admin = $this->admin();
        $url = "/api/admin/users/{$user->id}/support-tickets";
        $res = $this->as($admin)->postJson("$url/{$ticket->id}/reply", ['message' => 'From profile']);
        if ($res->status() === 404) {
            $url = '/api/v1' . substr($url, 4);
            $res = $this->as($admin)->postJson("$url/{$ticket->id}/reply", ['message' => 'From profile']);
        }
        $res->assertOk();
        $this->assertSame('waiting_customer', $ticket->fresh()->status);
        $this->assertSame(1, $ticket->activities()->where('type', 'staff_reply')->count());
        $this->as($admin)->getJson("$url?status=in_progress")->assertOk()->assertJsonPath('stats.in_progress', 1)->assertJsonPath('data.0.priority', 'Normal');
        $this->as($admin)->postJson("$url/{$ticket->id}/reply", [])->assertStatus(422);
    }

    public function test_website_form_links_a_signed_in_visitor(): void
    {
        $user = $this->customer();
        $id = $this->as($user)->postJson(self::API . '/support-tickets', ['subject' => 'Hi', 'message' => 'x'])->assertCreated()->json('data.id');
        $this->assertSame([$user->id, $user->email], [(int) EcommerceTicket::find($id)->user_id, EcommerceTicket::find($id)->contact_email]);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $id = $this->postJson(self::API . '/support-tickets', ['subject' => 'Hi', 'message' => 'x', 'customer_email' => 'guest@example.test'])->assertCreated()->json('data.id');
        $this->assertNull(EcommerceTicket::find($id)->user_id);
        $this->postJson(self::API . '/support-tickets', ['message' => str_repeat('a', 5001)])->assertStatus(422);
    }
}
