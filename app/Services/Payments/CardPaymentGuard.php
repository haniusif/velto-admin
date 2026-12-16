<?php

namespace App\Services\Payments;

use App\Models\Customer;
use App\Services\ARB\GatewayHealth;
use Illuminate\Http\JsonResponse;

/**
 * What a customer is told when a card payment cannot start. The apps already in
 * the stores show `message` as it arrives, so it is sent in their language.
 */
class CardPaymentGuard
{
    public function __construct(private readonly GatewayHealth $health) {}

    /** A refusal while the bank is unreachable, before anything is created. */
    public function unavailable(?Customer $customer): ?JsonResponse
    {
        if (! $this->health->isDown()) {
            return null;
        }

        return response()->json([
            'message' => $this->arabic($customer)
                ? 'الدفع الإلكتروني متوقف مؤقتاً. لم يُخصم منك أي مبلغ. حاول لاحقاً.'
                : 'Online payment is temporarily unavailable. You have not been charged. Please try again later.',
            'code' => 'card_payment_unavailable',
        ], 503);
    }

    /** The bank refused, or failed to answer, the request for a payment page. */
    public function couldNotStart(?Customer $customer): JsonResponse
    {
        return response()->json([
            'message' => $this->arabic($customer)
                ? 'تعذّر بدء الدفع الإلكتروني. لم يُخصم منك أي مبلغ. حاول مرة أخرى.'
                : 'Could not start card payment. You have not been charged. Please try again.',
            'code' => 'card_payment_failed_to_start',
        ], 502);
    }

    private function arabic(?Customer $customer): bool
    {
        return ($customer?->preferred_language ?? 'ar') === 'ar';
    }
}
