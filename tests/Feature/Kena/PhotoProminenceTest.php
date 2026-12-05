<?php

namespace Tests\Feature\Kena;

use App\Models\PanelUser;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceSharpnessBackfill;
use App\Services\Photos\PhotoOriginal;
use App\Services\Photos\PhotoOriginalStore;
use App\Services\Photos\PhotoProminence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** "Em destaque" x "também aparece": rosto pequeno, incerto ou desfocado vai para o segundo nível. */
class PhotoProminenceTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private PhotoGallery $gallery;

    private PhotoPerson $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $session = $this->makeSession();
        $this->gallery = PhotoGallery::create([
            'event_id' => $session->event_id,
            'status' => 'published',
            'published_at' => now(),
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
        ]);
        $this->ana = $this->gallery->people()->create(['name' => 'Ana', 'face_path' => 'x.webp']);
    }

    private function photo(string $name, ?float $area, string $source = 'auto', ?float $det = null, ?float $sharp = null): Photo
    {
        $photo = Photo::create([
            'photo_gallery_id' => $this->gallery->id, 'filename' => $name, 'preview_path' => 'p', 'thumb_path' => 't',
            'width' => 100, 'height' => 80, 'position' => 1,
        ]);
        $side = $area === null ? null : sqrt($area);
        $photo->people()->attach($this->ana->id, [
            'source' => $source,
            'region' => $side === null ? null : json_encode(['x' => 0.5, 'y' => 0.5, 'w' => $side, 'h' => $side]),
        ]);
        if ($det !== null) {
            PhotoFace::create([
                'photo_id' => $photo->id, 'box' => [0.4, 0.4, 0.1, 0.1], 'embedding' => 'x', 'det_score' => $det,
                'sharpness' => $sharp, 'photo_person_id' => $this->ana->id, 'status' => PhotoFace::AUTO,
            ]);
        }

        return $photo;
    }

    /** @return array<int, list<int>> */
    private function background(): array
    {
        $photos = $this->gallery->photos()->with('people')->get();

        return app(PhotoProminence::class)->background($photos);
    }

    public function test_small_faces_are_background_big_ones_and_manual_tags_are_not(): void
    {
        $big = $this->photo('grande.jpg', 0.02);
        $small = $this->photo('pequena.jpg', 0.001);
        $manualSmall = $this->photo('manual.jpg', 0.001, 'manual');
        $noRegion = $this->photo('sem-regiao.jpg', null);

        $bg = $this->background();

        $this->assertArrayNotHasKey($big->id, $bg);
        $this->assertSame([$this->ana->id], $bg[$small->id]);
        $this->assertArrayNotHasKey($manualSmall->id, $bg);
        $this->assertArrayNotHasKey($noRegion->id, $bg);
    }

    public function test_low_detection_confidence_and_blur_make_a_big_face_background(): void
    {
        $unsure = $this->photo('incerta.jpg', 0.02, det: 0.4);
        $blurry = $this->photo('borrada.jpg', 0.02, det: 0.9, sharp: 3.0);
        $sharp = $this->photo('nitida.jpg', 0.02, det: 0.9, sharp: 120.0);

        $this->assertArrayHasKey($unsure->id, $this->background());
        // Sem limite de nitidez configurado, a nitidez não conta.
        $this->assertArrayNotHasKey($blurry->id, $this->background());

        config(['kena.photos.prominence.min_sharpness' => 20.0]);
        $bg = $this->background();
        $this->assertArrayHasKey($blurry->id, $bg);
        $this->assertArrayNotHasKey($sharp->id, $bg);
    }

    public function test_public_gallery_sends_who_is_in_the_background_of_each_photo(): void
    {
        $big = $this->photo('grande.jpg', 0.02);
        $small = $this->photo('pequena.jpg', 0.001);

        $this->actingAs(PanelUser::factory()->create(), 'painel')
            ->get('/fotos/'.$this->gallery->event->slug)
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('photos', 2)
                ->where('photos.0.background', [])
                ->where('photos.1.background', [$this->ana->id]));
        $this->assertNotNull($big->id.$small->id);
    }

    public function test_backfill_fills_only_sharpness_and_never_touches_tags_or_reviews(): void
    {
        $photo = $this->photo('a.jpg', 0.02, det: 0.9);
        $face = PhotoFace::where('photo_id', $photo->id)->first();
        $face->update(['score' => 0.77, 'status' => PhotoFace::SUGGESTED, 'cluster' => 5]);
        $before = $face->fresh()->only(['photo_person_id', 'score', 'status', 'cluster', 'embedding', 'box', 'updated_at']);

        $detector = new class implements FaceDetector
        {
            public function isAvailable(): bool
            {
                return true;
            }

            public function detect(string $path, ?string $jpegOut = null): array
            {
                throw new \LogicException('o backfill nao pode refazer o reconhecimento');
            }

            public function sharpness(string $path, array $boxes): array
            {
                return array_fill(0, count($boxes), 88.5);
            }
        };
        $this->app->bind(PhotoOriginalStore::class, fn () => new class implements PhotoOriginalStore
        {
            public function has(Photo $photo): bool
            {
                return true;
            }

            public function open(Photo $photo): ?PhotoOriginal
            {
                return new PhotoOriginal(__FILE__, 'a.jpg', 'image/jpeg');
            }

            public function warm(Photo $photo): bool
            {
                return true;
            }

            public function warmMany(iterable $photos): array
            {
                return [];
            }
        });
        $backfill = app(FaceSharpnessBackfill::class);

        $this->assertSame(1, $backfill->pending($this->gallery));

        $sample = $backfill->run($this->gallery, $detector, 10, write: false);
        $this->assertSame(1, $sample['faces']);
        $this->assertNull($face->fresh()->sharpness);

        $result = $backfill->run($this->gallery, $detector);
        $this->assertSame(['photos' => 1, 'faces' => 1, 'failed' => 0], array_intersect_key($result, array_flip(['photos', 'faces', 'failed'])));
        $this->assertEquals(88.5, $face->fresh()->sharpness);
        $this->assertEquals($before, $face->fresh()->only(array_keys($before)));
        $this->assertSame(0, $backfill->pending($this->gallery));
    }
}
