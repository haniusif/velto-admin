<?php

namespace App\Services\Payments;

use App\Models\Appointment;
use App\Models\AppointmentActivity;
use App\Models\CustomerPackage;
use App\Models\PaymentTransaction;
use App\Models\TimeSlot;
use App\Models\WalletTransaction;
use App\Services\Notifications\AdminAlerts;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns a verdict from the bank into its consequences: the transaction row, the
 * booking, the plan, the wallet and the customer's notification.
 *
 * The only place that does so. The redirect, the webhook, the app's own check
 * and the reconciliation sweep all come through here; when the app's check had
 * its own copy, it confirmed a plan's first visit without activating the plan.
 *
 * The rule: captured money always buys something or goes back. It confirms the
 * booking, and if it cannot, it becomes wallet credit and the team is told.
 *
 * Idempotent by design: the transaction row is locked and one already captured
 * is left alone, so every channel can report the same payment.
 */
class PaymentSettler
{
    public function __construct(private readonly NotificationDispatcher $notifications) {}

    /**
     * @param  array{payment_id:?string, track_id:?string, trans_id:?string, ref:?string,
     *               result:?string, amt:mixed, captured:bool, raw:mixed}  $parsed
     * @param  PaymentTransaction|null  $known  the row, when the caller asked about a specific one
     */
    public function apply(array $parsed, ?PaymentTransaction $known = null): void
    {
        $id = $known?->id ?? $this->locate($parsed);

        if ($id === null) {
            if ($parsed['captured'] ?? false) {
                Log::error('[payments] captured payment matches no transaction', [
                    'payment_id' => $parsed['payment_id'] ?? null,
                    'track_id' => $parsed['track_id'] ?? null,
                ]);
            }

            return;
        }

        // Alerts and pushes wait until the money is safely recorded.
        $after = [];

        DB::transaction(function () use ($id, $parsed, &$after) {
            $payment = PaymentTransaction::lockForUpdate()->find($id);

            if (! $payment || in_array($payment->status, [
                PaymentTransaction::STATUS_CAPTURED,
                PaymentTransaction::STATUS_REFUNDED,
            ], true)) {
                return;
            }

            $payment->update([
                'status' => $parsed['captured'] ? PaymentTransaction::STATUS_CAPTURED : PaymentTransaction::STATUS_FAILED,
                'trans_id' => $parsed['trans_id'] ?? $payment->trans_id,
                'ref' => $parsed['ref'] ?? $payment->ref,
                'result_code' => $parsed['result'] ?? null,
                'response_payload' => $parsed['raw'] ?? null,
            ]);

            $parsed['captured']
                ? $this->captured($payment, $after)
                : $this->declined($payment);
        });

        foreach ($after as $callback) {
            $callback();
        }
    }

    /**
     * Give a payment captured before this class handled late captures what it
     * should have had then. Returns what was done, or null if nothing is owed.
     */
    public function repair(PaymentTransaction $payment, bool $dryRun = true): ?string
    {
        $after = [];

        $outcome = DB::transaction(function () use ($payment, $dryRun, &$after) {
            $payment = PaymentTransaction::lockForUpdate()->find($payment->id);
            $appointment = $payment?->appointment_id
                ? Appointment::lockForUpdate()->find($payment->appointment_id)
                : null;

            if (! $appointment
                || $payment->status !== PaymentTransaction::STATUS_CAPTURED
                || $payment->settlement !== null
                || $appointment->payment_status !== 'pending'
                || $appointment->status === Appointment::STATUS_PENDING) {
                return null;
            }

            if ($appointment->status !== Appointment::STATUS_CANCELLED) {
                if (! $dryRun) {
                    $appointment->update(['payment_status' => 'paid']);
                }

                return 'mark booking paid';
            }

            if (! $dryRun) {
                $this->creditWallet($payment, $appointment, 'booking was already cancelled', $after);
            }

            return 'credit wallet';
        });

        foreach ($after as $callback) {
            $callback();
        }

        return $outcome;
    }

    /** Never guess: with no identifier there is no transaction to speak of. */
    private function locate(array $parsed): ?int
    {
        foreach (['payment_id', 'track_id'] as $column) {
            if (filled($parsed[$column] ?? null)) {
                return PaymentTransaction::where($column, $parsed[$column])->latest('id')->value('id');
            }
        }

        return null;
    }

