<?php

namespace App\Console\Commands;

use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentSettler;
use Illuminate\Console\Command;

/**
 * Before December 2026 a payment captured after its booking was cancelled was
 * recorded and then ignored. This finds those and puts them right.
 *
 * Reports only, unless --apply is given: some may have been refunded by hand in
 * the bank's portal, which nothing here can see.
 */
class RepairCapturedPayments extends Command
{
    protected $signature = 'payments:repair-captured
                            {--payment=* : Only these payment ids}
                            {--apply : Make the changes}';

    protected $description = 'Find captured payments that bought nothing and mark the booking paid or credit the wallet';

    public function handle(PaymentSettler $settler): int
    {
        $apply = (bool) $this->option('apply');

        $payments = PaymentTransaction::query()
            ->where('status', PaymentTransaction::STATUS_CAPTURED)
            ->whereNull('settlement')
            ->when($this->option('payment'), fn ($q, $ids) => $q->whereKey($ids))
            ->whereHas('appointment', fn ($q) => $q->where('payment_status', 'pending'))
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($payments as $payment) {
            if ($outcome = $settler->repair($payment, dryRun: ! $apply)) {
                $rows[] = [$payment->id, $payment->appointment_id, $payment->customer_id, $payment->amount, $outcome];
            }
        }

        if ($rows === []) {
            $this->info('Nothing to repair.');

            return self::SUCCESS;
        }

        $this->table(['Payment', 'Booking', 'Customer', 'SAR', 'Action'], $rows);
        $this->info($apply ? 'Done.' : 'Nothing changed. Check the bank portal for manual refunds, then add --apply.');

        return self::SUCCESS;
    }
}
