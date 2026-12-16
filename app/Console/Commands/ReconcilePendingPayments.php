<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\PaymentTransaction;
use App\Services\ARB\ArbGateway;
use App\Services\ARB\ArbUnreachableException;
use App\Services\Payments\PaymentVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Finds payments the bank captured whose redirect and webhook both went
 * missing. Without it the customer has paid and has no booking, and looks
 * exactly like someone who walked away from the payment page.
 *
 * Neoleap has no "list transactions since" call — inquiry is by identifier
 * only (spec Q6) — so this asks about our own pending rows one at a time.
 *
 * Newest first, and each row less and less often until it is left alone. It
 * used to take the oldest hundred every time; abandoned payments never leave
 * that list, so once there were more than a hundred the recent ones were never
 * checked, and the bank was sent thousands of pointless inquiries a day.
 *
 * Settling goes through PaymentSettler, the same path the callback uses, and
 * is idempotent, so this can race the webhook.
 */
class ReconcilePendingPayments extends Command
{
    /** Minutes to wait after each check that finds nothing; then stop asking. */
    private const BACKOFF = [30, 60, 180, 720, 1440];

    protected $signature = 'payments:reconcile
                            {--minutes= : Only rows older than this many minutes (default: the booking grace window)}
                            {--limit=20 : Most rows to check in one run}
                            {--all : Ignore the back-off and ask about every pending row}
                            {--dry-run : Report what would change without changing it}';

    protected $description = 'Ask the gateway about pending payments and settle any it reports as captured';

    public function handle(ArbGateway $arb, PaymentVerifier $verifier): int
    {
        if (! $arb->isConfigured()) {
            $this->warn('Gateway is not configured — nothing to reconcile.');

            return self::SUCCESS;
        }

        // Younger than the grace window the customer may still be on the bank's
        // page, and the redirect is about to settle it properly.
        $minutes = (int) ($this->option('minutes')
            ?? AppSetting::get('booking.pending_grace_minutes', '30'));

        $dryRun = (bool) $this->option('dry-run');

        $pending = PaymentTransaction::query()
            ->where('status', PaymentTransaction::STATUS_PENDING)
            ->where('amount', '>', 0)
            ->where('created_at', '<', now()->subMinutes(max(1, $minutes)))
            // Nothing to ask about without an identifier the bank knows.
            ->where(fn ($q) => $q->whereNotNull('payment_id')->orWhereNotNull('track_id'))
            ->unless($this->option('all'), fn ($q) => $q
                ->where('check_count', '<=', count(self::BACKOFF))
                ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now())))
            ->latest('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        if ($pending->isEmpty()) {
            $this->info('No pending payments due for a check.');

            return self::SUCCESS;
        }

        $captured = $failed = $unknown = $errors = 0;

        foreach ($pending as $payment) {
            try {
                $outcome = $verifier->verify($payment, $dryRun);
            } catch (ArbUnreachableException $e) {
                // The line is down, so every other row would fail the same way.
                $errors++;
                Log::warning('[reconcile] bank unreachable, stopping this run', ['error' => $e->getMessage()]);
                break;
            } catch (\Throwable $e) {
                // One failed lookup must not stop the sweep.
                $errors++;
                Log::warning('[reconcile] inquiry failed', [
                    'payment' => $payment->id,
                    'error' => $e->getMessage(),
                ]);
                $this->postpone($payment, $dryRun);

                continue;
            }

            if ($outcome === PaymentVerifier::UNKNOWN) {
                $unknown++;
                $this->postpone($payment, $dryRun);
            } elseif ($outcome === PaymentVerifier::CAPTURED) {
                $captured++;
                $this->warn("  #{$payment->id} was CAPTURED at the bank but still pending here".
                    ($dryRun ? ' (dry run)' : ' — settled'));

                Log::warning('[reconcile] captured payment had not been settled', [
                    'payment' => $payment->id,
                    'appointment' => $payment->appointment_id,
                    'amount' => (float) $payment->amount,
                ]);
            } else {
                $failed++;
                $this->line("  #{$payment->id} declined at the bank".($dryRun ? ' (dry run)' : ' — closed'));
            }
        }

        $this->info(sprintf(
            'Checked %d: %d captured, %d declined, %d unknown to the bank, %d lookup errors.%s',
            $captured + $failed + $unknown + $errors, $captured, $failed, $unknown, $errors, $dryRun ? ' (dry run)' : ''
        ));

        return self::SUCCESS;
    }

    private function postpone(PaymentTransaction $payment, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        $wait = self::BACKOFF[min($payment->check_count, count(self::BACKOFF) - 1)];

        // Not an answer from the bank, so `updated_at` keeps meaning "settled at".
        PaymentTransaction::withoutTimestamps(fn () => $payment->update([
            'check_count' => $payment->check_count + 1,
            'next_check_at' => now()->addMinutes($wait),
        ]));
    }
}
