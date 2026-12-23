<?php

namespace Tests\Feature;

use App\Models\EcommerceDispute;
use App\Models\EcommerceDisputeMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EcommerceDisputeAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // The central sign-in service is not part of these tests: local tokens are used.
        \Illuminate\Support\Facades\Http::fake(fn () => \Illuminate\Support\Facades\Http::response([], 500));
    }

    private function makeDispute(array $overrides = []): EcommerceDispute
    {
        return EcommerceDispute::create(array_merge([
            'dispute_number' => 'DSP-TEST-' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            'customer_name' => 'Owner Customer',
            'email' => 'owner@example.test',
            'user_id' => null,
            'type' => 'General Dispute',
            'status' => 'Open',
            'description' => 'Test dispute',
            'items' => [],
            'answers' => [],
            'amount' => 0,
            'evidence' => [],
        ], $overrides));
    }

    private function makeCustomer(string $email): User
    {
        return User::factory()->create(['email' => $email, 'role' => 'customer']);
    }

    private function headersFor(User $user): array
    {
        $token = $user->createToken('dispute-test-token')->plainTextToken;

        return [
            'Authorization' => 'Bearer ' . $token,
            'X-Central-Auth-Token' => $token,
        ];
    }

    public function test_guest_cannot_read_dispute_by_id_or_number(): void
    {
        // The show route requires sign-in, so guests cannot walk ids or guess numbers.
        $dispute = $this->makeDispute();

        $this->getJson("/api/ecommerce/disputes/{$dispute->id}?email=owner@example.test")
            ->assertStatus(401);
        $this->getJson("/api/ecommerce/disputes/{$dispute->dispute_number}?email=owner@example.test")
            ->assertStatus(401);
    }

    public function test_customer_cannot_read_another_customers_dispute(): void
    {
        $dispute = $this->makeDispute(['user_id' => null]);
        $stranger = $this->makeCustomer('stranger@example.test');

        $this->withHeaders($this->headersFor($stranger))
            ->getJson("/api/ecommerce/disputes/{$dispute->dispute_number}")
            ->assertStatus(403);
    }

    public function test_customer_cannot_delete_a_dispute(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $dispute = $this->makeDispute(['user_id' => $owner->id]);

        $this->withHeaders($this->headersFor($owner))
            ->deleteJson("/api/ecommerce/disputes/{$dispute->dispute_number}")
            ->assertStatus(403);

        $this->assertDatabaseHas('ecommerce_disputes', ['id' => $dispute->id]);
    }

    public function test_customer_cannot_change_status_on_update(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $dispute = $this->makeDispute(['user_id' => $owner->id]);

        $this->withHeaders($this->headersFor($owner))
            ->putJson("/api/ecommerce/disputes/{$dispute->dispute_number}", ['status' => 'Resolved'])
            ->assertStatus(403);

        $this->assertDatabaseHas('ecommerce_disputes', ['id' => $dispute->id, 'status' => 'Open']);
    }

    public function test_dispute_with_unknown_order_number_is_rejected(): void
    {
        $this->postJson('/api/ecommerce/disputes', [
            'order_number' => 'NX-DOES-NOT-EXIST',
            'customer_name' => 'Guest',
            'email' => 'guest@example.test',
            'description' => 'Something is wrong',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('ecommerce_disputes', ['order_number' => 'NX-DOES-NOT-EXIST']);
    }

    public function test_customer_reply_is_stored_and_internal_notes_are_hidden_from_customer(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $dispute = $this->makeDispute(['user_id' => $owner->id]);

        $this->withHeaders($this->headersFor($owner))
            ->postJson("/api/ecommerce/disputes/{$dispute->dispute_number}/messages", ['body' => 'Hello support'])
            ->assertStatus(201);

        EcommerceDisputeMessage::create([
            'ecommerce_dispute_id' => $dispute->id,
            'sender_type' => EcommerceDisputeMessage::SENDER_ADMIN,
            'sender_name' => 'Staff',
            'body' => 'Secret staff note',
            'is_internal' => true,
        ]);

        $response = $this->withHeaders($this->headersFor($owner))
            ->getJson("/api/ecommerce/disputes/{$dispute->dispute_number}/messages")
            ->assertOk();

        $bodies = collect($response->json('data'))->pluck('body')->all();
        $this->assertContains('Hello support', $bodies);
        $this->assertNotContains('Secret staff note', $bodies);
    }

    private function makeOrder(array $overrides = []): \App\Models\EcommerceOrder
    {
        return \App\Models\EcommerceOrder::forceCreate(array_merge([
            'order_number' => 'ORD-TEST-' . strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            'customer_name' => 'Owner Customer',
            'customer_email' => 'owner@example.test',
            'status' => 'delivered',
            'total_amount' => 85,
            'order_date' => now(),
        ], $overrides));
    }

    public function test_every_listed_dispute_can_be_opened_and_hides_staff_fields(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        // Filed as a guest under the same email, in different letter case.
        $dispute = $this->makeDispute(['email' => 'Owner@Example.test', 'admin_notes' => 'staff only', 'resolved_by' => 'Staff', 'resolution_notes' => '<p>staff only</p>']);
        $headers = $this->headersFor($owner);

        $row = $this->withHeaders($headers)->getJson('/api/ecommerce/disputes?search=' . strtolower($dispute->dispute_number))
            ->assertOk()->assertJsonPath('data.total', 1)->json('data.data.0');
        $shown = $this->withHeaders($headers)->getJson("/api/ecommerce/disputes/{$dispute->dispute_number}")->assertOk()->json('data');
        $this->withHeaders($headers)->getJson("/api/ecommerce/disputes/{$dispute->dispute_number}/messages")->assertOk();

        foreach ([$row, $shown] as $data) {
            foreach (['admin_notes', 'resolution_notes', 'resolution_files', 'resolved_by'] as $field) {
                $this->assertArrayNotHasKey($field, $data);
            }
        }
    }

    public function test_guest_lookup_returns_only_the_status_summary(): void
    {
        $order = $this->makeOrder();
        $dispute = $this->makeDispute(['order_number' => $order->order_number]);

        // What the website sends: the typed number as both values.
        $this->getJson("/api/ecommerce/disputes?search={$dispute->dispute_number}&order_number={$dispute->dispute_number}")->assertOk()->assertJsonPath('data.total', 1);
        $row = $this->getJson('/api/ecommerce/disputes?order_number=' . strtolower($order->order_number))->assertOk()->json('data.data.0');
        $this->assertSame('Open', $row['status']);
        foreach (['order', 'customer_name', 'email', 'phone', 'description', 'evidence', 'answers', 'id'] as $field) {
            $this->assertArrayNotHasKey($field, $row);
        }
    }

    public function test_guest_must_use_the_order_email_and_amount_is_capped(): void
    {
        $order = $this->makeOrder();
        $body = ['order_number' => $order->order_number, 'issue_type' => 'Damaged', 'description' => 'Broken', 'amount' => 9999];

        $this->postJson('/api/ecommerce/disputes', $body + ['email' => 'other@example.test'])->assertStatus(422);
        $this->assertDatabaseMissing('ecommerce_disputes', ['order_number' => $order->order_number]);

        $this->postJson('/api/ecommerce/disputes', $body + ['email' => 'OWNER@example.test'])->assertStatus(201);
        $this->assertDatabaseHas('ecommerce_disputes', ['order_number' => $order->order_number, 'amount' => 85]);
    }

    public function test_question_uploads_are_checked_and_become_evidence(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $headers = $this->headersFor($this->makeCustomer('owner@example.test'));
        $type = \App\Models\EcommerceDisputeType::create(['name' => 'Test type', 'code' => 'test-type-' . uniqid(), 'is_active' => true]);
        $type->questions()->create(['label' => 'What happened?', 'field_key' => 'what', 'input_type' => 'text', 'sort_order' => 1]);
        $file = fn ($name, $mime) => \Illuminate\Http\UploadedFile::fake()->create($name, 5, $mime);
        $send = fn ($upload) => $this->withHeaders($headers)->post('/api/ecommerce/disputes', [
            'dispute_type_id' => $type->id,
            'answers' => json_encode(['what' => 'Wrong colour']),
            'question_file_photo' => $upload,
        ], ['Accept' => 'application/json']);

        $send($file('page.html', 'text/html'))->assertStatus(422);
        $send([$file('page.php', 'text/x-php')])->assertStatus(422);

        $number = $send([$file('a.pdf', 'application/pdf'), $file('b.pdf', 'application/pdf')])->assertStatus(201)->json('data.reference');
        $dispute = EcommerceDispute::where('dispute_number', $number)->first();
        $this->assertCount(2, $dispute->evidence);
        $this->assertStringContainsString('What happened?: Wrong colour', $dispute->description);
    }

    public function test_full_case_conversation_files_decision_and_notifications(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Mail::fake();
        $owner = $this->makeCustomer('owner@example.test');
        $admin = User::factory()->create(['email' => 'admin@example.test', 'role' => 'super_admin']);
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');
        $dispute = $this->makeDispute(['user_id' => $owner->id]);
        $ref = $dispute->dispute_number;
        $cust = $this->headersFor($owner);
        $staff = $this->headersFor($admin);
        $as = function (array $headers) {
            $this->app['auth']->forgetGuards();

            return $this->withHeaders($headers);
        };

        $as($staff)->patchJson("/api/ecommerce/admin/dispute-cases/{$ref}/status", ['status' => 'Awaiting Customer Response'])->assertOk();
        $as($staff)->post("/api/ecommerce/admin/dispute-cases/{$ref}/messages", ['body' => '<p>Please send a <b>photo</b></p>', 'files' => [\Illuminate\Http\UploadedFile::fake()->create('guide.pdf', 5, 'application/pdf')]], ['Accept' => 'application/json'])->assertStatus(201);

        // A file alone is a valid reply; it moves the case back to review and staff see the file.
        $as($cust)->postJson("/api/ecommerce/disputes/{$ref}/messages", ['body' => ' '])->assertStatus(422);
        $as($cust)->post("/api/ecommerce/disputes/{$ref}/messages", ['files' => [\Illuminate\Http\UploadedFile::fake()->image('photo.jpg')]], ['Accept' => 'application/json'])->assertStatus(201)->assertJsonPath('data.attachments.0.name', 'photo.jpg');
        $this->assertSame('Under Review', $dispute->fresh()->status);
        $detail = $as($staff)->getJson("/api/ecommerce/admin/dispute-cases/{$ref}")->assertOk()->json('data');
        $this->assertSame('photo.jpg', $detail['messages'][1]['attachments'][0]['name']);

        $as($staff)->postJson("/api/ecommerce/admin/dispute-cases/{$ref}/resolution", [
            'resolution_type' => 'Partial Refund', 'resolution_status' => 'Completed', 'resolution_amount' => 20,
            'resolution_message' => 'We refund part of it.', 'resolution_notes' => '<p>We refund part of it.</p>',
        ])->assertOk();

        $thread = $as($cust)->getJson("/api/ecommerce/disputes/{$ref}/messages")->assertOk()->json('data');
        $this->assertCount(3, $thread);
        $this->assertSame('Please send a photo', $thread[0]['body']);
        $this->assertStringStartsWith('/storage/dispute-attachments/', $thread[0]['attachments'][0]['url']);
        $this->assertStringContainsString('Partial Refund - $20.00', $thread[2]['body']);
        $this->assertSame(2, EcommerceDisputeMessage::where('ecommerce_dispute_id', $dispute->id)->count());

        $types = \App\Models\UserNotification::where('user_id', $owner->id)->where('category', 'disputes')->pluck('type')->all();
        $this->assertEqualsCanonicalizing(['dispute_info_required', 'dispute_resolved'], $types);

        // Completed: no more replies.
        $as($staff)->patchJson("/api/ecommerce/admin/dispute-cases/{$ref}/status", ['status' => 'Completed'])->assertOk();
        $as($cust)->postJson("/api/ecommerce/disputes/{$ref}/messages", ['body' => 'Hello'])->assertStatus(422);
    }
}
