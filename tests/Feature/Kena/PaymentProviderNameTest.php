<?php

namespace Tests\Feature\Kena;

use App\Models\Order;
use App\Models\Payment;
use Tests\TestCase;

class PaymentProviderNameTest extends TestCase
{
    public function test_names_the_provider_that_processed_the_order(): void
    {
        $asaas = new Order;
        $asaas->setRelation('payment', new Payment(['gateway' => 'asaas']));
        $this->assertSame('Asaas', $asaas->paymentProviderName());

        $mp = new Order;
        $mp->setRelation('payment', new Payment(['gateway' => 'mercadopago']));
        $this->assertSame('Mercado Pago', $mp->paymentProviderName());
    }

    public function test_order_without_payment_defaults_to_mercado_pago(): void
    {
        $order = new Order;
        $order->setRelation('payment', null);

        $this->assertSame('Mercado Pago', $order->paymentProviderName());
    }
}
