<?php

namespace App\Models;

use App\Support\BookingTime;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_ON_THE_WAY = 'on_the_way';
    public const STATUS_ARRIVED = 'arrived';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    /** How close to the slot a customer may still cancel their own booking. */
    public const CANCELLATION_CUTOFF_HOURS = 4;

    /** Statuses that count as "upcoming" (still actionable). */
    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CONFIRMED,
        self::STATUS_ON_THE_WAY,
        self::STATUS_ARRIVED,
        self::STATUS_IN_PROGRESS,
    ];

    protected $fillable = [
        'customer_id',
        'worker_id',
        'vehicle_id',
        'wash_package_id',
        'customer_package_id',
        'promo_code_id',
        'time_slot_id',
        'wallet_transaction_id',
        'status',
        'scheduled_at',
        'address_label',
        'latitude',
        'longitude',
        'area_id',
        'zone_id',
        'service_name',
        'service_name_ar',
        'vehicle_label',
        'add_ons',
        'base_price',
        'addons_total',
        'discount_total',
        'total_price',
        'payment_method',
        'payment_status',
        'notes',
        'cancelled_at',
        'completed_at',
        'accepted_at',
        'started_at',
        'arrived_at',
        'work_started_at',
        'dispatch_state',
        'dispatch_strategy',
        'auto_dispatch',
        'assignment_locked',
        'dispatch_attempts',
        'last_offer_id',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'started_at' => 'datetime',
        'arrived_at' => 'datetime',
        'work_started_at' => 'datetime',
        'add_ons' => 'array',
        'latitude' => 'float',
        'longitude' => 'float',
        'base_price' => 'decimal:2',
        'addons_total' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'total_price' => 'decimal:2',
        'auto_dispatch' => 'boolean',
        'assignment_locked' => 'boolean',
        'dispatch_attempts' => 'integer',
    ];

    protected static function booted(): void
    {
        // A promo code is redeemed the moment a booking carrying one exists.
        // Done here rather than in each controller because wallet, card and
        // plan bookings all create appointments by different routes, and a
        // path that forgot to record the redemption would hand out an
        // unlimited code.
        // Who did what, for the order's timeline. Hooked here, not in each
        // controller, so no path that touches a booking can skip it.
        static::created(fn (Appointment $appointment) => AppointmentActivity::recordCreated($appointment));
        static::updated(fn (Appointment $appointment) => AppointmentActivity::recordUpdated($appointment));

        static::created(function (Appointment $appointment): void {
            if ($appointment->promo_code_id === null) {
                return;
            }

            PromoCodeRedemption::create([
                'promo_code_id' => $appointment->promo_code_id,
                'customer_id' => $appointment->customer_id,
                'appointment_id' => $appointment->id,
                'amount' => (float) $appointment->discount_total,
            ]);

            PromoCode::whereKey($appointment->promo_code_id)->increment('used_count');
        });

        static::saved(function (Appointment $appointment): void {
            // (1) A worker was (re)assigned — fan out the "assigned" notification
            // via the dispatch notification layer (was inline here previously).
            if ($appointment->wasChanged('worker_id') && $appointment->worker_id !== null) {
                event(new \App\Events\WorkerAssigned($appointment));
            }

            // (2) A newly-confirmed, still-unassigned job enters the engine. This
            // is the single auto-dispatch chokepoint — wallet create, card-payment
            // settle, reschedule, and admin edits all pass through here. RunDispatch
            // is idempotent, so a redundant fire is harmless.
            $becameConfirmed = $appointment->wasRecentlyCreated
                ? $appointment->status === self::STATUS_CONFIRMED
                : $appointment->wasChanged('status') && $appointment->status === self::STATUS_CONFIRMED;

            if ($becameConfirmed
                && $appointment->worker_id === null
                && $appointment->auto_dispatch
                && ! $appointment->assignment_locked) {
                \App\Jobs\RunDispatch::dispatch($appointment->id)->afterCommit();
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function paymentTransactions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function washPackage(): BelongsTo
    {
        return $this->belongsTo(WashPackage::class);
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(TimeSlot::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function offers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AssignmentOffer::class);
    }

    // --- dispatch helpers ------------------------------------------------

    /** Whether the engine may (re)dispatch this job right now. */
    public function needsDispatch(): bool
    {
        return $this->worker_id === null
            && $this->auto_dispatch
            && ! $this->assignment_locked
            && in_array($this->status, self::ACTIVE_STATUSES, true)
            && ! $this->hasPendingOffer();
    }

    public function hasPendingOffer(): bool
    {
        return $this->offers()
            ->where('status', AssignmentOffer::STATUS_OFFERED)
            ->exists();
    }

    /** Workers who already rejected/expired an offer for this job — excluded from re-dispatch. */
    public function declinedWorkerIds(): array
    {
        return $this->offers()
            ->whereIn('status', [AssignmentOffer::STATUS_REJECTED, AssignmentOffer::STATUS_EXPIRED])
            ->pluck('worker_id')
            ->unique()
            ->all();
    }

    protected function isUpcoming(): Attribute
    {
        return Attribute::get(
            fn (): bool => in_array($this->status, self::ACTIVE_STATUSES, true)
        );
    }

    public function review(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(AppointmentReview::class);
    }

    /** A finished job the customer hasn't rated yet. */
    public function canReview(): bool
    {
        return $this->status === self::STATUS_COMPLETED
            && $this->review === null;
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * Hand the code back when a booking is cancelled — the customer never got
     * the service, so the use shouldn't count against them.
     */
    public function releasePromoCode(): void
    {
        if ($this->promo_code_id === null) {
            return;
        }

        $deleted = PromoCodeRedemption::where('appointment_id', $this->id)->delete();

        if ($deleted > 0) {
            PromoCode::whereKey($this->promo_code_id)
                ->where('used_count', '>', 0)
                ->decrement('used_count');
        }
    }

    public function customerPackage(): BelongsTo
    {
        return $this->belongsTo(CustomerPackage::class);
    }

    /** Paid for with a plan visit rather than money. */
    public function isPackageCovered(): bool
    {
        return $this->payment_method === 'package' && $this->customer_package_id !== null;
    }

    /** Can be cancelled/rescheduled only while still active and in the future. */
    public function isActionable(): bool
    {
        $at = $this->scheduledInstant();

        return in_array($this->status, self::ACTIVE_STATUSES, true)
            && $at !== null
            && $at->isFuture();
    }

    /**
     * A customer may cancel only while the booking is still more than
     * CANCELLATION_CUTOFF_HOURS from its slot. Closer than that the specialist
     * is already being routed, so a cancellation costs a wasted trip — those
     * go through support instead.
     */
    public function canCancel(): bool
    {
        $at = $this->scheduledInstant();

        return in_array($this->status, self::ACTIVE_STATUSES, true)
            && $at !== null
            && $at->isAfter(now()->addHours(self::CANCELLATION_CUTOFF_HOURS));
    }

    /**
     * scheduled_at as a real instant.
     *
     * The column holds Riyadh wall-clock digits stored naively, and the app
     * timezone is UTC, so comparing it to now() directly placed every booking
     * three hours later than it is. The cancellation window and the reschedule
     * guard therefore disagreed with the time the customer was looking at.
     */
    public function scheduledInstant(): ?\Carbon\CarbonInterface
    {
        return $this->scheduled_at === null
            ? null
            : BookingTime::slotInstant(
                $this->scheduled_at->toDateString(),
                $this->scheduled_at->format('H:i:s'),
            );
    }

    /**
     * A card booking left pending because payment was never completed (the
     * customer abandoned the hosted page). Its slot is still held, so payment
     * can be retried while the slot is in the future.
     */
    public function canPay(): bool
    {
        return $this->status === self::STATUS_PENDING
            && $this->payment_method !== 'wallet'
            && $this->payment_status === 'pending'
            && $this->scheduled_at !== null
            && $this->scheduled_at->isFuture();
    }

    // --- worker job lifecycle -------------------------------------------

    /** Worker may acknowledge an assigned, still-active job once. */
    public function workerCanAccept(): bool
    {
        return $this->worker_id !== null
            && $this->accepted_at === null
            && in_array($this->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true);
    }

    /** Worker may set out once the job is accepted and not yet started. */
    public function workerCanStart(): bool
    {
        return $this->worker_id !== null
            && $this->accepted_at !== null
            && $this->started_at === null
            && in_array($this->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true);
    }

    /** Worker may mark arrival once on the way. */
    public function workerCanArrive(): bool
    {
        return $this->worker_id !== null
            && $this->arrived_at === null
            && $this->status === self::STATUS_ON_THE_WAY;
    }

    /** Worker may begin the work (starts the timer) once arrived on-site. */
    public function workerCanStartWork(): bool
    {
        return $this->worker_id !== null
            && $this->work_started_at === null
            && $this->status === self::STATUS_ARRIVED;
    }

    /** Worker may complete a job once the work is in progress. */
    public function workerCanComplete(): bool
    {
        return $this->worker_id !== null
            && $this->status === self::STATUS_IN_PROGRESS;
    }
}
