<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Services\ARB\ArbGateway;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Payments\PaymentSettler;
use App\Services\Payments\PaymentVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;

/**
 * Public ARB/Neoleap callbacks. These are hit by the bank, not the app, so
 * they carry no customer token. The app's WebView watches for navigation to
 * `/payments/arb/done` to know the flow finished, then re-fetches the booking.
 */
class PaymentController extends Controller
{
    public function __construct(
        private readonly ArbGateway $arb,
        private readonly NotificationDispatcher $notifications,
        private readonly PaymentSettler $settler,
        private readonly PaymentVerifier $verifier,
    ) {
    }

    /** responseURL — final redirect for a completed (success/declined) transaction. */
    public function callback(Request $request): Response
    {
        $status = $this->handleRedirect($request);

        return $this->doneRedirect($status);
    }

    /** errorURL — gateway/processing error before a result was reached. */
    public function error(Request $request): Response
    {
        $this->handleRedirect($request, forceFailure: true);

        return $this->doneRedirect('failed');
    }

    /** Webhook — server-to-server notification (reliable channel). Idempotent. */
    public function webhook(Request $request): JsonResponse
    {
        $trandata = $request->input('trandata')
            ?? data_get($request->input('payLoad'), 'trandata');

        try {
            if ($trandata) {
                $this->settler->apply($this->arb->parseFinalResponse($trandata));
            } else {
                $this->askAboutWebhookPayload($request->all());
            }
        } catch (\Throwable $e) {
            Log::warning('ARB webhook processing failed', ['error' => $e->getMessage()]);

            return response()->json(['received' => true]); // ack to avoid retries storm
        }

        return response()->json(['received' => true]);
    }

    /**
     * Terminal page the in-app WebView detects to close and refresh.
     *
     * When the payment was started from the website, the site sets a
     * `velto_web_pay` cookie (same domain) before sending the browser to the
     * bank; here that cookie routes the customer back to the site's result
     * page instead of the app-oriented stub.
     */
    public function done(Request $request): Response|RedirectResponse
    {
        $status = $request->query('status', 'unknown');

        if ($web = $request->cookie('velto_web_pay')) {
            [$kind, $id] = array_pad(explode(':', (string) $web, 2), 2, '');

            return redirect('/book/done?'.http_build_query([
                'status' => $status,
                'kind' => in_array($kind, ['booking', 'plan', 'wallet'], true) ? $kind : 'booking',
                'appointment' => (int) $id,
            ]))->withoutCookie('velto_web_pay');
        }

        return response(
            "<!doctype html><html><head><meta charset=\"utf-8\"><title>Payment {$status}</title></head>".
            "<body>Payment {$status}. You can return to the app.</body></html>"
        )->header('Content-Type', 'text/html');
    }

    // --- internals -------------------------------------------------------

    private function handleRedirect(Request $request, bool $forceFailure = false): string
    {
        $trandata = $request->input('trandata');

        try {
            if (! $trandata) {
                return 'failed';
            }
            $parsed = $this->arb->parseFinalResponse($trandata);
            if ($forceFailure) {
                $parsed['captured'] = false;
            }
            $this->settler->apply($parsed);

            return $parsed['captured'] ? 'success' : 'failed';
        } catch (\Throwable $e) {
            Log::warning('ARB callback processing failed', ['error' => $e->getMessage()]);

            return 'failed';
        }
    }



    /**
     * A plain payload carries nothing that proves the bank sent it, and this
     * URL is public: believing it would let anyone mark a payment as captured.
     * It is only a hint about which payment to ask the bank about.
     */
    private function askAboutWebhookPayload(array $payload): void
    {
        $row = data_get($payload, 'payLoad', $payload);

        foreach (['payment_id' => 'paymentId', 'track_id' => 'trackId'] as $column => $field) {
            $reference = is_array($row) ? ($row[$field] ?? null) : null;

            if (! is_scalar($reference) || blank($reference)) {
                continue;
            }

            $payment = PaymentTransaction::where($column, (string) $reference)
                ->where('status', PaymentTransaction::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($payment) {
                $this->verifier->verify($payment);

                return;
            }
        }
    }

    private function doneRedirect(string $status): Response
    {
        $base = rtrim((string) config('services.arb.callback_base'), '/');

        return redirect("{$base}/api/v1/payments/arb/done?status={$status}");
    }
}
