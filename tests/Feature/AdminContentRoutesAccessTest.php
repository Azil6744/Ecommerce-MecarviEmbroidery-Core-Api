<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Variables, icons and banners: everyone may read them, only an admin may change them.
 * routes/api.php shows no middleware on these routes; App\Routing\AdminRouteGuard adds it.
 */
class AdminContentRoutesAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/v1';

    private const STAFF_OPTIONS = ['/variable-settings/staff-options', '/admin/variable-settings/staff-options'];

    protected function setUp(): void
    {
        parent::setUp();
        // The central sign-in service is not part of these tests: local tokens are used.
        Http::fake(fn () => Http::response([], 500));
        Storage::fake('local');
        Storage::fake('public');
    }

    /** Every route that must refuse guests and customers. */
    private function locked(): array
    {
        $routes = [];
        foreach (['', '/admin'] as $prefix) {
            array_push(
                $routes,
                ['POST', "$prefix/variable-settings"],
                ['POST', "$prefix/variable-settings/upload-icon"],
                ['PUT', "$prefix/variable-settings/1"],
                ['DELETE', "$prefix/variable-settings/1"],
                ['GET', "$prefix/variable-settings/staff-options"],
            );
            foreach (['website-banners', 'user-panel-banners'] as $banners) {
                array_push($routes, ['POST', "$prefix/$banners"], ['POST', "$prefix/$banners/x"], ['POST', "$prefix/$banners/x/reset"]);
            }
        }

        return $routes;
    }

    private function user(string $role, array $with = []): User
    {
        $user = User::factory()->create($with + ['role' => $role]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']));

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    public function test_guests_are_refused(): void
    {
        foreach ($this->locked() as [$method, $url]) {
            $this->assertSame(401, $this->json($method, self::API . $url)->status(), "$method $url");
        }
    }

    public function test_customers_and_businesses_are_refused(): void
    {
        foreach (['customer', 'business'] as $role) {
            $this->as($this->user($role));
            foreach ($this->locked() as [$method, $url]) {
                $this->assertSame(403, $this->json($method, self::API . $url)->status(), "$role $method $url");
            }
        }
    }

    public function test_no_write_route_for_these_is_left_open(): void
    {
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $write = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [];
            if ($write && preg_match('#^api/v1/(admin/)?(variable-settings|website-banners|user-panel-banners)#', $route->uri())) {
                $this->assertContains('central.auth', $route->middleware(), $route->uri());
                $this->assertContains('admin.only', $route->middleware(), $route->uri());
                $checked++;
            }
        }
        $this->assertGreaterThanOrEqual(20, $checked);
    }

    public function test_everyone_can_still_read(): void
    {
        foreach (['/variable-settings', '/website-banners', '/website-banners/home', '/user-panel-banners', '/user-panel-banners/dashboard'] as $url) {
            $this->assertSame(200, $this->getJson(self::API . $url)->status(), $url);
        }
    }

    public function test_admin_saves_variables_and_icons(): void
    {
        $this->as($this->user('admin'));
        foreach (['', '/admin'] as $prefix) {
            $base = self::API . $prefix . '/variable-settings';
            $id = $this->postJson($base, ['group' => 'returns', 'type' => 'access_test', 'name' => 'First'])->assertCreated()->json('data.id');
            $this->putJson("$base/$id", ['name' => 'Second'])->assertOk();
            $this->assertDatabaseHas('variable_settings', ['id' => $id, 'name' => 'Second']);
            $this->deleteJson("$base/$id")->assertOk();
            $this->assertDatabaseMissing('variable_settings', ['id' => $id]);

            $url = $this->post("$base/upload-icon", ['file' => UploadedFile::fake()->image('i.png')], ['Accept' => 'application/json'])->assertOk()->json('url');
            Storage::disk('local')->assertExists('public/variable_icons/' . basename($url));
        }
    }

    public function test_admin_saves_and_resets_banners(): void
    {
        $this->as($this->user('admin'));
        foreach (['' => 'One', '/admin' => 'Two'] as $prefix => $title) {
            foreach (['website-banners' => ['website_banners', 'products'], 'user-panel-banners' => ['user_panel_banners', 'dashboard']] as $path => [$table, $key]) {
                $base = self::API . "$prefix/$path";
                $this->postJson("$base/$key", ['title' => $title])->assertOk();
                $this->assertDatabaseHas($table, ['page_key' => $key, 'title' => $title]);
                $this->postJson("$base/$key/reset")->assertOk();
                $this->assertDatabaseMissing($table, ['page_key' => $key]);
                $this->postJson($base, ['page_key' => $key, 'title' => "$title again"])->assertOk();
                $this->assertDatabaseHas($table, ['page_key' => $key, 'title' => "$title again"]);
            }
        }
    }

    public function test_staff_options_lists_only_staff(): void
    {
        $admin = $this->user('admin');
        $manager = $this->user('manager', ['job_title' => 'Floor Manager']);
        $numbered = $this->user('customer', ['staff_id' => 'STF-T-' . uniqid()]);
        $outsiders = [
            $this->user('customer', ['job_title' => 'Buyer', 'department' => 'Purchasing']),
            $this->user('business', ['job_title' => 'Owner', 'department' => 'Sales']),
            $this->user('seller'),
        ];

        $this->as($admin);
        foreach (self::STAFF_OPTIONS as $url) {
            $ids = array_column($this->getJson(self::API . $url)->assertOk()->json('data'), 'id');
            foreach ([$admin, $manager, $numbered] as $staff) {
                $this->assertContains($staff->id, $ids);
            }
            foreach ($outsiders as $outsider) {
                $this->assertNotContains($outsider->id, $ids, $outsider->role);
            }
        }
    }
}
