<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EcommerceDispute extends Model
{
    use HasFactory;

    protected $fillable = [
        'dispute_number',
        'user_id',
        'order_number',
        'customer_name',
        'dispute_type_id',
        'dispute_type_name',
        'type',
        'status',
        'description',
        'items',
        'answers',
        'expected_resolution',
        'admin_notes',
        'email',
        'phone',
        'amount',
        'evidence',
        'reason',
        'category',
        'related_to',
        'transaction_id',
        'transaction_date',
        'payment_method',
        'resolution_type',
        'resolution_status',
        'resolution_date',
        'resolution_amount',
        'refund_method',
        'resolution_message',
        'resolution_notes',
        'resolution_files',
        'resolved_by',
        'resolution_updated_at',
    ];

    /** Statuses in workflow order (admin Disputes Management, 2026-12-16). */
    public const STATUSES = [
        'Open',
        'Under Review',
        'Awaiting Customer Response',
        'Escalated',
        'Resolution In Progress',
        'Resolved',
        'Denied',
        'Completed',
        'Cancelled',
    ];

    /** One of STATUSES for any spelling ("UNDER REVIEW", "under_review", "Awaiting Response", "closed"...). */
    public static function normalizeStatus(?string $status): string
    {
        $key = strtolower(trim(str_replace('_', ' ', (string) $status)));
        foreach (self::STATUSES as $s) {
            if (strtolower($s) === $key) {
                return $s;
            }
        }

        return match ($key) {
            'awaiting response', 'pending' => 'Awaiting Customer Response',
            'in progress', 'in review' => 'Under Review',
            'closed', 'declined', 'rejected' => 'Denied',
            'canceled' => 'Cancelled',
            '' => 'Open',
            default => (string) $status,
        };
    }

    /** Cases the customer can no longer reply to or edit. */
    public const FINAL_STATUSES = ['Denied', 'Completed', 'Cancelled'];

    protected $casts = [
        'amount' => 'decimal:2',
        'evidence' => 'array',
        'items' => 'array',
        'answers' => 'array',
        'resolution_files' => 'array',
        'resolution_amount' => 'decimal:2',
        'transaction_date' => 'date',
        'resolution_date' => 'date',
        'resolution_updated_at' => 'datetime',
    ];

    /** Case fields only our team sees: never part of a customer response. */
    private const STAFF_ONLY = ['admin_notes', 'resolution_notes', 'resolution_files', 'resolved_by'];

    /** All a guest gets from the public "track a dispute" lookup. */
    private const GUEST_VISIBLE = [
        'dispute_number', 'order_number', 'type', 'dispute_type_name', 'reason', 'status', 'amount', 'created_at', 'updated_at',
    ];

    /**
     * Disputes of a signed-in customer: filed on the account, filed as a guest under the account's email,
     * or filed as a guest about one of the account's orders.
     */
    public function scopeOwnedBy($query, User $user)
    {
        return $query->where(function ($q) use ($user) {
            $q->where('user_id', $user->id)
                ->orWhere(fn ($g) => $g->whereNull('user_id')->where(function ($w) use ($user) {
                    $w->whereIn('order_number', EcommerceOrder::where('user_id', $user->id)->whereNotNull('order_number')->select('order_number'));
                    if ($user->email) {
                        $w->orWhereRaw('LOWER(email) = ?', [strtolower($user->email)]);
                    }
                }));
        });
    }

    /** Same rule as the list, so every dispute a customer sees can also be opened. Guests need the filing email. */
    public function isAccessibleTo(?User $user, ?string $guestEmail = null): bool
    {
        if ($user) {
            return static::query()->whereKey($this->id)->ownedBy($user)->exists();
        }

        return $guestEmail && $this->email && strtolower(trim($guestEmail)) === strtolower($this->email);
    }

    /** Strips what the reader may not see before the dispute is sent to a customer or guest. */
    public function forCustomer(bool $guest = false): static
    {
        if ($guest) {
            return $this->setVisible(self::GUEST_VISIBLE);
        }
        if ($this->relationLoaded('order') && $this->order) {
            $this->order->setVisible(['id', 'order_number', 'order_date', 'created_at', 'status', 'total_amount', 'items']);
        }

        return $this->makeHidden(self::STAFF_ONLY);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(EcommerceOrder::class, 'order_number', 'order_number');
    }

    public function disputeType()
    {
        return $this->belongsTo(EcommerceDisputeType::class, 'dispute_type_id');
    }

    public function messages()
    {
        return $this->hasMany(EcommerceDisputeMessage::class, 'ecommerce_dispute_id')->oldest();
    }

    public function activities()
    {
        return $this->hasMany(EcommerceDisputeActivity::class, 'ecommerce_dispute_id');
    }
}
