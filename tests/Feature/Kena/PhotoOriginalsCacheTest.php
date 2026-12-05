<?php

namespace Tests\Feature\Kena;

use App\Jobs\WarmPurchasedOriginals;
use App\Mail\OpsAlertMail;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Photo;
use App\Models\PhotoGallery;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Photos\Drive\DriveClient;
use App\Services\Photos\Drive\DrivePhotoOriginalStore;
use App\Services\Photos\PhotoOrderService;
use App\Services\Photos\PhotoOriginalStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\Feature\Kena\Support\FakeGateway;
use Tests\TestCase;

/** Cache local dos originais do Drive: write-through, aquecimento após a compra, zip em lotes e limpeza. */
class PhotoOriginalsCacheTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private string $cache;

    private string $credentials;

    /** @var array<string, string> id do arquivo no Drive => conteúdo (ausente = 404) */
    private array $drive = [];

    /** @var list<string> */
    private array $downloaded = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->app->instance(PaymentGateway::class, new FakeGateway);

        $this->cache = sys_get_temp_dir().'/kena-cache-teste-'.uniqid();
        config(['kena.photos.originals_cache_path' => $this->cache]);

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $this->credentials = sys_get_temp_dir().'/kena-gcred-'.bin2hex(random_bytes(4)).'.json';
        file_put_contents($this->credentials, json_encode(['client_email' => 'x@y.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['kena.photos.drive.credentials' => $this->credentials]);
        $this->app->forgetInstance(DriveClient::class);

        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'token-falso', 'expires_in' => 3600]);
            }

            $id = basename((string) parse_url($request->url(), PHP_URL_PATH));
            if (! isset($this->drive[$id])) {
                return Http::response(['error' => ['code' => 404, 'message' => 'not found']], 404);
            }
            $this->downloaded[] = $id;

            return Http::response($this->drive[$id]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cache);
        @unlink($this->credentials);

        parent::tearDown();
    }

    public function test_open_with_cache_present_does_not_call_drive_and_keeps_the_file(): void
    {
        $photo = $this->drivePhoto('f1', 'bytes');
        $path = $this->cacheFile($photo, 'em cache');

        $original = app(DrivePhotoOriginalStore::class)->open($photo);

        $this->assertNotNull($original);
        $this->assertFalse($original->temporary);
        $this->assertSame($path, $original->path);
        $this->assertSame([], $this->downloaded);

        // Download pelo HTTP: o arquivo do cache não é apagado depois do envio.
        [$buyer] = $this->buyerWith([$photo]);
        $this->actingAs($buyer)->get(route('photos.mine.download', $photo))->assertOk();
        $this->assertFileExists($path);
        $this->assertSame('em cache', file_get_contents($path));
        $this->assertSame([], $this->downloaded);
    }

    public function test_open_without_cache_downloads_once_then_serves_from_disk(): void
    {
        $photo = $this->drivePhoto('f1', 'conteudo do drive');
        $store = app(DrivePhotoOriginalStore::class);

        $first = $store->open($photo);
        $this->assertNotNull($first);
        $this->assertFalse($first->temporary);
        $this->assertSame('conteudo do drive', file_get_contents($first->path));
        $this->assertSame(['f1'], $this->downloaded);

        $second = $store->open($photo);
        $this->assertSame($first->path, $second->path);
        $this->assertSame(['f1'], $this->downloaded, 'o segundo open() sai do disco');
        $this->assertSame([], $this->partials());
    }

    public function test_drive_failure_leaves_no_partial_file_in_the_cache(): void
    {
        $photo = $this->drivePhoto('sumiu', null);

        $this->assertNull(app(DrivePhotoOriginalStore::class)->open($photo));
        $this->assertFalse(app(DrivePhotoOriginalStore::class)->warm($photo));
        $this->assertSame([], $this->allFiles());
    }

    public function test_repeated_drive_failures_send_a_single_alert_to_the_admin(): void
    {
        Mail::fake();
        config(['kena.alerts.email' => 'ops@kena.test']);
        $store = app(DrivePhotoOriginalStore::class);

        foreach (range(1, 4) as $i) {
            $store->warm($this->drivePhoto('sumiu-'.$i, null));
        }
        Mail::assertNotQueued(OpsAlertMail::class);

        foreach (range(5, 7) as $i) {
            $store->warm($this->drivePhoto('sumiu-'.$i, null));
        }
        Mail::assertQueued(OpsAlertMail::class, 1);
    }

    public function test_committed_file_is_group_writable_and_readable_by_others(): void
    {
        $photo = $this->drivePhoto('f1', 'bytes');

        $original = app(DrivePhotoOriginalStore::class)->open($photo);

        $this->assertSame('0664', substr(sprintf('%o', fileperms($original->path)), -4));
    }

    public function test_unwritable_cache_falls_back_to_a_temporary_download(): void
    {
        $photo = $this->drivePhoto('f1', 'conteudo do drive');
        // O caminho do cache fica "dentro" de um arquivo: não dá para criar a pasta.
        $blocker = sys_get_temp_dir().'/kena-bloqueio-'.uniqid();
        file_put_contents($blocker, 'x');
        config(['kena.photos.originals_cache_path' => $blocker.'/cache']);

        $original = app(DrivePhotoOriginalStore::class)->open($photo);

        $this->assertNotNull($original);
        $this->assertTrue($original->temporary);
        $this->assertSame('conteudo do drive', file_get_contents($original->path));
        $original->release();
        $this->assertFileDoesNotExist($original->path);
        @unlink($blocker);
    }

    public function test_cached_file_without_read_permission_is_not_served_from_the_cache(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root lê qualquer arquivo.');
        }
        $photo = $this->drivePhoto('f1', 'versao do drive');
        $path = $this->cacheFile($photo, 'ilegivel');
        chmod($path, 0000);

        $this->assertNull(app(DrivePhotoOriginalStore::class)->cachedPath($photo));
        $original = app(DrivePhotoOriginalStore::class)->open($photo);

        $this->assertNotNull($original);
        $this->assertSame('versao do drive', file_get_contents($original->path));
        $this->assertSame(['f1'], $this->downloaded);
    }

    public function test_approved_payment_dispatches_warm_jobs_in_small_batches_on_the_default_queue(): void
    {
        Mail::fake();
        Queue::fake();
        $photos = [];
        for ($i = 1; $i <= 12; $i++) {
            $photos[] = $this->drivePhoto("f{$i}", "b{$i}", $i);
        }

        $this->buyerWith($photos);

        Queue::assertPushed(WarmPurchasedOriginals::class, 2);
        Queue::assertPushed(WarmPurchasedOriginals::class, fn (WarmPurchasedOriginals $job): bool => count($job->photoIds) <= 10
            && $job->connection === null && $job->queue === null);
    }

    public function test_job_warms_the_drive_photos_of_the_order(): void
    {
        Mail::fake();
        $a = $this->drivePhoto('f1', 'um', 1);
        $b = $this->drivePhoto('f2', 'dois', 2);
        $this->downloaded = [];

        (new WarmPurchasedOriginals([$a->id, $b->id]))->handle(app(PhotoOriginalStore::class));

        $this->assertEqualsCanonicalizing(['f1', 'f2'], $this->downloaded);
        $this->assertNotNull(app(DrivePhotoOriginalStore::class)->cachedPath($a));
        $this->assertNotNull(app(DrivePhotoOriginalStore::class)->cachedPath($b));

        // Rodar de novo não baixa nada.
        $this->downloaded = [];
        (new WarmPurchasedOriginals([$a->id, $b->id]))->handle(app(PhotoOriginalStore::class));
        $this->assertSame([], $this->downloaded);
    }

    public function test_job_tolerates_a_failing_photo_and_warms_the_rest(): void
    {
        $ok = $this->drivePhoto('f1', 'ok', 1);
        $bad = $this->drivePhoto('sumiu', null, 2);

        (new WarmPurchasedOriginals([$bad->id, $ok->id]))->handle(app(PhotoOriginalStore::class));

        $store = app(DrivePhotoOriginalStore::class);
        $this->assertNotNull($store->cachedPath($ok));
        $this->assertNull($store->cachedPath($bad));
        $this->assertSame([], $this->partials());
    }

    public function test_zip_downloads_uncached_photos_in_batches_and_lists_failures_in_the_readme(): void
    {
        Mail::fake();
        Queue::fake();
        $photos = [];
        for ($i = 1; $i <= 6; $i++) {
            $photos[] = $this->drivePhoto("f{$i}", "original-{$i}", $i);
        }
        $photos[] = $this->drivePhoto('sumiu', null, 7);
        // Uma já em cache: não baixa de novo.
        $this->cacheFile($photos[0], 'original-1');
        [$buyer, $gallery] = $this->buyerWith($photos);

        $response = $this->actingAs($buyer)->get(route('photos.mine.zip', $gallery))->assertOk();
        $entries = $this->zipEntries($response->streamedContent());

        for ($i = 1; $i <= 6; $i++) {
            $this->assertSame("original-{$i}", $entries["IMG_{$i}.jpg"] ?? null);
        }
        $this->assertArrayNotHasKey('IMG_7.jpg', $entries);
        $this->assertStringContainsString('IMG_7.jpg', $entries['LEIA-ME.txt'] ?? '');
        $this->assertNotContains('f1', $this->downloaded);
        $this->assertSame([], $this->partials());
        $this->assertNotNull(app(DrivePhotoOriginalStore::class)->cachedPath($photos[5]), 'o zip deixa o cache aquecido');
    }

    public function test_download_many_isolates_errors_per_file(): void
    {
        $this->drive = ['a' => 'AAA', 'c' => 'CCC'];
        $dir = sys_get_temp_dir().'/kena-dm-'.uniqid();
        mkdir($dir);

        $errors = app(DriveClient::class)->downloadMany([
            'a' => $dir.'/a', 'b' => $dir.'/b', 'c' => $dir.'/c',
        ]);

        $this->assertNull($errors['a']);
        $this->assertNotNull($errors['b']);
        $this->assertNull($errors['c']);
        $this->assertSame('AAA', file_get_contents($dir.'/a'));
        $this->assertSame('CCC', file_get_contents($dir.'/c'));
        $this->assertFileDoesNotExist($dir.'/b');

        File::deleteDirectory($dir);
    }

    public function test_prune_command_deletes_only_old_files(): void
    {
        $old = $this->drivePhoto('f1', 'x', 1);
        $new = $this->drivePhoto('f2', 'y', 2);
        $oldPath = $this->cacheFile($old, 'velho');
        $newPath = $this->cacheFile($new, 'novo');
        touch($oldPath, now()->subDays(61)->getTimestamp());
        touch($newPath, now()->subDays(59)->getTimestamp());

        $this->artisan('kena:prune-originals-cache')->assertSuccessful();

        $this->assertFileDoesNotExist($oldPath);
        $this->assertFileExists($newPath);
    }

    private function drivePhoto(string $fileId, ?string $body, int $n = 1): Photo
    {
        if ($body !== null) {
            $this->drive[$fileId] = $body;
        }
        $gallery = PhotoGallery::first() ?? $this->makeGallery();

        return Photo::create([
            'photo_gallery_id' => $gallery->id,
            'filename' => "IMG_{$n}.jpg",
            'original_ref' => 'drive:'.$fileId,
            'preview_path' => "fotos/{$n}-preview.webp",
            'thumb_path' => "fotos/{$n}-thumb.webp",
            'width' => 400,
            'height' => 300,
            'position' => $n,
        ]);
    }

    private function makeGallery(): PhotoGallery
    {
        return PhotoGallery::create([
            'event_id' => $this->makeSession(1)->event->id,
            'status' => 'published',
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
            'published_at' => now(),
        ]);
    }

    /**
     * Compra paga das fotos dadas (passa por fulfill, que enfileira o aquecimento).
     *
     * @param  array<int, Photo>  $photos
     * @return array{0: User, 1: PhotoGallery}
     */
    private function buyerWith(array $photos): array
    {
        $gallery = PhotoGallery::firstOrFail()->load('event');
        $user = User::factory()->create();
        $order = app(PhotoOrderService::class)->createFromSelection($user, $gallery, array_map(fn (Photo $p): int => $p->id, $photos));
        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'mercadopago',
            'method' => Payment::METHOD_CARD,
            'status' => Payment::STATUS_APPROVED,
            'amount_cents' => $order->total_cents,
            'gateway_payment_id' => 'FAKE-'.$order->id,
        ]);
        app(PhotoOrderService::class)->fulfill($order);
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);

        return [$user, $gallery];
    }

    private function cacheFile(Photo $photo, string $content): string
    {
        $path = $this->cache.'/'.intdiv($photo->id, 1000).'/'.$photo->id.'.jpg';
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $content);

        return $path;
    }

    /** @return list<string> */
    private function allFiles(): array
    {
        return is_dir($this->cache)
            ? array_map(fn ($f) => $f->getPathname(), File::allFiles($this->cache, true))
            : [];
    }

    /** @return list<string> */
    private function partials(): array
    {
        return array_values(array_filter($this->allFiles(), fn (string $f): bool => str_contains(basename($f), '.partial-')));
    }

    /** @return array<string, string> */
    private function zipEntries(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'kena-zip-teste-');
        file_put_contents($path, $content);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'O conteúdo transmitido não é um .zip válido.');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $entries;
    }
}
