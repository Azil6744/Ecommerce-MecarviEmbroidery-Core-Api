<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Only staff may change the dropdown lists and upload icons; everyone may read the lists. */
class VariableSettingsAccessTest extends TestCase
{
    use RefreshDatabase;

    private const WRITES = [
        ['POST', '/api/v1/variable-settings'],
        ['POST', '/api/v1/variable-settings/upload-icon'],
        ['PUT', '/api/v1/variable-settings/1'],
        ['DELETE', '/api/v1/variable-settings/1'],
        ['POST', '/api/v1/charity-config/upload-icon'],
    ];

    public function test_guests_cannot_change_them(): void
    {
        foreach (self::WRITES as [$method, $url]) {
            $this->json($method, $url)->assertStatus(401);
        }
        $this->getJson('/api/v1/variable-settings')->assertOk();
    }

    public function test_customers_cannot_change_them(): void
    {
        $customer = User::factory()->create();
        $token = $customer->createToken('t')->plainTextToken;
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([], 401)]);

        foreach (self::WRITES as [$method, $url]) {
            $this->withToken($token)->json($method, $url)->assertStatus(403);
        }
    }
}