    private function captured(PaymentTransaction $payment, array &$after): void
    {
        if ($payment->purpose === 'wallet_topup') {
            // Credit the wallet (the create() hook increments wallet_balance).
            $payment->customer?->walletTransactions()->create([
                'kind' => WalletTransaction::KIND_TOP_UP,
                'amount' => (float) $payment->amount,
                'note' => 'Wallet top-up (card)',
            ]);

            return;
        }

        // Order matters: a plan bought together with its first visit must be
        // activated BEFORE the booking is confirmed, because confirming spends
        // a visit and an inactive plan has none to give.
        $plan = null;
        if ($payment->purpose === 'package_purchase') {
            $plan = $payment->customer_package_id
                ? CustomerPackage::lockForUpdate()->find($payment->customer_package_id)
                : null;

            // Never paid for is the only way a plan is open to being bought:
            // still waiting, or given up on before the bank's answer arrived.
            if (! $plan || $plan->payment_status === 'paid' || $this->boughtAgain($plan)) {
                $this->creditWallet($payment, null, 'plan was no longer waiting for payment', $after);

                return;
            }

            // Start the validity window now, not at purchase — a card plan must
            // not count down while the customer is on the hosted page.
            $plan->loadMissing('washPackage');
            $plan->activate();
        }

        $appointment = $payment->appointment_id
            ? Appointment::lockForUpdate()->find($payment->appointment_id)
            : null;

        if (! $appointment) {
            if (! $plan) {
                $this->creditWallet($payment, null, 'booking no longer exists', $after);
            }

            return;
        }

        $reason = match (true) {
            $appointment->status === Appointment::STATUS_PENDING => null,
            $appointment->payment_status !== 'pending' => 'booking was already settled',
            $appointment->status !== Appointment::STATUS_CANCELLED => null,
            $this->cancelledByPerson($appointment) => 'booking was already cancelled',
            ! $appointment->scheduledInstant()?->isFuture() => 'appointment time has passed',
            $this->rebooked($appointment) => 'customer booked again',
            default => null,
        };

        $reason ??= $this->confirm($appointment);

        if ($reason === null) {
            $after[] = fn () => $this->notifications->customerBooked($appointment);

            return;
        }

        // The plan was bought and is usable; only its first visit fell through.
        // The plan's price stands, so only add-ons on that visit are owed back.
        $owed = $plan ? (float) $appointment->total_price : (float) $payment->amount;
        if ($owed > 0) {
            $this->creditWallet($payment, $appointment, $reason, $after, $owed);
        } elseif ($appointment->status === Appointment::STATUS_PENDING) {
            $appointment->update(['status' => Appointment::STATUS_CANCELLED, 'cancelled_at' => now()]);
        }
    }

    private function declined(PaymentTransaction $payment): void
    {
        // A plan that was never paid for is dead — nothing to release, since
        // visits only become spendable on capture. Its first booking goes with
        // it: there is no plan left to draw a visit from.
        if ($payment->purpose === 'package_purchase') {
            $payment->customerPackage()
                ->where('status', CustomerPackage::STATUS_PENDING)
                ->update(['payment_status' => 'failed', 'status' => CustomerPackage::STATUS_CANCELLED]);
        }

        $appointment = $payment->appointment_id
            ? Appointment::lockForUpdate()->find($payment->appointment_id)
            : null;

        if ($appointment?->status !== Appointment::STATUS_PENDING) {
            return;
        }

        // The customer tried again and that attempt is still open. This answer
        // is about the old one and must not pull the booking from under them.
        $retrying = PaymentTransaction::where('appointment_id', $appointment->id)
            ->where('id', '>', $payment->id)
            ->where('status', PaymentTransaction::STATUS_PENDING)
            ->exists();

        if (! $retrying) {
            // No slot to free: a seat is only consumed on capture.
            $appointment->update(['status' => Appointment::STATUS_CANCELLED, 'cancelled_at' => now()]);
        }
    }

