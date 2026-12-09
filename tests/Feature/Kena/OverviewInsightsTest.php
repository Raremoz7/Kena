<?php

namespace Tests\Feature\Kena;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\OrderPhoto;
use App\Models\PanelUser;
use App\Models\Payment;
use App\Models\PhotoGallery;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Visão geral: abas geral, ingressos (cupons, cortesias, picos) e fotos (só leitura). */
class OverviewInsightsTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    public function test_overview_reports_coupons_courtesies_and_peaks(): void
    {
        $session = $this->makeSession(4, 4500);
        $user = User::factory()->create();

        $courtesyA = Coupon::create(['code' => 'CORT-A', 'type' => Coupon::TYPE_TICKETS, 'value' => 2, 'max_uses' => 1, 'used' => 1]);
        $courtesyB = Coupon::create(['code' => 'CORT-B', 'type' => Coupon::TYPE_TICKETS, 'value' => 2, 'max_uses' => 1]);
        Coupon::create(['code' => 'CORT-C', 'type' => Coupon::TYPE_TICKETS, 'value' => 1, 'max_uses' => 1, 'active' => false]);
        $percent = Coupon::create(['code' => 'NOITE10', 'type' => Coupon::TYPE_PERCENT, 'value' => 10]);

        $order = fn (string $ref, string $status, ?Coupon $c, string $paidAt): Order => Order::forceCreate([
            'user_id' => $user->id, 'session_id' => $session->id, 'reference' => $ref,
            'coupon_id' => $c?->id, 'subtotal_cents' => 9000, 'discount_cents' => 0,
            'total_cents' => 9000, 'status' => $status,
            'paid_at' => $status === Order::STATUS_PAID ? $paidAt : null,
        ]);

        $paidCourtesy = $order('KNA-1', Order::STATUS_PAID, $courtesyA, '2026-11-09 10:15:00');
        $order('KNA-2', Order::STATUS_PAID, $percent, '2026-11-09 10:40:00');
        $order('KNA-3', Order::STATUS_PAID, null, '2026-11-09 21:05:00');
        // Pedido falho com cortesia: não conta como resgate nem como compra.
        $failed = $order('KNA-4', Order::STATUS_FAILED, $courtesyB, '2026-11-09 11:00:00');

        CouponRedemption::create(['coupon_id' => $courtesyA->id, 'order_id' => $paidCourtesy->id, 'user_id' => $user->id, 'discount_cents' => 9000]);
        CouponRedemption::create(['coupon_id' => $courtesyB->id, 'order_id' => $failed->id, 'user_id' => $user->id, 'discount_cents' => 9000]);

        // Pagamentos: KNA-1 cortesia total, KNA-2 cartão, KNA-3 Pix depois de um Pix vencido; KNA-4 cartão recusado.
        $pay = fn (Order $o, string $method, string $status, int $cents) => Payment::create([
            'order_id' => $o->id, 'method' => $method, 'status' => $status, 'amount_cents' => $cents,
        ]);
        $pay($paidCourtesy, Payment::METHOD_FREE, Payment::STATUS_APPROVED, 0);
        $pay(Order::where('reference', 'KNA-2')->firstOrFail(), Payment::METHOD_CARD, Payment::STATUS_APPROVED, 9000);
        $kna3 = Order::where('reference', 'KNA-3')->firstOrFail();
        $pay($kna3, Payment::METHOD_PIX, Payment::STATUS_CANCELLED, 9000);
        $pay($kna3, Payment::METHOD_PIX, Payment::STATUS_APPROVED, 9000);
        $pay($failed, Payment::METHOD_CARD, Payment::STATUS_REJECTED, 9000);

        foreach (['2026-11-09 10:05:00', '2026-11-09 10:30:00', '2026-11-08 18:00:00'] as $at) {
            Reservation::forceCreate([
                'session_id' => $session->id, 'user_id' => $user->id,
                'status' => Reservation::STATUS_CONVERTED, 'expires_at' => $at,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        $this->actingAs(PanelUser::factory()->create(), 'painel')
            ->get(route('painel'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('insights.coupons.paidOrders', 3)
                ->where('insights.coupons.ordersWithCoupon', 2)
                ->where('insights.coupons.byKind', fn ($rows) => collect($rows)->pluck('orders', 'label')->all() === [
                    'Cortesia · 2 ingressos' => 1,
                    '10% de desconto' => 1,
                ])
                ->where('insights.courtesies.total', 3)
                ->where('insights.courtesies.redeemed', 1)
                ->where('insights.courtesies.available', 1)
                ->where('insights.courtesies.expired', 1)
                ->where('insights.courtesies.ticketsRedeemed', 2)
                ->where('insights.courtesies.ticketsAvailable', 2)
                ->where('insights.activity.byHour.10.purchases', 2)
                ->where('insights.activity.byHour.10.selections', 2)
                ->where('insights.activity.byHour.21.purchases', 1)
                ->where('insights.activity.byHour.18.selections', 1)
                ->where('insights.payments', fn ($rows) => collect($rows)->pluck('orders', 'method')->sortKeys()->all() === [
                    'card' => 1, 'free' => 1, 'pix' => 1,
                ])
                ->where('insights.funnel', ['selected' => 1, 'ordered' => 1, 'paid' => 1])
                ->where('insights.failures.cardRejected', 1)
                ->where('insights.failures.pixExpired', 1)
                ->where('insights.failures.people', 1)
                ->where('insights.failures.recovered', 1)
                ->where('insights.averages.ticket', 90)
                ->where('insights.revenueByDay', [
                    ['date' => '2026-11-09', 'amount' => 270, 'cumulative' => 270],
                ])
                ->where('insights.checkIn.total', 0)
                ->where('insights.activity.byDay', [
                    ['date' => '2026-11-08', 'purchases' => 0, 'selections' => 1],
                    ['date' => '2026-11-09', 'purchases' => 3, 'selections' => 2],
                ]));
    }

    public function test_overview_splits_photos_tickets_and_general_tabs(): void
    {
        $session = $this->makeSession(4, 4500);
        $buyer = User::factory()->create();
        $other = User::factory()->create();

        $gallery = PhotoGallery::create([
            'event_id' => $session->event->id,
            'status' => 'published',
            'published_at' => now(),
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 2000], ['min_qty' => 3, 'unit_price_cents' => 1500]],
        ]);
        $gallery->unlockedBy()->attach([$buyer->id, $other->id]);

        // Ingresso pago (R$ 90) no dia 09 às 10h.
        $ticket = Order::forceCreate([
            'user_id' => $buyer->id, 'session_id' => $session->id, 'reference' => 'KNA-T1',
            'subtotal_cents' => 9000, 'discount_cents' => 0, 'fee_cents' => 500, 'total_cents' => 9000,
            'status' => Order::STATUS_PAID, 'paid_at' => '2026-11-09 10:15:00',
        ]);
        Payment::create(['order_id' => $ticket->id, 'method' => Payment::METHOD_CARD, 'status' => Payment::STATUS_APPROVED, 'amount_cents' => 9000]);

        $photoOrder = fn (string $ref, User $u, string $status, int $qty, ?string $paidAt): Order => Order::forceCreate([
            'kind' => Order::KIND_PHOTOS, 'user_id' => $u->id, 'photo_gallery_id' => $gallery->id,
            'reference' => $ref, 'subtotal_cents' => $qty * 2000, 'discount_cents' => $qty * 500,
            'fee_cents' => 270, 'total_cents' => $qty * 1500,
            'status' => $status, 'paid_at' => $paidAt,
        ]);

        // Fotos: 3 fotos pagas (R$ 45) no dia 10 às 21h via Pix; outro pedido com Pix vencido.
        $paid = $photoOrder('KNA-F1', $buyer, Order::STATUS_PAID, 3, '2026-11-10 21:05:00');
        foreach (['a.jpg', 'b.jpg', 'c.jpg'] as $file) {
            OrderPhoto::create(['order_id' => $paid->id, 'photo_id' => null, 'filename' => $file, 'unit_price_cents' => 1500]);
        }
        Payment::create(['order_id' => $paid->id, 'method' => Payment::METHOD_PIX, 'status' => Payment::STATUS_APPROVED, 'amount_cents' => 4500]);
        $lost = $photoOrder('KNA-F2', $other, Order::STATUS_FAILED, 3, null);
        Payment::create(['order_id' => $lost->id, 'method' => Payment::METHOD_PIX, 'status' => Payment::STATUS_CANCELLED, 'amount_cents' => 4500]);

        $this->actingAs(PanelUser::factory()->create(), 'painel')
            ->get(route('painel'))
            ->assertInertia(fn (Assert $p) => $p
                // Aba ingressos: as fotos ficam de fora.
                ->where('kpis.revenue', 90)
                ->where('insights.payments', fn ($rows) => collect($rows)->pluck('orders', 'method')->all() === ['card' => 1])
                ->where('insights.funnel.ordered', 1)
                ->where('insights.failures.pixExpired', 0)
                ->where('insights.revenueByDay', [['date' => '2026-11-09', 'amount' => 90, 'cumulative' => 90]])
                // Aba fotos.
                ->where('photoInsights.kpis.revenue', 45)
                ->where('photoInsights.kpis.orders', 1)
                ->where('photoInsights.kpis.photosSold', 3)
                ->where('photoInsights.kpis.buyers', 1)
                ->where('photoInsights.kpis.packageDiscount', 15)
                ->where('photoInsights.kpis.galleries', 1)
                ->where('photoInsights.averages.ticket', fn ($v): bool => (float) $v === 45.0)
                ->where('photoInsights.averages.photosPerOrder', fn ($v): bool => (float) $v === 3.0)
                ->where('photoInsights.funnel', ['unlocked' => 2, 'ordered' => 2, 'paid' => 1])
                ->where('photoInsights.payments', fn ($rows) => collect($rows)->pluck('orders', 'method')->all() === ['pix' => 1])
                ->where('photoInsights.failures.pixExpired', 1)
                ->where('photoInsights.failures.recovered', 0)
                ->where('photoInsights.activity.byHour.21.purchases', 1)
                ->where('photoInsights.activity.byHour.10.purchases', 0)
                ->where('photoInsights.recentOrders', fn ($rows) => count($rows) === 1
                    && $rows[0]['reference'] === 'KNA-F1'
                    && $rows[0]['buyer'] === $buyer->name
                    && (float) $rows[0]['total'] === 45.0
                    && collect($rows[0]['photos'])->pluck('filename')->sort()->values()->all() === ['a.jpg', 'b.jpg', 'c.jpg']
                    && collect($rows[0]['photos'])->every(fn ($p) => $p['thumb'] === null))
                ->where('photoInsights.galleries', [[
                    'id' => $gallery->id, 'title' => $session->event->title, 'orders' => 1, 'photos' => 3, 'amount' => 45,
                ]])
                // Aba geral: soma com a divisão.
                ->where('generalInsights.kpis.revenue', 135)
                ->where('generalInsights.kpis.ticketsRevenue', 90)
                ->where('generalInsights.kpis.photosRevenue', 45)
                ->where('generalInsights.kpis.orders', 2)
                ->where('generalInsights.kpis.ticketOrders', 1)
                ->where('generalInsights.kpis.photoOrders', 1)
                ->where('generalInsights.kpis.buyers', 1)
                ->where('generalInsights.revenueByDay', [
                    ['date' => '2026-11-09', 'amount' => 90, 'tickets' => 90, 'photos' => 0, 'cumulative' => 90],
                    ['date' => '2026-11-10', 'amount' => 45, 'tickets' => 0, 'photos' => 45, 'cumulative' => 135],
                ])
                ->where('generalInsights.activity.byHour.10', ['hour' => 10, 'tickets' => 1, 'photos' => 0])
                ->where('generalInsights.activity.byHour.21', ['hour' => 21, 'tickets' => 0, 'photos' => 1])
                ->where('generalInsights.signups.0.count', fn ($c) => $c >= 1));
    }
}
