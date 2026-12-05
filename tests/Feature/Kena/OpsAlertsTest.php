<?php

namespace Tests\Feature\Kena;

use App\Mail\DuplicatePaymentRefundedMail;
use App\Mail\OpsAlertMail;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Photo;
use App\Models\PhotoGallery;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\OpsAlerts;
use App\Services\Payments\PaymentGateway;
use App\Services\Photos\PhotoOrderService;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\Feature\Kena\Support\FakeGateway;
use Tests\TestCase;

/** Alertas operacionais por e-mail ao administrador (estorno que falhou, duplicidade, Drive). */
class OpsAlertsTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private FakeGateway $gateway;

    private string $originals;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->gateway = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gateway);
        config(['kena.alerts.email' => 'ops@kena.test']);

        $this->originals = sys_get_temp_dir().'/kena-originais-'.uniqid();
        File::ensureDirectoryExists($this->originals);
        config(['kena.photos.originals_path' => $this->originals]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->originals);

        parent::tearDown();
    }

    /** @return array{0: PhotoGallery, 1: Collection<int, Photo>} */
    private function makeGallery(int $count): array
    {
        $event = $this->makeSession(1)->event;
        $gallery = PhotoGallery::create([
            'event_id' => $event->id,
            'status' => 'published',
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
            'published_at' => now(),
        ]);

        $photos = collect(range(1, $count))->map(function (int $i) use ($gallery): Photo {
            $photo = Photo::create([
                'photo_gallery_id' => $gallery->id,
                'filename' => sprintf('PALCO_%04d.jpg', $i),
                'preview_path' => "fotos/{$gallery->id}/{$i}-preview.webp",
                'thumb_path' => "fotos/{$gallery->id}/{$i}-thumb.webp",
                'width' => 400,
                'height' => 300,
                'position' => $i,
            ]);
            $ref = "{$gallery->id}/PALCO_{$i}.jpg";
            File::ensureDirectoryExists($this->originals.'/'.$gallery->id);
            file_put_contents($this->originals.'/'.$ref, 'original-'.$photo->id);
            $photo->update(['original_ref' => $ref]);

            return $photo;
        });

        return [$gallery->load('event'), $photos];
    }

    private function lateApprovalOrder(): Order
    {
        [$gallery, $photos] = $this->makeGallery(1);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $order = app(PhotoOrderService::class)->createFromSelection($buyer, $gallery, [$photos[0]->id]);
        $this->actingAs($buyer)->postJson(route('photos.checkout.pay', $order->reference), ['method' => 'pix', 'document' => '52998224725'])->assertOk();
        $order->update(['status' => Order::STATUS_CANCELLED]);

        return $order;
    }

    private function approveLate(Order $order, string $event): void
    {
        app(WebhookService::class)->handleMercadoPago(['type' => 'payment', 'id' => $event, 'data' => ['id' => 'FAKE-PIX-'.$order->id]]);
    }

    /** Pedido de fotos pago + um segundo pagamento pendente (que vai virar duplicidade). */
    private function paidOrderWithDuplicate(): array
    {
        [$gallery, $photos] = $this->makeGallery(1);
        $buyer = User::factory()->create();
        $order = app(PhotoOrderService::class)->createFromSelection($buyer, $gallery, [$photos[0]->id]);
        Payment::create([
            'order_id' => $order->id, 'gateway' => 'mercadopago', 'method' => Payment::METHOD_CARD,
            'status' => Payment::STATUS_APPROVED, 'amount_cents' => $order->total_cents,
            'gateway_payment_id' => 'FAKE-'.$order->id,
        ]);
        app(PhotoOrderService::class)->fulfill($order);
        Payment::create([
            'order_id' => $order->id, 'gateway' => 'mercadopago', 'method' => Payment::METHOD_PIX,
            'status' => Payment::STATUS_PENDING, 'amount_cents' => $order->total_cents,
            'gateway_payment_id' => 'DUP-1',
        ]);

        return [$order->refresh(), $buyer, $photos[0]];
    }

    public function test_failed_late_refund_alerts_the_admin_only_once(): void
    {
        Mail::fake();
        $this->gateway->refundOk = false;
        $order = $this->lateApprovalOrder();

        $this->approveLate($order, 'evt-1');
        $this->approveLate($order, 'evt-2');
        $this->approveLate($order, 'evt-3');

        Mail::assertQueued(OpsAlertMail::class, 1);
        Mail::assertQueued(OpsAlertMail::class, function (OpsAlertMail $mail): bool {
            $text = implode(' ', $mail->lines);
            $html = $mail->render();

            return $mail->hasTo('ops@kena.test')
                && str_contains($html, 'Estorno automático falhou')
                && str_contains($mail->action, 'manualmente no Mercado Pago')
                && str_contains($text, 'FAKE-PIX-')
                && str_contains($text, 'Fotos');
        });
    }

    public function test_recipient_falls_back_to_platform_admins(): void
    {
        Mail::fake();
        config(['kena.alerts.email' => null]);
        PlatformAdmin::factory()->create(['email' => 'super@kena.test']);
        $this->gateway->refundOk = false;

        $this->approveLate($this->lateApprovalOrder(), 'evt-1');

        Mail::assertQueued(OpsAlertMail::class, fn (OpsAlertMail $mail): bool => $mail->hasTo('super@kena.test'));
    }

    public function test_without_any_recipient_nothing_breaks_and_nothing_is_sent(): void
    {
        Mail::fake();
        config(['kena.alerts.email' => null]);
        $this->gateway->refundOk = false;
        $order = $this->lateApprovalOrder();

        $this->approveLate($order, 'evt-1');

        Mail::assertNotQueued(OpsAlertMail::class);
        $this->assertSame(Order::STATUS_CANCELLED, $order->refresh()->status);
    }

    public function test_duplicate_refund_alerts_admin_and_tells_the_buyer_and_the_order_stays_paid(): void
    {
        Mail::fake();
        [$order, $buyer, $photo] = $this->paidOrderWithDuplicate();

        app(WebhookService::class)->handleMercadoPago(['type' => 'payment', 'id' => 'evt-dup-1', 'data' => ['id' => 'DUP-1']]);
        app(WebhookService::class)->handleMercadoPago(['type' => 'payment', 'id' => 'evt-dup-2', 'data' => ['id' => 'DUP-1']]);

        Mail::assertQueued(OpsAlertMail::class, 1);
        Mail::assertQueued(OpsAlertMail::class, fn (OpsAlertMail $mail): bool => $mail->hasTo('ops@kena.test') && str_contains(implode(' ', $mail->lines), 'DUP-1'));
        Mail::assertQueued(DuplicatePaymentRefundedMail::class, 1);
        Mail::assertQueued(DuplicatePaymentRefundedMail::class, function (DuplicatePaymentRefundedMail $mail) use ($buyer, $order): bool {
            $html = $mail->render();

            return $mail->hasTo($buyer->email)
                && str_contains($html, 'em duplicidade')
                && str_contains($html, $order->reference)
                && str_contains($html, 'Sua compra continua válida');
        });
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->actingAs($buyer)->get(route('photos.mine.download', $photo))->assertOk();
    }

    public function test_failure_sending_the_alert_does_not_break_the_payment_flow(): void
    {
        Mail::fake();
        [$order] = $this->paidOrderWithDuplicate();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp fora'));

        app(WebhookService::class)->handleMercadoPago(['type' => 'payment', 'id' => 'evt-dup-1', 'data' => ['id' => 'DUP-1']]);

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, Payment::where('gateway_payment_id', 'DUP-1')->firstOrFail()->status);
        $this->assertSame(1, $order->refunds()->count());
    }

    public function test_drive_below_the_limit_does_not_alert(): void
    {
        Mail::fake();
        $alerts = app(OpsAlerts::class);

        foreach ([1, 2, 3, 4] as $photoId) {
            $alerts->driveFailure($photoId, 'Drive indisponível');
        }

        Mail::assertNotQueued(OpsAlertMail::class);
    }

    public function test_drive_alerts_once_at_the_limit_even_with_more_failures(): void
    {
        Mail::fake();
        $alerts = app(OpsAlerts::class);

        foreach (range(1, 9) as $photoId) {
            $alerts->driveFailure($photoId, 'HTTP 500 do Drive');
        }

        Mail::assertQueued(OpsAlertMail::class, 1);
        Mail::assertQueued(OpsAlertMail::class, function (OpsAlertMail $mail): bool {
            $text = implode(' | ', $mail->lines);

            return $mail->hasTo('ops@kena.test')
                && str_contains($text, '5')
                && str_contains($text, '1, 2, 3, 4, 5')
                && str_contains($text, 'HTTP 500 do Drive');
        });
    }

    public function test_drive_without_recipient_does_not_break_and_retries_when_configured(): void
    {
        Mail::fake();
        config(['kena.alerts.email' => null]);
        $alerts = app(OpsAlerts::class);

        foreach (range(1, 5) as $photoId) {
            $alerts->driveFailure($photoId, 'erro');
        }
        Mail::assertNotQueued(OpsAlertMail::class);

        config(['kena.alerts.email' => 'ops@kena.test']);
        $alerts->driveFailure(6, 'erro');
        Mail::assertQueued(OpsAlertMail::class, 1);
    }
}
