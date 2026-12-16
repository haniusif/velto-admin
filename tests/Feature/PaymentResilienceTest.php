<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\CustomerPackage;
use App\Models\PaymentTransaction;
use App\Models\PromoCode;
use App\Models\TimeSlot;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WashPackage;
use App\Services\ARB\ArbGateway;
use App\Services\ARB\ArbUnreachableException;
use App\Services\ARB\GatewayHealth;
use App\Services\Payments\PaymentSettler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * From a real outage and the analysis after it: the bank was unreachable for
 * days unnoticed, a customer was charged 44 SAR for a booking the system had
 * just cancelled, and recent payments were never reconciled.
 */
class PaymentResilienceTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        config(['services.arb' => array_merge(config('services.arb'), [
            'tranportal_id' => 'id', 'tranportal_password' => 'pw', 'resource_key' => str_repeat('k', 32),
            'pg_url' => 'https://bank.test/hosted', 'admin_url' => 'https://bank.test/admin', 'proxy' => null,
        ])]);

        $this->admin = User::create(['name' => 'Ops', 'email' => 'ops@velto.test', 'password' => 'secret-for-tests']);
        $this->admin->assignRole(Role::create(['name' => 'super_admin', 'guard_name' => 'web']));
        AppSetting::updateOrCreate(['key' => 'alerts.language'], ['group' => 'alerts', 'value' => 'en', 'type' => 'string']);

        $this->customer = $this->newCustomer();
    }

    private function newCustomer(): Customer
    {
        static $n = 0;

        return Customer::create([
            'name' => 'Sara', 'phone' => '+96650111'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT),
            'status' => 'active', 'city' => 'Riyadh', 'preferred_language' => 'ar', 'wallet_balance' => 0,
        ]);
    }

    private function slot(int $capacity = 3, int $booked = 0): TimeSlot
    {
        return TimeSlot::create([
            'date' => now()->addDays(2)->toDateString(), 'start_time' => '16:00:00', 'end_time' => '17:00:00',
            'capacity' => $capacity, 'booked_count' => $booked, 'is_active' => true,
        ]);
    }

    private function booking(array $attributes = []): Appointment
    {
        $slot = isset($attributes['time_slot_id']) ? null : $this->slot();

        $appointment = Appointment::create($attributes + [
            'customer_id' => $this->customer->id, 'time_slot_id' => $slot?->id,
            'status' => Appointment::STATUS_PENDING, 'scheduled_at' => now()->addDays(2)->setTime(16, 0),
            'service_name' => 'Wash', 'base_price' => 44, 'addons_total' => 0, 'discount_total' => 0, 'total_price' => 44,
            'payment_method' => 'card', 'payment_status' => 'pending', 'auto_dispatch' => false,
        ]);

        return $appointment->refresh();
    }

    private function payment(?Appointment $appointment, string $age = '-5 minutes', array $attributes = []): PaymentTransaction
    {
        $payment = PaymentTransaction::create($attributes + [
            'customer_id' => $this->customer->id, 'appointment_id' => $appointment?->id,
            'gateway' => 'arb', 'action' => 'purchase', 'purpose' => 'booking',
            'status' => PaymentTransaction::STATUS_PENDING, 'amount' => 44, 'currency' => 'SAR',
            'track_id' => 'T-'.uniqid(), 'payment_id' => 'P-'.uniqid(),
        ]);
        $payment->forceFill(['created_at' => now()->modify($age)])->save();

        return $payment->refresh();
    }

    private function answer(?PaymentTransaction $p, bool $captured = true): array
    {
        return [
            'found' => true, 'captured' => $captured, 'result' => $captured ? 'CAPTURED' : 'NOT CAPTURED',
            'trans_id' => 'TR1', 'ref' => 'R1', 'payment_id' => $p?->payment_id, 'track_id' => $p?->track_id,
            'amt' => '44.00', 'raw' => [],
        ];
    }

    private function settle(PaymentTransaction $p, bool $captured = true): void
    {
        app(PaymentSettler::class)->apply($this->answer($p, $captured));
    }

    private function wallet(): float
    {
        return (float) $this->customer->fresh()->wallet_balance;
    }

    private function bellTitles(): string
    {
        return DatabaseNotification::where('notifiable_id', $this->admin->id)->get()
            ->map(fn ($n) => $n->data['title'] ?? '')->implode('|');
    }

    private function bankIsDown(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out'));
    }

    // --- captured money always buys something or goes back ---------------

    public function test_a_payment_arriving_after_the_auto_cancel_brings_the_booking_back(): void
    {
        $booking = $this->booking();
        $payment = $this->payment($booking);
        $booking->update(['status' => Appointment::STATUS_CANCELLED, 'cancelled_at' => now()]);

        $this->settle($payment);

        $booking->refresh();
        $this->assertSame(Appointment::STATUS_CONFIRMED, $booking->status);
        $this->assertSame('paid', $booking->payment_status);
        $this->assertNull($booking->cancelled_at);
        $this->assertSame(1, $booking->timeSlot->booked_count);
        $this->assertSame(0.0, $this->wallet());
    }

    public function test_when_the_seat_is_gone_the_money_goes_to_the_wallet_and_the_team_is_told(): void
    {
        $booking = $this->booking(['time_slot_id' => $this->slot(capacity: 1, booked: 1)->id]);
        $payment = $this->payment($booking);
        $booking->update(['status' => Appointment::STATUS_CANCELLED, 'cancelled_at' => now()]);

        $this->settle($payment);
        $this->settle($payment); // the webhook repeats the redirect

        $this->assertSame(44.0, $this->wallet());
        $this->assertSame('refunded', $booking->fresh()->payment_status);
        $this->assertSame(PaymentTransaction::SETTLEMENT_WALLET, $payment->fresh()->settlement);
        $this->assertSame(1, $booking->timeSlot->fresh()->booked_count);
        $this->assertStringContainsString('returned to a wallet', $this->bellTitles());
        $this->assertDatabaseHas('customer_notifications', ['customer_id' => $this->customer->id, 'title' => 'Payment returned to your wallet']);
    }

    public function test_a_booking_the_customer_cancelled_is_not_forced_back_on_them(): void
    {
        $booking = $this->booking();
        $payment = $this->payment($booking);
        Sanctum::actingAs($this->customer, ['*'], 'customer');
        $this->postJson("/api/v1/me/appointments/{$booking->id}/cancel")->assertOk();

        $this->settle($payment);

        $this->assertSame(Appointment::STATUS_CANCELLED, $booking->fresh()->status);
        $this->assertSame(44.0, $this->wallet());
    }

    public function test_a_late_payment_does_not_bring_back_a_booking_already_made_again(): void
    {
        $old = $this->booking();
        $payment = $this->payment($old);
        $old->update(['status' => Appointment::STATUS_CANCELLED]);
        $this->booking(['time_slot_id' => $old->time_slot_id, 'status' => Appointment::STATUS_CONFIRMED, 'payment_status' => 'paid']);

        $this->settle($payment);

        $this->assertSame(Appointment::STATUS_CANCELLED, $old->fresh()->status);
        $this->assertSame(44.0, $this->wallet());
    }

    public function test_paying_twice_for_one_booking_returns_the_second_payment(): void
    {
        $booking = $this->booking();
        [$first, $second] = [$this->payment($booking), $this->payment($booking)];

        $this->settle($first);
        $this->settle($second);

        $this->assertSame(Appointment::STATUS_CONFIRMED, $booking->fresh()->status);
        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame(44.0, $this->wallet());
        $this->assertSame(1, $booking->timeSlot->fresh()->booked_count);
    }

    public function test_a_decline_of_an_old_attempt_leaves_the_current_one_alone(): void
    {
        $booking = $this->booking();
        [$old, $current] = [$this->payment($booking), $this->payment($booking)];

        $this->settle($old, captured: false);
        $this->assertSame(Appointment::STATUS_PENDING, $booking->fresh()->status);

        $this->settle($current, captured: false);
        $this->assertSame(Appointment::STATUS_CANCELLED, $booking->fresh()->status);
    }

    public function test_a_refunded_payment_is_not_revived_by_a_repeated_callback(): void
    {
        $booking = $this->booking(['status' => Appointment::STATUS_CANCELLED, 'payment_status' => 'refunded']);
        $payment = $this->payment($booking, attributes: ['status' => PaymentTransaction::STATUS_REFUNDED]);

        $this->settle($payment);

        $this->assertSame(PaymentTransaction::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(0.0, $this->wallet());
    }

    public function test_an_answer_without_an_identifier_touches_nothing(): void
    {
        $payment = $this->payment($this->booking());

        app(PaymentSettler::class)->apply($this->answer(null));

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $payment->fresh()->status);
    }

    public function test_the_apps_own_check_activates_a_plan_before_its_first_visit(): void
    {
        $service = WashPackage::create(['name' => 'Care', 'type' => 'multi', 'price' => 144, 'visits_count' => 4, 'validity_days' => 120, 'is_active' => true]);
        $plan = CustomerPackage::create([
            'customer_id' => $this->customer->id, 'wash_package_id' => $service->id, 'visits_total' => 4, 'visits_used' => 0,
            'price_paid' => 144, 'payment_method' => 'card', 'payment_status' => 'pending', 'status' => CustomerPackage::STATUS_PENDING,
        ]);
        $booking = $this->booking(['customer_package_id' => $plan->id, 'payment_method' => 'package', 'base_price' => 0, 'total_price' => 0]);
        $payment = $this->payment($booking, attributes: ['purpose' => 'package_purchase', 'customer_package_id' => $plan->id, 'amount' => 144]);
        $this->mock(ArbGateway::class, function ($m) use ($payment) {
            $m->shouldReceive('isConfigured')->andReturn(true);
            $m->shouldReceive('inquire')->andReturn($this->answer($payment));
        });
        Sanctum::actingAs($this->customer, ['*'], 'customer');

        $this->postJson("/api/v1/me/appointments/{$booking->id}/verify-payment")->assertOk();

        $this->assertSame(CustomerPackage::STATUS_ACTIVE, $plan->fresh()->status);
        $this->assertSame(1, $plan->fresh()->visits_used);
        $this->assertSame(Appointment::STATUS_CONFIRMED, $booking->fresh()->status);
    }

    // --- cancelling ------------------------------------------------------

    public function test_the_auto_cancel_waits_for_a_payment_started_recently(): void
    {
        $booking = $this->booking();
        $booking->forceFill(['created_at' => now()->subMinutes(33)])->save();
        $payment = $this->payment($booking, '-1 minute');

        $this->artisan('bookings:cancel-stale')->assertSuccessful();
        $this->assertSame(Appointment::STATUS_PENDING, $booking->fresh()->status);

        $payment->forceFill(['created_at' => now()->subMinutes(31)])->save();
        $this->artisan('bookings:cancel-stale')->assertSuccessful();
        $this->assertSame(Appointment::STATUS_CANCELLED, $booking->fresh()->status);
    }

    public function test_cancelling_an_unpaid_booking_does_not_free_someone_elses_seat(): void
    {
        $booking = $this->booking(['time_slot_id' => $this->slot(capacity: 2, booked: 1)->id]);
        Sanctum::actingAs($this->customer, ['*'], 'customer');

        $this->postJson("/api/v1/me/appointments/{$booking->id}/cancel")->assertOk();

        $this->assertSame(1, $booking->timeSlot->fresh()->booked_count);
    }

    // --- the public webhook ----------------------------------------------

    public function test_a_forged_webhook_cannot_mark_a_payment_as_paid(): void
    {
        $payment = $this->payment(null, attributes: ['purpose' => 'wallet_topup']);
        $this->mock(ArbGateway::class, function ($m) {
            $m->shouldReceive('inquire')->once()->andReturn(['found' => false, 'captured' => false]);
        });

        $this->postJson('/api/v1/payments/arb/webhook', [
            'payLoad' => ['paymentId' => $payment->payment_id], 'result' => 'CAPTURED',
        ])->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(0.0, $this->wallet());
    }

    public function test_a_genuine_plain_webhook_is_settled_from_the_banks_own_answer(): void
    {
        $payment = $this->payment(null, attributes: ['purpose' => 'wallet_topup']);
        $this->mock(ArbGateway::class, fn ($m) => $m->shouldReceive('inquire')->once()->andReturn($this->answer($payment)));

        $this->postJson('/api/v1/payments/arb/webhook', ['payLoad' => ['paymentId' => $payment->payment_id], 'result' => 'CAPTURED'])->assertOk();

        $this->assertSame(44.0, $this->wallet());
    }

    // --- outages ---------------------------------------------------------

    public function test_an_outage_is_announced_once_blocks_card_payments_and_then_clears(): void
    {
        $this->bankIsDown();
        $this->artisan('payments:probe');
        $this->assertFalse(app(GatewayHealth::class)->isDown(), 'one timeout is a blip');
        $this->artisan('payments:probe');
        $this->artisan('payments:probe');

        $this->assertTrue(app(GatewayHealth::class)->isDown());
        $this->assertSame(1, substr_count($this->bellTitles(), 'Online payment has stopped'));

        Sanctum::actingAs($this->customer, ['*'], 'customer');
        $response = $this->postJson('/api/v1/me/wallet/topup', ['amount' => 50])->assertStatus(503)
            ->assertJsonPath('code', 'card_payment_unavailable');
        $this->assertStringContainsString('متوقف', $response->json('message'));
        $this->assertSame(0, PaymentTransaction::count());

        // Nobody confirms the outage any more, e.g. the scheduler has died.
        $this->travel(16)->minutes();
        $this->assertFalse(app(GatewayHealth::class)->isDown());
    }

    public function test_recovery_is_announced(): void
    {
        $health = app(GatewayHealth::class);
        $health->recordFailure('x');
        $health->recordFailure('x');
        Http::fake(['bank.test/*' => Http::response('', 405)]);

        $this->artisan('payments:probe');

        $this->assertFalse($health->isDown());
        $this->assertStringContainsString('working again', $this->bellTitles());
    }

    public function test_gateway_calls_use_the_proxy_when_one_is_set(): void
    {
        config(['services.arb.proxy' => 'http://proxy.test:3128']);
        $this->app->forgetInstance(ArbGateway::class);
        $seen = null;
        Http::fake(function ($request, $options) use (&$seen) {
            $seen = $options['proxy'] ?? null;

            return Http::response('', 405);
        });

        $this->assertTrue(app(ArbGateway::class)->reachable());
        $this->assertSame('http://proxy.test:3128', $seen);
    }

    // --- reconciliation --------------------------------------------------

    public function test_reconcile_takes_the_newest_first_and_backs_off(): void
    {
        $old = $this->payment(null, '-20 days');
        $new = $this->payment(null, '-1 hour');
        $asked = [];
        $this->mock(ArbGateway::class, function ($m) use (&$asked) {
            $m->shouldReceive('isConfigured')->andReturn(true);
            $m->shouldReceive('inquire')->andReturnUsing(function (array $o) use (&$asked) {
                $asked[] = $o['payment_id'];

                return ['found' => false, 'captured' => false];
            });
        });

        $this->artisan('payments:reconcile', ['--limit' => 1]);
        $this->assertSame([$new->payment_id], $asked);

        $this->artisan('payments:reconcile', ['--limit' => 1]);
        $this->assertSame([$new->payment_id, $old->payment_id], $asked);

        $this->artisan('payments:reconcile');
        $this->assertCount(2, $asked, 'neither is due again yet');

        for ($i = 0; $i < 10; $i++) {
            $this->travel(2)->days();
            $this->artisan('payments:reconcile');
        }
        $this->assertCount(12, $asked, 'six checks each, then left alone');
    }

    public function test_reconcile_stops_at_once_when_the_bank_is_unreachable(): void
    {
        $this->payment(null, '-1 hour');
        $last = $this->payment(null, '-2 hours');
        $this->mock(ArbGateway::class, function ($m) {
            $m->shouldReceive('isConfigured')->andReturn(true);
            $m->shouldReceive('inquire')->once()->andThrow(new ArbUnreachableException('timeout'));
        });

        $this->artisan('payments:reconcile')->assertSuccessful();

        $this->assertSame(0, $last->fresh()->check_count, 'an outage does not use up a check');
    }

    // --- free bookings and old damage ------------------------------------

    public function test_a_booking_made_free_by_a_code_never_goes_to_the_bank(): void
    {
        Http::fake();
        $service = WashPackage::create(['name' => 'Wash', 'type' => 'single', 'price' => 44, 'is_active' => true]);
        $vehicle = Vehicle::create(['customer_id' => $this->customer->id, 'brand' => 'Toyota', 'model' => 'Camry', 'plate' => 'ABC 1234']);
        PromoCode::create(['code' => 'FREE', 'type' => PromoCode::TYPE_PERCENT, 'value' => 100, 'is_active' => true]);
        Sanctum::actingAs($this->customer, ['*'], 'customer');

        $this->postJson('/api/v1/me/appointments', [
            'vehicle_id' => $vehicle->id, 'wash_package_id' => $service->id, 'time_slot_id' => $this->slot()->id,
            'payment_method' => 'card', 'promo_code' => 'FREE',
        ])->assertCreated()->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.payment.payment_page_url', null);

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_old_unapplied_payments_are_reported_then_repaired(): void
    {
        $cancelled = $this->booking(['status' => Appointment::STATUS_CANCELLED]);
        $completed = $this->booking(['time_slot_id' => $cancelled->time_slot_id, 'status' => Appointment::STATUS_COMPLETED]);
        $captured = ['status' => PaymentTransaction::STATUS_CAPTURED];
        $this->payment($cancelled, attributes: $captured);
        $this->payment($completed, attributes: $captured);

        $this->artisan('payments:repair-captured')->assertSuccessful();
        $this->assertSame(0.0, $this->wallet());
        $this->assertSame('pending', $completed->fresh()->payment_status);

        $this->artisan('payments:repair-captured', ['--apply' => true])->assertSuccessful();
        $this->artisan('payments:repair-captured', ['--apply' => true])->assertSuccessful();
        $this->assertSame(44.0, $this->wallet());
        $this->assertSame('paid', $completed->fresh()->payment_status);
    }
}
