<?php

namespace Database\Seeders;

use App\Models\EcommerceOrder;
use App\Models\EcommerceReferral;
use App\Models\EcommerceReferralCommission;
use App\Models\EcommerceWalletTransaction;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Fills every admin Customer / Business profile tab with demo records so the layout can be checked.
 * Local only. Uses the @example.com directory-demo accounts and touches no other user.
 *
 *   php artisan db:seed --class=ProfileTabsDemoSeeder
 *
 * Customer: Maria Scott (maria.scott.directory-demo@example.com)
 * Business: Riverview Printing Co. (azu.riverview.directory-demo@example.com)
 * Safe to run again: each section skips when the account already has rows.
 */
class ProfileTabsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (!User::where('email', 'maria.scott.directory-demo@example.com')->exists()) {
            $this->call(CustomerDirectoryDemoSeeder::class);
        }

        $adminId = User::whereIn('role', ['admin', 'super_admin'])->value('id');
        $tabs = new UserProfileTabsSeeder();

        $sets = [
            'maria.scott' => ['james.davis', 'elena.wright', 'ifraim.adil'],
            'azu.riverview' => ['samia.sunrise', 'ifraim.coastal', 'admin.globaltech', 'test.brightpath'],
        ];

        foreach ($sets as $owner => $referred) {
            $user = User::where('email', "{$owner}.directory-demo@example.com")->first();
            if (!$user) {
                continue;
            }

            $tabs->seedCustomerTabsData($user, $adminId);
            $this->seedShippingAddresses($user);
            $this->seedReferrals($user, $referred);
            $this->seedWallet($user);
            $this->command?->info("Profile tabs seeded for {$user->name} (#{$user->id})");
        }
    }

    /** Orders from the shared seeder have no address: give them the multi-line text real checkouts save. */
    private function seedShippingAddresses(User $user): void
    {
        $address = "{$user->name}\n1450 Harbor View Drive, Suite 210\nCharlotte, NC 28202\nUnited States\n+1 704 555 0142";
        EcommerceOrder::where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('shipping_address')->orWhere('shipping_address', ''))
            ->get()
            ->each(fn ($order) => $order->forceFill(['shipping_address' => $address])->saveQuietly());
    }

    private function seedReferrals(User $user, array $referredPrefixes): void
    {
        $now = Carbon::now();

        foreach ($referredPrefixes as $i => $prefix) {
            $referred = User::where('email', "{$prefix}.directory-demo@example.com")->first();
            if (!$referred) {
                continue;
            }

            EcommerceReferral::updateOrCreate(
                ['referrer_id' => $user->id, 'referred_id' => $referred->id],
                [
                    'referred_email' => $referred->email,
                    'reward_amount_referrer' => [10, 5, 0, 7.5][$i] ?? 5,
                    'reward_amount_referee' => 5,
                ]
            );

            // One referred order each, with the commission it earned for this account.
            $orderNumber = "ORD-DEMO-{$user->id}-{$referred->id}";
            $amount = [127.31, 211.32, 64.9, 340.0][$i] ?? 99.0;
            $order = EcommerceOrder::where('order_number', $orderNumber)->first();
            if (!$order) {
                $order = new EcommerceOrder();
                $order->forceFill([
                    'user_id' => $referred->id,
                    'order_number' => $orderNumber,
                    'status' => 'completed',
                    'total_amount' => $amount,
                    'subtotal' => $amount,
                    'tax_amount' => 0,
                    'payment_method' => 'Credit Card',
                    'payment_status' => 'pending',
                    'currency' => 'USD',
                    'order_date' => $now->copy()->subDays(3 + $i * 4),
                    'customer_name' => $referred->name,
                    'customer_email' => $referred->email,
                    'created_at' => $now->copy()->subDays(3 + $i * 4),
                    'updated_at' => $now->copy()->subDays(3 + $i * 4),
                ])->saveQuietly();
            }

            EcommerceReferralCommission::updateOrCreate(
                ['source_type' => 'order', 'source_ref' => "demo-tabs-{$order->id}"],
                [
                    'referrer_id' => $user->id,
                    'referred_id' => $referred->id,
                    'order_id' => $order->id,
                    'order_amount' => $amount,
                    'commission_percentage' => 10,
                    'commission_amount' => round($amount * 0.10, 2),
                    'status' => $i === 1 ? 'pending' : 'paid',
                    'refunded_amount' => 0,
                ]
            );
        }
    }

    private function seedWallet(User $user): void
    {
        if (EcommerceWalletTransaction::where('user_id', $user->id)->exists()) {
            return;
        }

        $now = Carbon::now();
        $rows = [
            ['Deposit', 150.00, 'Wallet top-up by card', 12],
            ['Order Payment', -62.40, 'Paid for order with wallet balance', 9],
            ['Refund', 25.00, 'Refund for returned embroidered cap', 6],
            ['Affiliate Earned', 12.73, 'Referral commission credited', 2],
        ];

        $balance = 0;
        foreach ($rows as [$type, $amount, $description, $days]) {
            $balance += $amount;
            EcommerceWalletTransaction::create([
                'user_id' => $user->id,
                'type' => $type,
                'amount' => $amount,
                'balance_after' => $balance,
                'description' => $description,
                'status' => 'Completed',
                'reference_id' => 'WTX-DEMO-' . $user->id . '-' . $days,
            ])->forceFill([
                'created_at' => $now->copy()->subDays($days),
                'updated_at' => $now->copy()->subDays($days),
            ])->saveQuietly();
        }
    }
}
