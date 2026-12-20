<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\CentralAuthTokenMiddleware;
use App\Models\WebsiteBanner;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;

class WebsiteBannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Saving needs a signed-in admin; these tests are about the banners.
        $this->withoutMiddleware([CentralAuthTokenMiddleware::class, AdminOnly::class]);
    }

    public function test_can_fetch_all_website_banners_with_defaults()
    {
        $response = $this->getJson('/api/v1/website-banners');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'data' => [
                'banners' => [
                    'home' => [
                        'page_key',
                        'page_name',
                        'category',
                        'title',
                        'subtitle',
                        'description',
                        'theme_color',
                        'accent_color',
                        'is_active',
                    ],
                ],
            ],
        ]);
    }

    public function test_can_fetch_single_website_banner_by_key()
    {
        $response = $this->getJson('/api/v1/website-banners/home');

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'banner' => [
                    'page_key' => 'home',
                ],
            ],
        ]);
    }

    public function test_can_save_and_update_website_banner()
    {
        $payload = [
            'page_key' => 'products',
            'title' => 'Customized Product Title',
            'subtitle' => 'Special Summer Discounts',
            'description' => 'Updated embroidery catalog details.',
            'theme_color' => '#dc2626',
            'accent_color' => '#ef4444',
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/website-banners/products', $payload);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'banner' => [
                    'page_key' => 'products',
                    'title' => 'Customized Product Title',
                    'subtitle' => 'Special Summer Discounts',
                    'theme_color' => '#dc2626',
                ],
            ],
        ]);

        $this->assertDatabaseHas('website_banners', [
            'page_key' => 'products',
            'title' => 'Customized Product Title',
            'theme_color' => '#dc2626',
        ]);
    }

    public function test_can_reset_website_banner_to_defaults()
    {
        // First customize
        $this->postJson('/api/v1/website-banners/products', [
            'page_key' => 'products',
            'title' => 'Customized Product Title',
        ]);

        // Then reset
        $response = $this->postJson('/api/v1/website-banners/products/reset');

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'banner' => [
                    'page_key' => 'products',
                    'is_customized' => false,
                ],
            ],
        ]);

        $this->assertDatabaseMissing('website_banners', [
            'page_key' => 'products',
        ]);
    }

    public function test_choosing_a_photo_replaces_an_uploaded_one_and_keeps_colors()
    {
        Storage::fake('public');
        Storage::disk('public')->put('website-banners/old.jpg', 'x');
        WebsiteBanner::updateOrCreate(['page_key' => 'products'], ['image_path' => 'website-banners/old.jpg']);

        $this->postJson('/api/v1/admin/website-banners/products', [
            'title' => 'Products',
            'badge_text' => '',
            'preset_image_url' => '/storage/cms/website-banners/new.jpg',
            'colors' => ['title' => '#112233', 'description' => ''],
        ])->assertOk()
            ->assertJsonPath('data.banner.image_url', '/storage/cms/website-banners/new.jpg')
            ->assertJsonPath('data.banner.colors', ['title' => '#112233']);
        Storage::disk('public')->assertMissing('website-banners/old.jpg');

        $this->getJson('/api/v1/website-banners/products')
            ->assertJsonPath('data.banner.badge_text', '')
            ->assertJsonPath('data.banner.colors.title', '#112233');

        // A blank photo goes back to the default one.
        $this->postJson('/api/v1/admin/website-banners/products', ['preset_image_url' => ''])
            ->assertJsonPath('data.banner.image_url', WebsiteBanner::getDefaultsForPage('products')['image_url']);

        $this->postJson('/api/v1/website-banners/products/reset');
    }

    public function test_knowledge_base_banner_saves_photo_colors_and_highlighted_words()
    {
        $this->putJson('/api/admin/knowledge-base/banners/hub', [
            'title' => 'Your Embroidery Hub',
            'title_pink_words' => [1, 2.5],
            'image_url' => '/storage/cms/knowledge-base-banners/a.jpg',
            'colors' => ['title' => '#112233'],
            'features' => json_encode([['title' => 'Guides', 'description' => '', 'icon' => 'star', 'tone' => '#abcdef']]),
        ])->assertOk();

        $this->getJson('/api/v1/knowledge-base/banners/hub')
            ->assertJsonPath('data.titlePinkWords', [1, 2.5])
            ->assertJsonPath('data.imageUrl', '/storage/cms/knowledge-base-banners/a.jpg')
            ->assertJsonPath('data.colors.title', '#112233')
            ->assertJsonPath('data.features.0.tone', '#abcdef');

        $this->putJson('/api/admin/knowledge-base/banners/hub', ['title' => 'Your Embroidery Hub', 'image_url' => ''])
            ->assertJsonPath('data.imageUrl', null);
    }
}
