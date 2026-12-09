<?php

namespace Tests\Feature\Kena;

use App\Exceptions\PaymentException;
use App\Models\AsaasAccount;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Payments\AsaasGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\RoutingPaymentGateway;
use App\Services\PaymentService;
use App\Services\SeatReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Pix pelo Asaas: cobrança na subconta, taxa por split, webhook autenticado e estorno. */
class AsaasPixTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private Organization $org;

    private AsaasAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'kena.asaas.enabled' => true,
            'kena.asaas.environment' => 'sandbox',
            'kena.asaas.api_key' => 'PARENT-KEY',
            'kena.asaas.base_url' => 'https://api-sandbox.asaas.com',
            'kena.asaas.platform_wallet_id' => 'wallet-platform',
        ]);
        Cache::flush();

        $this->org = Organization::create(['name' => 'Teatro B', 'slug' => 'teatro-b', 'payment_provider' => Organization::PROVIDER_ASAAS]);
        $this->account = $this->makeAccount($this->org, 'acc-b', 'tok-b-'.str_repeat('x', 40));
    }

    private function makeAccount(Organization $org, string $asaasId, string $token, string $status = AsaasAccount::STATUS_ACTIVE): AsaasAccount
    {
        return AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => $org->id,
            'asaas_account_id' => $asaasId,
            'wallet_id' => 'wallet-'.$asaasId,
            'api_key' => 'SUB-KEY-'.$asaasId,
            'webhook_token' => $token,
            'environment' => 'sandbox',
            'cpf_cnpj' => '11222333000181',
            'status' => $status,
        ]);
    }

    private function order(Organization $org, int $total = 10600, int $fee = 600): Order
    {
        return Order::withoutGlobalScopes()->forceCreate([
            'organization_id' => $org->id,
            'user_id' => User::factory()->create(['name' => 'Maria Silva'])->id,
            'reference' => 'KN-TESTE-'.$org->id,
            'status' => Order::STATUS_PENDING,
            'subtotal_cents' => $total - $fee,
            'fee_cents' => $fee,
            'total_cents' => $total,
        ]);
    }

    private function fakeCreatePix(): void
    {
        Http::fake([
            '*/v3/customers*' => Http::sequence()
                ->push(['data' => []])
                ->push(['id' => 'cus_1']),
            '*/v3/payments/pay_1/pixQrCode' => Http::response(['encodedImage' => 'QRB64', 'payload' => '000201-pix', 'expirationDate' => '2027-01-01 23:59:59']),
            '*/v3/payments' => Http::response(['id' => 'pay_1', 'status' => 'PENDING', 'billingType' => 'PIX']),
        ]);
    }

    public function test_router_sends_asaas_organizations_to_the_asaas_gateway(): void
    {
        $this->fakeCreatePix();

        $result = app(PaymentGateway::class)->createPix($this->order($this->org), 'maria@x.test', '52998224725');

        $this->assertInstanceOf(RoutingPaymentGateway::class, app(PaymentGateway::class));
        $this->assertSame('pay_1', $result->gatewayPaymentId);
        $this->assertSame('QRB64', $result->pixQrBase64);
        $this->assertSame('000201-pix', $result->pixCopyPaste);
        $this->assertTrue($result->isPending());
    }

    public function test_pix_is_created_on_the_subaccount_with_the_platform_fee_as_split(): void
    {
        $this->fakeCreatePix();

        app(AsaasGateway::class)->createPix($this->order($this->org), 'maria@x.test', '529.982.247-25');

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/v3/payments')) {
                return false;
            }

            // A cobrança usa a chave da SUBCONTA (a venda cai na conta do organizador), nunca a da conta-pai.
            return $request->hasHeader('access_token', 'SUB-KEY-acc-b')
                && $request['customer'] === 'cus_1'
                && $request['billingType'] === 'PIX'
                && (float) $request['value'] === 106.0
                && $request['externalReference'] === 'KN-TESTE-'.$this->org->id
                && $request['split'] === [['walletId' => 'wallet-platform', 'fixedValue' => 6.0]];
        });
    }

    public function test_no_split_when_the_order_has_no_fee(): void
    {
        $this->fakeCreatePix();

        app(AsaasGateway::class)->createPix($this->order($this->org, 10000, 0), 'maria@x.test', '52998224725');

        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/v3/payments') && $r->method() === 'POST' && ! isset($r['split']));
    }

    public function test_existing_customer_with_the_same_cpf_is_reused(): void
    {
        Http::fake([
            '*/v3/customers*' => Http::response(['data' => [['id' => 'cus_old']]]),
            '*/v3/payments/pay_1/pixQrCode' => Http::response(['encodedImage' => 'Q', 'payload' => 'P']),
            '*/v3/payments' => Http::response(['id' => 'pay_1']),
        ]);

        app(AsaasGateway::class)->createPix($this->order($this->org), 'maria@x.test', '52998224725');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v3/payments') && $r['customer'] === 'cus_old');
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v3/customers'));
    }

    public function test_sale_is_blocked_until_asaas_approves_the_subaccount(): void
    {
        $this->account->update(['status' => AsaasAccount::STATUS_PENDING]);
        Http::fake();

        $this->expectException(PaymentException::class);
        try {
            app(AsaasGateway::class)->createPix($this->order($this->org), 'maria@x.test', '52998224725');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_asaas_failure_becomes_a_friendly_message_without_leaking_details(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['code' => 'x', 'description' => 'detalhe interno']]], 400)]);

        try {
            app(AsaasGateway::class)->createPix($this->order($this->org), 'maria@x.test', '52998224725');
            $this->fail('deveria falhar');
        } catch (PaymentException $e) {
            $this->assertStringNotContainsString('detalhe interno', $e->getMessage());
            $this->assertStringContainsString('Pix', $e->getMessage());
        }
    }

    public function test_card_is_not_available_yet(): void
    {
        $this->expectException(PaymentException::class);
        app(AsaasGateway::class)->chargeCard($this->order($this->org), 'tok', 1, null, 'a@b.test', null);
    }

    public function test_status_mapping(): void
    {
        $this->assertSame(PaymentResult::STATUS_APPROVED, AsaasGateway::normalizeStatus('RECEIVED'));
        $this->assertSame(PaymentResult::STATUS_APPROVED, AsaasGateway::normalizeStatus('CONFIRMED'));
        $this->assertSame(PaymentResult::STATUS_PENDING, AsaasGateway::normalizeStatus('PENDING'));
        $this->assertSame(PaymentResult::STATUS_REFUNDED, AsaasGateway::normalizeStatus('REFUNDED'));
        $this->assertSame(PaymentResult::STATUS_CANCELLED, AsaasGateway::normalizeStatus('OVERDUE'));
        $this->assertSame(PaymentResult::STATUS_PENDING, AsaasGateway::normalizeStatus('ALGO_NOVO'));
    }

    private function payment(Order $order, string $gatewayId = 'pay_1'): Payment
    {
        return Payment::withoutGlobalScopes()->forceCreate([
            'order_id' => $order->id,
            'gateway' => 'asaas',
            'method' => 'pix',
            'status' => Payment::STATUS_PENDING,
            'amount_cents' => $order->total_cents,
            'gateway_payment_id' => $gatewayId,
        ]);
    }

    public function test_refund_and_cancel_use_the_subaccount_key_of_the_payment(): void
    {
        $payment = $this->payment($this->order($this->org));
        Http::fake([
            '*/v3/payments/pay_1/refund' => Http::response(['id' => 'pay_1', 'status' => 'REFUNDED']),
            '*/v3/payments/pay_1' => Http::response(['deleted' => true]),
        ]);

        $router = app(PaymentGateway::class);
        $partial = $router->refund('pay_1', 2500);
        $full = $router->refund('pay_1');
        $cancelled = $router->cancelPayment('pay_1');

        $this->assertTrue($partial->ok);
        $this->assertTrue($full->ok);
        $this->assertTrue($cancelled);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/pay_1/refund') && (float) ($r['value'] ?? 0) === 25.0 && $r->hasHeader('access_token', 'SUB-KEY-acc-b'));
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/pay_1/refund') && ! isset($r['value']));
        $this->assertNotNull($payment);
    }

    public function test_refused_refund_is_reported_not_thrown(): void
    {
        $this->payment($this->order($this->org));
        Http::fake(['*' => Http::response(['errors' => [['code' => 'x', 'description' => 'Saldo insuficiente']]], 400)]);

        $this->assertFalse(app(PaymentGateway::class)->refund('pay_1')->ok);
    }

    /** @return array<string, mixed> */
    private function event(string $event, string $paymentId = 'pay_1', string $accountId = 'acc-b', string $id = 'evt_1'): array
    {
        return ['id' => $id, 'event' => $event, 'account' => ['id' => $accountId], 'payment' => ['id' => $paymentId]];
    }

    public function test_webhook_rejects_missing_or_wrong_token_and_unknown_account(): void
    {
        $this->postJson('/webhooks/asaas', $this->event('PAYMENT_RECEIVED'))->assertUnauthorized();
        $this->postJson('/webhooks/asaas', $this->event('PAYMENT_RECEIVED'), ['asaas-access-token' => 'errado'])->assertUnauthorized();
        $this->postJson('/webhooks/asaas', $this->event('PAYMENT_RECEIVED', accountId: 'acc-fantasma'), ['asaas-access-token' => $this->account->webhook_token])->assertUnauthorized();
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_token_of_another_subaccount_is_not_accepted(): void
    {
        $other = Organization::create(['name' => 'Teatro C', 'slug' => 'teatro-c', 'payment_provider' => Organization::PROVIDER_ASAAS]);
        $this->makeAccount($other, 'acc-c', 'tok-c-'.str_repeat('y', 40));

        $this->postJson('/webhooks/asaas', $this->event('PAYMENT_RECEIVED'), ['asaas-access-token' => 'tok-c-'.str_repeat('y', 40)])
            ->assertUnauthorized();
    }

    public function test_pix_flow_end_to_end_pays_the_order_once_even_if_the_event_is_delivered_twice(): void
    {
        // Organização principal trocada para o Asaas só neste teste (o fluxo completo usa a sessão dela).
        Organization::whereKey(Organization::DEFAULT_ID)->update(['payment_provider' => Organization::PROVIDER_ASAAS]);
        $account = $this->makeAccount(Organization::findOrFail(Organization::DEFAULT_ID), 'acc-1', 'tok-1-'.str_repeat('z', 40));
        Http::fake([
            '*/v3/customers*' => Http::sequence()->push(['data' => []])->push(['id' => 'cus_1']),
            '*/v3/payments/pay_1/pixQrCode' => Http::response(['encodedImage' => 'QRB64', 'payload' => '000201-pix']),
            '*/v3/payments/pay_1' => Http::response(['id' => 'pay_1', 'status' => 'RECEIVED', 'billingType' => 'PIX']),
            '*/v3/payments' => Http::response(['id' => 'pay_1', 'status' => 'PENDING']),
        ]);

        $session = $this->makeSession(1, 4500);
        $reservation = app(SeatReservationService::class)->hold($session, User::factory()->create(), $this->availableSeatIds($session, 1));
        $order = app(PaymentService::class)->pay($reservation, ['method' => 'pix']);

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('asaas', $payment->gateway);
        $this->assertSame('pay_1', $payment->gateway_payment_id);
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);
        $this->assertSame('QRB64', $payment->pix_qr_base64);

        $headers = ['asaas-access-token' => $account->webhook_token];
        $event = $this->event('PAYMENT_RECEIVED', accountId: 'acc-1');
        $this->postJson('/webhooks/asaas', $event, $headers)->assertNoContent();
        $this->postJson('/webhooks/asaas', $event, $headers)->assertNoContent();

        $this->assertSame(Payment::STATUS_APPROVED, $payment->refresh()->status);
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(1, WebhookEvent::where('gateway', 'asaas')->count());
    }

    public function test_event_for_a_payment_of_another_organization_is_ignored(): void
    {
        $other = Organization::create(['name' => 'Teatro C', 'slug' => 'teatro-c', 'payment_provider' => Organization::PROVIDER_ASAAS]);
        $c = $this->makeAccount($other, 'acc-c', 'tok-c-'.str_repeat('y', 40));
        $payment = $this->payment($this->order($this->org));
        Http::fake();

        $this->postJson('/webhooks/asaas', $this->event('PAYMENT_RECEIVED', accountId: 'acc-c'), ['asaas-access-token' => $c->webhook_token])->assertNoContent();

        $this->assertSame(Payment::STATUS_PENDING, $payment->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_account_status_event_refreshes_the_subaccount(): void
    {
        $this->account->update(['status' => AsaasAccount::STATUS_PENDING]);
        Http::fake(['*/v3/myAccount/status/' => Http::response(['general' => 'APPROVED', 'commercialInfo' => 'APPROVED', 'bankAccountInfo' => 'APPROVED', 'documentation' => 'APPROVED'])]);

        $this->postJson('/webhooks/asaas', ['id' => 'evt_acc', 'event' => 'ACCOUNT_STATUS_GENERAL_APPROVAL_APPROVED', 'account' => ['id' => 'acc-b']], ['asaas-access-token' => $this->account->webhook_token])
            ->assertNoContent();

        $this->assertSame(AsaasAccount::STATUS_ACTIVE, $this->account->refresh()->status);
    }
}
