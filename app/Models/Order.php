<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    // Lifecycle status
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const PROCESSING = 'processing';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const COMPLETED = 'completed';
    public const ON_HOLD = 'on_hold';
    public const CANCELLED = 'cancelled';
    public const FAILED = 'failed';
    public const REFUNDED = 'refunded';

    // Payment status
    public const UNPAID = 'unpaid';
    public const PENDING_VERIFICATION = 'pending_verification';
    public const PAID = 'paid';
    public const PARTIALLY_PAID = 'partially_paid';
    public const PAYMENT_FAILED = 'failed';
    public const PARTIALLY_REFUNDED = 'partially_refunded';
    public const PAYMENT_REFUNDED = 'refunded';

    // Fulfillment status
    public const UNFULFILLED = 'unfulfilled';
    public const PARTIALLY_FULFILLED = 'partially_fulfilled';
    public const FULFILLED = 'fulfilled';
    public const RETURNED = 'returned';

    public const STATUSES = [self::PENDING, self::CONFIRMED, self::PROCESSING, self::SHIPPED, self::DELIVERED, self::COMPLETED, self::ON_HOLD, self::CANCELLED, self::FAILED, self::REFUNDED];

    /** Allowed lifecycle transitions (state machine). */
    public const TRANSITIONS = [
        self::PENDING => [self::CONFIRMED, self::CANCELLED, self::FAILED, self::ON_HOLD],
        self::CONFIRMED => [self::PROCESSING, self::SHIPPED, self::CANCELLED, self::ON_HOLD, self::REFUNDED],
        self::PROCESSING => [self::SHIPPED, self::CANCELLED, self::ON_HOLD, self::REFUNDED],
        self::ON_HOLD => [self::PENDING, self::CONFIRMED, self::PROCESSING, self::CANCELLED],
        self::SHIPPED => [self::DELIVERED, self::REFUNDED],
        self::DELIVERED => [self::COMPLETED, self::REFUNDED],
        self::COMPLETED => [self::REFUNDED],
        self::FAILED => [self::PENDING, self::CANCELLED],
        self::CANCELLED => [],
        self::REFUNDED => [],
    ];

    protected $guarded = [];

    protected $hidden = ['public_token'];

    protected function casts(): array
    {
        return [
            'shipping_address' => 'array',
            'billing_address' => 'array',
            'shipping_method' => 'array',
            'discount_snapshot' => 'array',
            'reserved_until' => 'datetime',
            'placed_at' => 'datetime',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'exchange_rate' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function canTransitionTo(string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, [self::CANCELLED, self::REFUNDED], true);
    }

    public function balanceDue(): int
    {
        return max(0, $this->total - $this->amount_paid);
    }
}
