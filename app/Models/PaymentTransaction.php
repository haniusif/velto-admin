<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CAPTURED = 'captured';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REFUNDED = 'refunded';

    /** Captured, but returned as wallet credit because it could not be used. */
    public const SETTLEMENT_WALLET = 'wallet_credit';

    protected $fillable = [
        'customer_id',
        'appointment_id',
        'customer_package_id',
        'gateway',
        'purpose',
        'action',
        'status',
        'settlement',
        'amount',
        'currency',
        'track_id',
        'payment_id',
        'trans_id',
        'ref',
        'result_code',
        'error_code',
        'error_text',
        'response_payload',
        'check_count',
        'next_check_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'response_payload' => 'array',
        'next_check_at' => 'datetime',
    ];

    /** Started since $cutoff and not answered yet. */
    public function scopeOpenSince(Builder $query, \DateTimeInterface $cutoff): void
    {
        $query->where('status', self::STATUS_PENDING)->where('created_at', '>=', $cutoff);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerPackage(): BelongsTo
    {
        return $this->belongsTo(CustomerPackage::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
