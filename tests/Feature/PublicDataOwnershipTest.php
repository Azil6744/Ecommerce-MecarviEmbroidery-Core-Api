<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCustomizationDraft;
use App\Models\User;
use App\Models\UserSubmittedQuestion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Submitted FAQ questions are for admins; a customization draft belongs to whoever made it. */
class PublicDataOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    private const QUESTIONS = '/api/v1/user-submitted-questions';

    private const CONTACT = ['customer_name' => 'Jo', 'customer_email' => 'jo@example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response([], 500));
        Storage::fake('public');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    /** Next requests come from this account and/or guest browser. */
    private function as(?User $user, ?string $session = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $headers = ['Accept' => 'application/json'];
        if ($user) {
            $headers['Authorization'] = 'Bearer ' . $user->createToken('t')->plainTextToken;
        }
        if ($session) {
            $headers['X-Session-ID'] = $session;
        }

        return $this->withHeaders($headers);
    }

    private function newDraft(): int
    {
        $product = Product::forceCreate(['name' => 'Test Cap', 'sku' => 'T-' . uniqid(), 'price' => 10, 'is_active' => true]);

        return $this->postJson("/api/ecommerce/products/{$product->id}/customization-drafts", ['quantity' => 2])->assertCreated()->json('data.id');
    }

    private function assertDraftAccess(int $id, bool $allowed): void
    {
        $base = "/api/ecommerce/customization-drafts/$id";
        $this->putJson($base, ['quantity' => 3])->assertStatus($allowed ? 200 : 404);
        $this->post("$base/files", ['file' => UploadedFile::fake()->image('logo.png')])->assertStatus($allowed ? 201 : 404);
        $this->postJson("$base/submit-quote", self::CONTACT)->assertStatus($allowed ? 201 : 404);
        $this->postJson("$base/submit-order", self::CONTACT)->assertStatus($allowed ? 201 : 404);
        $draft = ProductCustomizationDraft::find($id);
        $this->assertSame($allowed ? [3, 1] : [2, 0], [$draft->quantity, $draft->files()->count()]);
    }

    public function test_only_admins_read_submitted_questions(): void
    {
        $sent = $this->postJson(self::QUESTIONS, ['name' => 'Jo', 'email' => 'jo@example.test', 'question_message' => 'How long does it take?']);
        $this->assertTrue($sent->isSuccessful());
        $id = UserSubmittedQuestion::latest('id')->value('id');

        foreach ([[null, 401], [$this->user('customer'), 403], [$this->user('admin'), 200]] as [$user, $status]) {
            $this->as($user);
            $this->getJson(self::QUESTIONS)->assertStatus($status);
            $this->getJson(self::QUESTIONS . "/$id")->assertStatus($status);
        }
    }

    public function test_a_guest_draft_belongs_to_that_browser(): void
    {
        $this->as(null, 'guest_one');
        $id = $this->newDraft();

        $this->as(null);
        $this->assertDraftAccess($id, false);
        $this->as(null, 'guest_two');
        $this->assertDraftAccess($id, false);
        $this->as($this->user('customer'), 'guest_two');
        $this->assertDraftAccess($id, false);
        $this->as(null, 'guest_one');
        $this->assertDraftAccess($id, true);
    }

    public function test_a_guest_can_sign_in_and_go_on(): void
    {
        $this->as(null, 'guest_one');
        $id = $this->newDraft();
        $this->as($this->user('customer'), 'guest_one');
        $this->assertDraftAccess($id, true);
    }

    public function test_a_customer_draft_belongs_to_that_customer(): void
    {
        $owner = $this->user('customer');
        $this->as($owner, 'shared');
        $id = $this->newDraft();

        $this->as(null, 'shared');
        $this->assertDraftAccess($id, false);
        $this->as($this->user('customer'), 'shared');
        $this->assertDraftAccess($id, false);
        $this->as($owner);
        $this->assertDraftAccess($id, true);
    }

    public function test_a_draft_without_an_owner_is_closed(): void
    {
        $this->as(null, 'x');
        $id = $this->newDraft();
        ProductCustomizationDraft::whereKey($id)->update(['session_id' => null]);
        $this->as(null);
        $this->assertDraftAccess($id, false);
    }
}
