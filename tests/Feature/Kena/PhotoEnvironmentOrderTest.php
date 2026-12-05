<?php

namespace Tests\Feature\Kena;

use App\Models\Photo;
use App\Models\PhotoGallery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Ordem da galeria por ambiente: Apresentação, Bastidor, Ensaio, pela pasta ou pelo nome do arquivo. */
class PhotoEnvironmentOrderTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    public function test_orders_by_environment_then_position(): void
    {
        $session = $this->makeSession();
        $gallery = PhotoGallery::create([
            'event_id' => $session->event_id,
            'status' => 'published',
            'published_at' => now(),
            'price_tiers' => [['min_qty' => 1, 'unit_price_cents' => 3500]],
        ]);
        $studio = $gallery->groups()->create(['name' => 'Estúdio', 'position' => 1]);
        $stage = $gallery->groups()->create(['name' => 'Turma Flocos', 'position' => 2]);
        $back = $gallery->groups()->create(['name' => 'Bastidores', 'position' => 3]);

        $make = fn (string $name, ?int $group, int $position): Photo => Photo::create([
            'photo_gallery_id' => $gallery->id, 'photo_group_id' => $group, 'filename' => $name,
            'preview_path' => 'p', 'thumb_path' => 't', 'width' => 10, 'height' => 10, 'position' => $position,
        ]);

        $make('sem', null, 1);
        $make('bastidor', $back->id, 2);
        $make('palco2', $stage->id, 4);
        $make('palco1', $stage->id, 3);
        $make('estudio', $studio->id, 5);
        $make('Fotos Studio - 14-11-1.jpg', null, 6);
        $make('camarim-1.jpg', null, 0);

        $this->assertSame(
            ['sem', 'palco1', 'palco2', 'camarim-1.jpg', 'bastidor', 'estudio', 'Fotos Studio - 14-11-1.jpg'],
            $gallery->photosForSale()->pluck('filename')->all(),
        );
        $this->assertSame(
            ['sem', 'palco1', 'palco2', 'camarim-1.jpg', 'bastidor', 'estudio', 'Fotos Studio - 14-11-1.jpg'],
            $gallery->photos()->orderedByEnvironment()->paginate(10)->pluck('filename')->all(),
        );
    }
}
