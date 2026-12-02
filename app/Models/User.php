<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'phone',
        'pin',
        'role',
        'avatar',
        'wallet_balance',
        'loyalty_points',
        'banned_at',
        'deactivated_at',
        'last_login_at',
        'notification_preferences',
        'address',
        'dob',
        'gender',
        'membership_status',
        'customer_account_number',
        'business_name',
        'tax_id',
        'business_type',
        'business_website',
        'fax_number',
        'tax_exemption_status',
        'payment_terms',
        'credit_limit',
        'staff_id',
        'department',
        'sub_department',
        'job_title',
        'status',
        'two_factor_enabled',
        'access_expires_at',
        'phone_verified_at',
        'password_update_required_at',
        'account_recovery_required_at',
        'risk_level',
        'risk_reason',
        'benefit_eligible',
        'registration_device_hash',
        'registration_ip',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'pin',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'banned_at' => 'datetime',
        'deactivated_at' => 'datetime',
        'last_login_at' => 'datetime',
        'access_expires_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'password_update_required_at' => 'datetime',
        'account_recovery_required_at' => 'datetime',
        'two_factor_enabled' => 'boolean',
        'benefit_eligible' => 'boolean',
        'wallet_balance' => 'decimal:2',
        'loyalty_points' => 'integer',
        'notification_preferences' => 'array',
    ];

    /**
     * Check if user is a super admin or has full admin privileges.
     *
     * @return bool
     */
    public function isSuperAdmin(): bool
    {
        if (in_array(strtolower($this->role ?? ''), ['super_admin', 'superadmin', 'owner'])) {
            return true;
        }

        try {
            return $this->hasRole(['super_admin', 'superadmin', 'owner']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Check if user is an editor.
     *
     * @return bool
     */
    public function isEditor(): bool
    {
        return $this->role === 'editor';
    }

    /**
     * Check if user is a viewer.
     *
     * @return bool
     */
    public function isViewer(): bool
    {
        return $this->role === 'viewer';
    }

    /**
     * Check if user has admin access (super_admin, admin, or editor).
     *
     * @return bool
     */
    public function hasAdminAccess(): bool
    {
        return in_array($this->role, ['super_admin', 'admin', 'editor']) || $this->hasAnyRole(['super_admin', 'admin', 'editor']);
    }

    /**
     * Get available roles.
     *
     * @return array
     */
    public static function getAvailableRoles(): array
    {
        return ['super_admin', 'admin', 'editor', 'viewer', 'customer', 'seller', 'staff'];
    }

    // Ecommerce Relationships
    public function affiliate()
    {
        return $this->hasOne(EcommerceAffiliate::class);
    }

    public function referrals()
    {
        return $this->hasMany(EcommerceReferral::class, 'referrer_id');
    }

    public function affiliatePayouts()
    {
        return $this->hasMany(EcommerceAffiliatePayout::class);
    }

    public function orders()
    {
        return $this->hasMany(EcommerceOrder::class);
    }

    public function addresses()
    {
        return $this->hasMany(EcommerceAddress::class);
    }

    public function reviews()
    {
        return $this->hasMany(EcommerceReview::class);
    }

    public function cart()
    {
        return $this->hasOne(EcommerceCart::class);
    }

    public function walletTransactions()
    {
        return $this->hasMany(EcommerceWalletTransaction::class);
    }

    public function paymentMethods()
    {
        return $this->hasMany(EcommercePaymentMethod::class);
    }

    public function bankAccounts()
    {
        return $this->hasMany(EcommerceBankAccount::class);
    }

    public function quotations()
    {
        return $this->hasMany(EcommerceQuotation::class);
    }

    public function tickets()
    {
        return $this->hasMany(EcommerceTicket::class);
    }

    public function disputes()
    {
        return $this->hasMany(EcommerceDispute::class);
    }

    public function returns()
    {
        return $this->hasMany(EcommerceReturn::class);
    }

    public function customerVerifications()
    {
        return $this->hasMany(EcommerceCustomerVerification::class);
    }

    public function pointsBalance()
    {
        return $this->hasOne(CustomerPointsBalance::class);
    }

    public function loyaltyTransactions()
    {
        return $this->hasMany(EcommerceLoyaltyTransaction::class);
    }
}
