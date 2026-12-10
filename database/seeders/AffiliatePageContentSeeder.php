<?php

namespace Database\Seeders;

use App\Models\AffiliatePageContent;
use Illuminate\Database\Seeder;

class AffiliatePageContentSeeder extends Seeder
{
    public function run(): void
    {
        if (AffiliatePageContent::exists()) {
            return;
        }

        AffiliatePageContent::create([
            'backgrounds' => [
                'hero_bg_color' => '#0A1328',
                'hero_bg_image' => '',
                'benefits_bg_color' => '#0A1328',
                'benefits_bg_image' => '',
                'grow_bg_color' => '#FDF2F8',
                'cta_gradient_from' => '#C2185B',
                'cta_gradient_to' => '#EC4899',
            ],
            'hero' => [
                'badge' => 'Official Mecarvi Affiliate Program',
                'title_prefix' => 'Partner with Mecarvi & Earn',
                'title_highlight' => '15%',
                'title_suffix' => 'Commission',
                'description' => 'Turn your network into income. Share Mecarvi Embroidery with your audience and earn commissions on custom orders, memberships, gift cards, and more.',
                'primary_cta_text' => 'Join Affiliate Program',
                'primary_cta_url' => '/signup',
                'secondary_cta_text' => 'Affiliate Dashboard Login',
                'secondary_cta_url' => '/login',
                'image' => '',
            ],
            'intro_strip' => [
                'title_prefix' => 'Earn More',
                'title_highlight' => 'with Mecarvi',
                'description' => 'Join a growing network of creators, business owners and partners who promote high-quality custom products and earn a competitive commission.',
                'image' => '',
            ],
            'earn_on_section' => [
                'title_prefix' => 'What You Can',
                'title_highlight' => 'Earn On',
                'subtitle' => 'Earn commissions across our most popular products and services.',
            ],
            'earn_on_items' => [
                [
                    'title' => 'Custom Orders',
                    'badge_text' => '15% Commission',
                    'image' => '',
                ],
                [
                    'title' => 'Apparel & Uniforms',
                    'badge_text' => '15% Commission',
                    'image' => '',
                ],
                [
                    'title' => 'Digitizing Services',
                    'badge_text' => '15% Commission',
                    'image' => '',
                ],
                [
                    'title' => 'VIP Memberships',
                    'badge_text' => 'Bonus Credit',
                    'image' => '',
                ],
                [
                    'title' => 'Gift Cards',
                    'badge_text' => 'Referral Bonus',
                    'image' => '',
                ],
            ],
            'how_it_works_section' => [
                'title_prefix' => 'How the',
                'title_highlight' => 'Affiliate Program',
                'title_suffix' => 'Works',
                'subtitle' => 'Get started in three simple steps and start earning right away.',
            ],
            'how_it_works_steps' => [
                [
                    'step_number' => '1',
                    'title' => 'Get Your Link',
                    'description' => 'Sign up and instantly receive your unique affiliate link.',
                    'icon' => 'link',
                    'accent_color' => 'pink',
                ],
                [
                    'step_number' => '2',
                    'title' => 'Share & Promote',
                    'description' => 'Share your link on your website, social media, blog, or email.',
                    'icon' => 'megaphone',
                    'accent_color' => 'blue',
                ],
                [
                    'step_number' => '3',
                    'title' => 'Earn Commissions',
                    'description' => 'Get 15% commission on eligible purchases, automatically tracked and credited to your account.',
                    'icon' => 'coins',
                    'accent_color' => 'pink',
                ],
            ],
            'benefits_section' => [
                'title_prefix' => 'Affiliate Program',
                'title_highlight' => 'Benefits',
            ],
            'benefits' => [
                [
                    'title' => 'Competitive Earnings',
                    'description' => 'Earn 15% commission on eligible sales.',
                    'icon' => 'percent',
                ],
                [
                    'title' => 'Real-Time Tracking',
                    'description' => 'Monitor clicks, orders and earnings in your dashboard.',
                    'icon' => 'chart',
                ],
                [
                    'title' => 'Flexible Payouts',
                    'description' => 'Receive earnings via Bank Transfer, PayPal and more.',
                    'icon' => 'wallet',
                ],
                [
                    'title' => 'No Sales Limit',
                    'description' => 'Earn as much as you refer.',
                    'icon' => 'infinity',
                ],
                [
                    'title' => 'Dedicated Support',
                    'description' => 'Get assistance whenever you need it.',
                    'icon' => 'headset',
                ],
                [
                    'title' => 'Exclusive Offers',
                    'description' => 'Access special promotions and campaigns for affiliates.',
                    'icon' => 'star',
                ],
            ],
            'earnings_potential' => [
                'title_prefix' => 'Affiliate',
                'title_highlight' => 'Earnings Potential',
                'subtitle' => 'See how your referrals can add up.',
                'tabs' => [
                    [
                        'label' => 'Sales Earnings',
                        'average_order_value' => '$200',
                        'commission_rate' => '15%',
                        'earnings_per_order' => '$30',
                    ],
                    [
                        'label' => 'Sign Up Earnings',
                        'average_order_value' => '$150',
                        'commission_rate' => '15%',
                        'earnings_per_order' => '$22.50',
                    ],
                    [
                        'label' => 'Other Earnings',
                        'average_order_value' => '$100',
                        'commission_rate' => '15%',
                        'earnings_per_order' => '$15',
                    ],
                ],
            ],
            'dashboard_preview' => [
                'title_prefix' => 'Your',
                'title_highlight' => 'Affiliate Dashboard',
                'subtitle' => 'Track your performance, referrals and earnings in real time.',
                'referrals_count' => '248',
                'orders_count' => '112',
                'total_earnings' => '$1,860.00',
                'image' => '',
            ],
            'grow_earnings' => [
                'title_prefix' => 'Grow Your Earnings',
                'title_highlight' => 'with Mecarvi',
                'description' => "Maximize your earning potential by promoting Mecarvi's high-demand custom products and services to your audience.",
                'bullets' => [
                    'Promote high-demand custom products and services',
                    'Drive repeat customer purchases',
                    'Benefit from seasonal and special campaigns',
                ],
            ],
            'resources_section' => [
                'title_prefix' => 'Affiliate Resources &',
                'title_highlight' => 'Marketing Tools',
                'subtitle' => 'Get the tools you need to promote Mecarvi and increase your earnings.',
            ],
            'resources' => [
                ['title' => 'Referral Links', 'icon' => 'link'],
                ['title' => 'Promotional Banners', 'icon' => 'banner'],
                ['title' => 'Marketing Assets', 'icon' => 'assets'],
                ['title' => 'Campaign Updates', 'icon' => 'megaphone'],
            ],
            'bottom_cta' => [
                'title' => 'Become a Mecarvi Affiliate Today',
                'subtitle' => 'Join our affiliate program, share what you love and start earning today.',
                'primary_cta_text' => 'Join Affiliate Program',
                'primary_cta_url' => '/signup',
                'secondary_cta_text' => 'Affiliate FAQ',
                'secondary_cta_url' => '/faq',
            ],
        ]);
    }
}
