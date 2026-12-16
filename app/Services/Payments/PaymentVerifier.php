<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;
use App\Services\ARB\ArbGateway;

/** Asks the bank what really happened to one payment and settles the answer. */
class PaymentVerifier
{
    public const CAPTURED = 'captured';
    public const DECLINED = 'declined';

    /** The bank has no record: the customer never entered a card. */
    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly ArbGateway $arb,
        private readonly PaymentSettler $settler,
    ) {}

    /** @throws \App\Services\ARB\ArbException when the bank gives no usable answer */
    public function verify(PaymentTransaction $payment, bool $dryRun = false): string
    {
        $result = $this->arb->inquire([
            'track_id' => $payment->track_id,
            'payment_id' => $payment->payment_id,
            'trans_id' => $payment->trans_id,
            'amount' => (float) $payment->amount,
        ]);

        if (! ($result['found'] ?? false)) {
            return self::UNKNOWN;
        }

        if (! $dryRun) {
            $this->settler->apply($result, $payment);
        }

        return ($result['captured'] ?? false) ? self::CAPTURED : self::DECLINED;
    }
}
