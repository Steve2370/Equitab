<?php

namespace Tests\Feature\Qa;

use App\Features\Payment\Contracts\BillingReadGatewayInterface;
use App\Features\Payment\Contracts\PaymentGatewayInterface;
use App\Features\Payment\Services\BillingReconciliationService;
use App\Features\Payment\Services\BillingUnavailable;
use App\Features\Payment\Services\PaymentRefundService;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BillingTestCase;

/**
 * Tue les mutants survivants de PaymentRefundService. Un paiement sans membre
 * suffit : ces gardes protègent l'argent avant toute résiliation.
 */
class MutantsRemboursementTest extends BillingTestCase
{
    private MockInterface $gateway;

    private MockInterface $reader;

    private ?\Closure $paymentInSharedGroup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 6)->setTime(12, 0));
        $this->gateway = Mockery::mock(PaymentGatewayInterface::class);
        $this->reader = Mockery::mock(BillingReadGatewayInterface::class);
        $this->instance(PaymentGatewayInterface::class, $this->gateway);
        $this->instance(BillingReadGatewayInterface::class, $this->reader);
    }

    private function payment(array $attributes = []): Payment
    {
        return Payment::factory()->create(['status' => 'completed', 'stripe_payment_intent_id' => 'pi_qa', ...$attributes]);
    }

    private function attempt(Payment $payment, array $attributes = []): void
    {
        DB::table('payment_refund_attempts')->insert([
            'payment_id' => $payment->id, 'idempotency_key' => 'key-qa', 'status' => 'requested',
            'reason' => 'dispute_resolved', 'started_at' => now(), ...$attributes,
        ]);
    }

    /** Mutant : abort_unless(status === 'completed') retiré. */
    public function test_a_payment_that_never_completed_is_not_refunded(): void
    {
        $payment = $this->payment(['status' => 'pending']);
        $this->gateway->shouldNotReceive('refundPayment');

        try {
            app(PaymentRefundService::class)->refund($payment, 'dispute_resolved');
            $this->fail('Un paiement non abouti ne doit pas être remboursé.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertDatabaseCount('payment_refund_attempts', 0);
    }

    /** Mutant || → && : un remboursement Stripe qui vise un autre paiement est rejeté. */
    public function test_a_known_refund_pointing_at_another_payment_intent_is_rejected(): void
    {
        $payment = $this->payment();
        $this->attempt($payment, ['refund_id' => 're_qa']);
        $this->reader->shouldReceive('retrieveRefund')->once()->with('re_qa')
            ->andReturn(['id' => 're_qa', 'payment_intent' => 'pi_someone_else', 'status' => 'succeeded']);

        $this->expectException(BillingUnavailable::class);
        try {
            app(PaymentRefundService::class)->refund($payment, 'dispute_resolved');
        } finally {
            $this->assertSame('completed', $payment->fresh()->status);
        }
    }

    /** Mutants 23 → 22 et 23 → 24 : une tentative perdue n'est rejouée que pendant 23 heures. */
    public function test_a_lost_attempt_is_retried_until_twenty_three_hours_then_left_for_review(): void
    {
        $recent = $this->payment();
        $this->attempt($recent, ['started_at' => now()->subHours(23)->addMinute()]);
        $this->gateway->shouldReceive('refundPayment')->once()->with('pi_qa', null, 'key-qa')
            ->andReturn(['refund_id' => 're_recent', 'status' => 'succeeded']);
        $this->assertSame('refunded', app(PaymentRefundService::class)->refund($recent, 'x')->status);

        $old = $this->payment(['stripe_payment_intent_id' => 'pi_old']);
        $this->attempt($old, ['started_at' => now()->subHours(23), 'idempotency_key' => 'key-old']);
        $this->expectException(BillingUnavailable::class);
        app(PaymentRefundService::class)->refund($old, 'x');
    }

    /** Mutants sur le verrou : clé par paiement et $assertOwned() avant d'écrire. */
    public function test_refund_is_not_recorded_when_its_lock_was_lost_during_the_stripe_call(): void
    {
        // Un premier paiement décale les identifiants : la tentative doit porter le bon payment_id.
        $this->payment(['stripe_payment_intent_id' => 'pi_other']);
        $payment = $this->payment();
        $this->gateway->shouldReceive('refundPayment')->once()->andReturnUsing(function () use ($payment) {
            // Le verrou a expiré et un autre processus l'a repris pendant l'appel.
            Cache::store('database')->lock('billing:refund:'.$payment->id)->forceRelease();
            $this->assertTrue(Cache::store('database')->lock('billing:refund:'.$payment->id, 300)->get());

            return ['refund_id' => 're_late', 'status' => 'succeeded'];
        });

        try {
            app(PaymentRefundService::class)->refund($payment, 'dispute_resolved');
            $this->fail('Le remboursement ne doit pas être écrit sans le verrou.');
        } catch (BillingUnavailable) {
        }
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertNull(DB::table('payment_refund_attempts')->where('payment_id', $payment->id)->value('refund_id'));
    }

    /** Mutant ?? inversé : la date d'un remboursement déjà constaté ne bouge pas. */
    public function test_stripe_sync_keeps_the_original_refund_date(): void
    {
        $refundedAt = now()->subDays(3)->startOfSecond();
        $payment = $this->payment(['status' => 'refunded', 'refunded_at' => $refundedAt]);
        $this->reader->shouldReceive('retrievePaymentIntent')->once()->with('pi_qa')->andReturn([
            'id' => 'pi_qa', 'currency' => strtolower($payment->currency),
            'latest_charge' => ['amount_refunded' => $payment->amount, 'refunded' => true],
        ]);

        app(PaymentRefundService::class)->synchronizeIntent('pi_qa');

        $this->assertTrue($refundedAt->equalTo($payment->fresh()->refunded_at));
    }

    /** Mutants || → && sur la forme de latest_charge. */
    public function test_stripe_sync_rejects_a_charge_without_a_refunded_flag(): void
    {
        $this->payment();
        $this->reader->shouldReceive('retrievePaymentIntent')->once()->andReturn([
            'id' => 'pi_qa', 'currency' => 'cad', 'latest_charge' => ['amount_refunded' => 100],
        ]);

        $this->expectException(BillingUnavailable::class);
        app(PaymentRefundService::class)->synchronizeIntent('pi_qa');
    }

    public static function malformedRefundResults(): array
    {
        return [
            'identifiant qui n’est pas un remboursement' => [['refund_id' => 'ch_not_a_refund', 'status' => 'succeeded']],
            'statut inconnu' => [['refund_id' => 're_ok', 'status' => 'done']],
            'identifiant absent' => [['status' => 'succeeded']],
        ];
    }

    /** Mutants || → && sur la réponse de Stripe : une réponse mal formée ne rembourse rien. */
    #[DataProvider('malformedRefundResults')]
    public function test_a_malformed_stripe_refund_result_is_not_trusted(array $result): void
    {
        $payment = $this->payment();
        $this->gateway->shouldReceive('refundPayment')->once()->andReturn($result);

        try {
            app(PaymentRefundService::class)->refund($payment, 'dispute_resolved');
            $this->fail('Une réponse mal formée ne doit pas être acceptée.');
        } catch (BillingUnavailable) {
        }
        $this->assertSame('completed', $payment->fresh()->status);
    }

    /** Mutant sur la forme de latest_charge : un montant remboursé absent n'est pas deviné. */
    public function test_stripe_sync_rejects_a_charge_without_a_refunded_amount(): void
    {
        $this->payment();
        $this->reader->shouldReceive('retrievePaymentIntent')->once()->andReturn([
            'id' => 'pi_qa', 'currency' => 'cad', 'latest_charge' => ['refunded' => true],
        ]);

        $this->expectException(BillingUnavailable::class);
        app(PaymentRefundService::class)->synchronizeIntent('pi_qa');
    }

    /** Mutants sur la clé du verrou de synchronizeIntent. */
    public function test_stripe_sync_waits_when_the_refund_lock_of_this_payment_is_held(): void
    {
        $payment = $this->payment();
        $this->reader->shouldReceive('retrievePaymentIntent')->once()->andReturn([
            'id' => 'pi_qa', 'currency' => 'cad', 'latest_charge' => ['amount_refunded' => $payment->amount, 'refunded' => true],
        ]);
        $this->assertTrue(Cache::store('database')->lock('billing:refund:'.$payment->id, 300)->get());

        try {
            app(PaymentRefundService::class)->synchronizeIntent('pi_qa');
            $this->fail('La synchronisation doit attendre le verrou du paiement.');
        } catch (BillingUnavailable) {
        }
        $this->assertSame('completed', $payment->fresh()->status);
    }

    /** Mutants sur la sélection du rapprochement : seuls les remboursements encore ouverts sont repris. */
    public function test_reconciliation_only_picks_open_refunds_and_paid_checks(): void
    {
        $shared = $this->payment(['stripe_payment_intent_id' => 'pi_shared', 'status' => 'refunded']);
        $this->paymentInSharedGroup = fn (array $attributes) => Payment::factory()->create([
            'status' => 'completed', 'group_id' => $shared->group_id, 'user_id' => $shared->user_id, ...$attributes,
        ]);
        foreach ([
            ['requested', null], ['pending', null], ['succeeded', null],
            ['succeeded', now()], ['failed', null], ['canceled', null],
        ] as $i => [$status, $notifiedAt]) {
            $payment = ($this->paymentInSharedGroup)(['stripe_payment_intent_id' => 'pi_rec_'.$i]);
            $this->attempt($payment, ['status' => $status, 'notified_at' => $notifiedAt, 'idempotency_key' => 'k'.$i]);
        }
        foreach ([1, 0] as $amount) {
            ($this->paymentInSharedGroup)([
                'stripe_payment_intent_id' => 'pi_check_'.$amount, 'amount' => $amount,
                'stripe_invoice_id' => 'in_check_'.$amount, 'credentials_check_due_at' => now(),
            ]);
        }

        $planned = app(BillingReconciliationService::class)->reconcile(dryRun: true);

        $this->assertSame(3, $planned['refunds']);
        $this->assertSame(1, $planned['checks']);
    }
}