    /**
     * Take the seat, and the plan visit if it is a plan booking, then confirm.
     * Returns why not when either ran out while the customer was paying.
     */
    private function confirm(Appointment $appointment): ?string
    {
        // Staff already brought it back and a worker may be on the job: the
        // payment is all that was missing.
        if (! in_array($appointment->status, [Appointment::STATUS_PENDING, Appointment::STATUS_CANCELLED], true)) {
            $appointment->update(['payment_status' => 'paid']);

            return null;
        }

        $slot = $appointment->time_slot_id
            ? TimeSlot::lockForUpdate()->find($appointment->time_slot_id)
            : null;

        if ($slot && $slot->booked_count >= $slot->capacity) {
            return 'time slot no longer available';
        }

        if ($appointment->isPackageCovered()) {
            $plan = CustomerPackage::lockForUpdate()->find($appointment->customer_package_id);

            if (! $plan || ! $plan->isUsable()) {
                return 'plan no longer usable';
            }

            // Spent here and not at creation, so an abandoned payment never
            // costs the customer a visit.
            $plan->increment('visits_used');
        }

        $slot?->increment('booked_count');
        $appointment->update([
            'status' => Appointment::STATUS_CONFIRMED,
            'payment_status' => 'paid',
            'cancelled_at' => null,
        ]);

        return null;
    }

    private function creditWallet(
        PaymentTransaction $payment,
        ?Appointment $appointment,
        string $reason,
        array &$after,
        ?float $amount = null,
    ): void {
        $amount ??= (float) $payment->amount;

        $payment->customer?->walletTransactions()->create([
            'kind' => WalletTransaction::KIND_REFUND,
            'amount' => $amount,
            'note' => $appointment
                ? "Refund — booking #{$appointment->id}: {$reason}"
                : "Refund — payment #{$payment->id}: {$reason}",
        ]);

        // A part credit (a plan's add-ons) leaves the plan's own price on the
        // card, so the row as a whole is not marked as returned.
        if ($amount >= (float) $payment->amount) {
            $payment->update(['settlement' => PaymentTransaction::SETTLEMENT_WALLET]);
        }

        // A second payment for a booking that is already paid says nothing
        // about the booking itself.
        if ($appointment && $appointment->payment_status === 'pending') {
            $appointment->update([
                'status' => Appointment::STATUS_CANCELLED,
                'payment_status' => 'refunded',
                'cancelled_at' => $appointment->cancelled_at ?? now(),
            ]);
        }

        Log::warning('[payments] captured payment returned to wallet', [
            'payment' => $payment->id,
            'appointment' => $appointment?->id,
            'amount' => $amount,
            'reason' => $reason,
        ]);

        $after[] = function () use ($payment, $appointment, $amount, $reason) {
            $this->notifications->customerRefundedToWallet($payment, $appointment, $amount);
            AdminAlerts::paymentReturnedToWallet($payment, $appointment, $amount, $reason);
        };
    }

    /** A person cancelling meant it; the clean-up job and the gateway did not. */
    private function cancelledByPerson(Appointment $appointment): bool
    {
        $last = AppointmentActivity::where('appointment_id', $appointment->id)
            ->where('event', AppointmentActivity::EVENT_STATUS_CHANGED)
            ->latest('id')
            ->first();

        return $last !== null && $last->actor_type !== AppointmentActivity::ACTOR_SYSTEM;
    }

    /** The customer gave up waiting and made the same booking again. */
    private function rebooked(Appointment $appointment): bool
    {
        return Appointment::where('customer_id', $appointment->customer_id)
            ->where('id', '>', $appointment->id)
            ->whereDate('scheduled_at', $appointment->scheduled_at)
            ->whereNotIn('status', [Appointment::STATUS_PENDING, Appointment::STATUS_CANCELLED])
            ->exists();
    }

    /** The same plan bought and paid for after this attempt. */
    private function boughtAgain(CustomerPackage $plan): bool
    {
        return $plan->status === CustomerPackage::STATUS_CANCELLED
            && CustomerPackage::where('customer_id', $plan->customer_id)
                ->where('wash_package_id', $plan->wash_package_id)
                ->where('id', '>', $plan->id)
                ->where('payment_status', 'paid')
                ->exists();
    }
}
