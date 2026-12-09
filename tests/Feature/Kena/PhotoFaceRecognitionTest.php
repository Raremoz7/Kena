<?php

namespace Tests\Feature\Kena;

use App\Jobs\RecognizeGalleryFaces;
use App\Models\Event;
use App\Models\PanelUser;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Services\Photos\Faces\DetectedFace;
use App\Services\Photos\Faces\FaceClusterer;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceMatcher;
use App\Services\Photos\Faces\FaceReferenceImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Reconhecimento facial: casamento com as referências e conferência manual no painel. */
class PhotoFaceRecognitionTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private PhotoGallery $gallery;

    private Event $event;

    private PanelUser $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = $this->makeSession()->event;
        $this->gallery = PhotoGallery::create([
            'event_id' => $this->event->id,
            'status' => 'draft',
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
        ]);
        $this->panel = PanelUser::factory()->create();
    }

    /** Vetor unitário cuja semelhança (cosseno) com o eixo $axis é $cos. */
    private static function vec(int $axis, float $cos = 1.0, int $other = 500): string
    {
        $v = array_fill(0, 512, 0.0);
        $v[$axis] = $cos;
        $v[$other] = sqrt(max(0.0, 1 - $cos * $cos));

        return base64_encode(pack('g*', ...$v));
    }

    private function child(string $name, int $axis): PhotoPerson
    {
        return PhotoPerson::create([
            'photo_gallery_id' => $this->gallery->id,
            'name' => $name,
            'reference_embedding' => self::vec($axis),
        ]);
    }

    private function photo(string $name): Photo
    {
        return Photo::create([
            'photo_gallery_id' => $this->gallery->id,
            'filename' => $name,
            'preview_path' => 'fotos/p-'.$name,
            'thumb_path' => 'fotos/t-'.$name,
            'width' => 800,
            'height' => 600,
            'faces_scanned_at' => now(),
        ]);
    }

    private function face(Photo $photo, string $embedding): PhotoFace
    {
        return PhotoFace::create([
            'photo_id' => $photo->id,
            'box' => [0.4, 0.3, 0.1, 0.15],
            'embedding' => $embedding,
            'det_score' => 0.9,
        ]);
    }

    private function tagged(PhotoPerson $person): array
    {
        return DB::table('photo_person')->where('photo_person_id', $person->id)->orderBy('photo_id')
            ->get(['photo_id', 'source'])->map(fn ($r) => [$r->photo_id, $r->source])->all();
    }

    public function test_strong_match_is_tagged_and_medium_becomes_a_suggestion(): void
    {
        $ana = $this->child('Ana', 1);
        $bia = $this->child('Bia', 2);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $p3 = $this->photo('3.jpg');
        $this->face($p1, self::vec(1, 0.7));   // Ana, certeza
        $this->face($p2, self::vec(2, 0.38, 501));  // Bia, sugestão
        $this->face($p3, self::vec(3, 1.0));   // ninguém da lista

        $result = app(FaceMatcher::class)->match($this->gallery);

        $this->assertSame([[$p1->id, 'auto']], $this->tagged($ana));
        $this->assertSame([], $this->tagged($bia));
        $this->assertSame(['faces' => 3, 'auto' => 1, 'suggested' => 1, 'people' => 1], $result);
        $this->assertSame(PhotoFace::SUGGESTED, PhotoFace::where('photo_id', $p2->id)->value('status'));
    }

    public function test_close_second_candidate_is_only_a_suggestion(): void
    {
        $this->child('Ana', 1);
        $this->child('Bia', 2);
        $photo = $this->photo('1.jpg');
        // Parecida com as duas (0,6 e 0,55): não marca sozinho.
        $v = array_fill(0, 512, 0.0);
        $v[1] = 0.6;
        $v[2] = 0.55;
        $v[500] = sqrt(1 - 0.36 - 0.3025);
        $this->face($photo, base64_encode(pack('g*', ...$v)));

        $result = app(FaceMatcher::class)->match($this->gallery);

        $this->assertSame(0, $result['auto']);
        $this->assertSame(1, $result['suggested']);
    }

    public function test_rematch_keeps_manual_and_respects_removals(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $p3 = $this->photo('3.jpg');
        $this->face($p1, self::vec(1, 0.8));
        $this->face($p2, self::vec(1, 0.8));
        app(FaceMatcher::class)->match($this->gallery);

        $this->actingAs($this->panel, 'painel');
        $this->delete("/organizadores/fotos/pessoas/{$ana->id}/fotos/{$p2->id}")->assertRedirect();
        $this->post("/organizadores/fotos/pessoas/{$ana->id}/fotos", ['photo_ids' => [$p3->id]])->assertRedirect();

        app(FaceMatcher::class)->match($this->gallery);

        $this->assertSame([[$p1->id, 'auto'], [$p3->id, 'manual']], $this->tagged($ana));
        $this->assertSame(PhotoFace::REJECTED, PhotoFace::where('photo_id', $p2->id)->value('status'));
    }

    public function test_suggestion_can_be_confirmed_or_rejected(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $f1 = $this->face($p1, self::vec(1, 0.4));
        $f2 = $this->face($p2, self::vec(1, 0.4, 501));
        app(FaceMatcher::class)->match($this->gallery);

        $this->actingAs($this->panel, 'painel');
        $this->post("/organizadores/fotos/rostos/{$f1->id}/confirmar")->assertRedirect();
        $this->post("/organizadores/fotos/rostos/{$f2->id}/recusar")->assertRedirect();

        $this->assertSame([[$p1->id, 'manual']], $this->tagged($ana));
        $this->assertSame(PhotoFace::REJECTED, $f2->fresh()->status);

        // Rodar de novo não desfaz a conferência.
        app(FaceMatcher::class)->match($this->gallery);
        $this->assertSame([[$p1->id, 'manual']], $this->tagged($ana));
        $this->assertSame(PhotoFace::REJECTED, $f2->fresh()->status);
    }

    public function test_person_page_lists_tagged_suggestions_and_others(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $this->photo('3.jpg');
        $this->face($p1, self::vec(1, 0.9));
        $this->face($p2, self::vec(1, 0.4, 501));
        app(FaceMatcher::class)->match($this->gallery);

        $this->actingAs($this->panel, 'painel')
            ->get("/organizadores/fotos/{$this->event->id}/pessoas/{$ana->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('admin/photo-person')
                ->where('person.name', 'Ana')
                ->has('tagged', 1)
                ->where('tagged.0.source', 'auto')
                ->has('tagged.0.box', 4)
                ->has('suggestions', 1)
                ->where('suggestions.0.id', $p2->id)
                ->has('others.data', 2));

        $this->actingAs($this->panel, 'painel')
            ->get("/organizadores/fotos/{$this->event->id}/pessoas")
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('people.0.photoCount', 1)
                ->where('people.0.suggestionCount', 1));
    }

    public function test_cannot_tag_a_photo_from_another_gallery(): void
    {
        $ana = $this->child('Ana', 1);
        $other = PhotoGallery::create([
            'event_id' => $this->makeSession(1)->event->id,
            'status' => 'draft',
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
        ]);
        $foreign = Photo::create([
            'photo_gallery_id' => $other->id, 'filename' => 'x.jpg', 'preview_path' => 'p', 'thumb_path' => 't', 'width' => 1, 'height' => 1,
        ]);

        $this->actingAs($this->panel, 'painel')
            ->post("/organizadores/fotos/pessoas/{$ana->id}/fotos", ['photo_ids' => [$foreign->id]])
            ->assertSessionHasErrors('photo_ids.0');
    }

    public function test_settings_save_several_drive_folders_and_the_faces_folder(): void
    {
        $this->actingAs($this->panel, 'painel')->put("/organizadores/fotos/{$this->event->id}", [
            'description' => '',
            'tiers' => [['min_qty' => 1, 'price' => '35']],
            'drive_folders' => [
                'https://drive.google.com/drive/folders/18ObgEz5BqJy3sZQTWqPVyiFXVYb_fOT2',
                '',
                'https://drive.google.com/drive/folders/1AbcdefghijklmnopqrstuvwxyZ?usp=sharing',
            ],
            'faces_folder' => 'https://drive.google.com/drive/folders/1iHOmPyXL6mn1GnM6zG6i6kTfUBVqoFr0',
        ])->assertSessionHasNoErrors();

        $g = $this->gallery->fresh();
        $this->assertSame(['18ObgEz5BqJy3sZQTWqPVyiFXVYb_fOT2', '1AbcdefghijklmnopqrstuvwxyZ'], $g->driveFolders());
        $this->assertSame('18ObgEz5BqJy3sZQTWqPVyiFXVYb_fOT2', $g->drive_folder);
        $this->assertSame('1iHOmPyXL6mn1GnM6zG6i6kTfUBVqoFr0', $g->faces_folder);

        $this->actingAs($this->panel, 'painel')->get("/organizadores/fotos/{$this->event->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('form.driveFolders', 2)
                ->where('faces.hasFolder', true));
    }

    public function test_recognize_needs_the_engine_and_a_faces_folder(): void
    {
        Queue::fake();
        $url = "/organizadores/fotos/{$this->event->id}/reconhecer-rostos";
        $this->actingAs($this->panel, 'painel');

        // Sem o motor instalado.
        $this->gallery->update(['faces_folder' => '1iHOmPyXL6mn1GnM6zG6i6kTfUBVqoFr0']);
        $this->post($url)->assertSessionHasErrors('faces_folder');

        $this->app->bind(FaceDetector::class, fn () => new class implements FaceDetector
        {
            public function isAvailable(): bool
            {
                return true;
            }

            public function detect(string $path, ?string $jpegOut = null): array
            {
                return [new DetectedFace([0.1, 0.1, 0.2, 0.2], 0.9, base64_encode(pack('g*', ...array_fill(0, 512, 0.0))))];
            }

            public function sharpness(string $path, array $boxes): array
            {
                return array_fill(0, count($boxes), null);
            }
        });

        $this->post($url)->assertSessionHasNoErrors();
        Queue::assertPushed(RecognizeGalleryFaces::class);
        $this->assertSame('queued', $this->gallery->fresh()->faces_status);
    }

    public function test_child_name_comes_from_the_file_name(): void
    {
        $this->assertSame('Alice de Carvalho', FaceReferenceImporter::nameOf('Alice  de Carvalho.HEIC'));
        $this->assertSame('Liz Corrêa', FaceReferenceImporter::nameOf('Liz Corrêa .jpg'));
    }

    /** @return array{0: Photo, 1: Photo, 2: Photo} fotos com o mesmo rosto desconhecido */
    private function unknownTrio(): array
    {
        $this->child('Ana', 1);
        $this->face($this->photo('ana.jpg'), self::vec(1, 0.95));
        $photos = [$this->photo('a.jpg'), $this->photo('b.jpg'), $this->photo('c.jpg')];
        foreach ($photos as $photo) {
            $this->face($photo, self::vec(7));
        }
        $this->face($this->photo('sozinho.jpg'), self::vec(9));

        app(FaceMatcher::class)->match($this->gallery);
        $this->assertSame(1, app(FaceClusterer::class)->cluster($this->gallery));

        return $photos;
    }

    public function test_unknown_faces_are_grouped_and_can_be_named(): void
    {
        [$a, $b, $c] = $this->unknownTrio();

        $this->actingAs($this->panel, 'painel')
            ->get("/organizadores/fotos/{$this->event->id}/pessoas")
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('unknownGroups', 1)
                ->where('unknownGroups.0.photoCount', 3));

        $this->post("/organizadores/fotos/{$this->event->id}/desconhecidos/1/nomear", ['name' => ' Professora '])
            ->assertSessionHasNoErrors()->assertRedirect();

        $teacher = PhotoPerson::where('name', 'Professora')->firstOrFail();
        $this->assertSame([[$a->id, 'manual'], [$b->id, 'manual'], [$c->id, 'manual']], $this->tagged($teacher));
        $this->assertNotNull($teacher->reference_embedding);

        // Reconhecer de novo não desfaz nem recria o grupo.
        app(FaceMatcher::class)->match($this->gallery);
        $this->assertSame(0, app(FaceClusterer::class)->cluster($this->gallery));
        $this->assertCount(3, $this->tagged($teacher));
    }

    public function test_unknown_group_joins_person_with_same_name_or_is_ignored(): void
    {
        [$a] = $this->unknownTrio();
        $ana = PhotoPerson::where('name', 'Ana')->firstOrFail();

        $this->actingAs($this->panel, 'painel')
            ->post("/organizadores/fotos/{$this->event->id}/desconhecidos/1/nomear", ['name' => 'ana'])
            ->assertRedirect();
        $this->assertSame(1, PhotoPerson::where('photo_gallery_id', $this->gallery->id)->count());
        $this->assertContains([$a->id, 'manual'], $this->tagged($ana));

        // Outro grupo: ignorar tira da lista e o reconhecimento não o traz de volta.
        $others = [$this->photo('d.jpg'), $this->photo('e.jpg')];
        foreach ($others as $photo) {
            $this->face($photo, self::vec(20));
        }
        app(FaceMatcher::class)->match($this->gallery);
        $this->assertSame(1, app(FaceClusterer::class)->cluster($this->gallery));

        $this->post("/organizadores/fotos/{$this->event->id}/desconhecidos/1/ignorar")->assertRedirect();
        app(FaceMatcher::class)->match($this->gallery);
        $this->assertSame(0, app(FaceClusterer::class)->cluster($this->gallery));
        $this->assertSame(2, PhotoFace::where('status', PhotoFace::IGNORED)->count());

        $this->post("/organizadores/fotos/{$this->event->id}/desconhecidos/1/ignorar")->assertNotFound();
    }

    public function test_certain_faces_become_extra_references_for_the_rest(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $this->face($p1, self::vec(1, 0.7)); // certeza pela referência
        // Parecido com o rosto acima (0,89), mas só 0,3 da foto de referência: sozinho não passava.
        $this->face($p2, self::vec(1, 0.3));

        $result = app(FaceMatcher::class)->match($this->gallery);

        $this->assertSame([[$p1->id, 'auto'], [$p2->id, 'auto']], $this->tagged($ana));
        $this->assertSame(2, $result['auto']);
    }

    public function test_rejected_face_never_serves_as_reference(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $bad = $this->face($p1, self::vec(1, 0.7));
        $bad->update(['status' => PhotoFace::REJECTED]);
        $this->face($p2, self::vec(1, 0.3));

        app(FaceMatcher::class)->match($this->gallery);

        $this->assertSame([], $this->tagged($ana));
    }

    public function test_dry_run_reports_changes_without_saving(): void
    {
        $ana = $this->child('Ana', 1);
        $p1 = $this->photo('1.jpg');
        $p2 = $this->photo('2.jpg');
        $this->face($p1, self::vec(1, 0.7));
        $this->face($p2, self::vec(1, 0.3));

        $result = app(FaceMatcher::class)->match($this->gallery, true);

        $this->assertSame(2, $result['new_auto']);
        $this->assertSame(2, $result['unknown_resolved']);
        $this->assertSame([], $this->tagged($ana));
        $this->assertSame(0, PhotoFace::whereNotNull('status')->count());
    }
}
