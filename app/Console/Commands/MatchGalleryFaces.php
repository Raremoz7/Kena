<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\Photos\Faces\FaceMatcher;
use Illuminate\Console\Command;

/** Refaz a comparação dos rostos da galeria de um evento, ou só simula e mostra o que mudaria. */
class MatchGalleryFaces extends Command
{
    protected $signature = 'fotos:rostos {slug : Evento da galeria} {--simular : Não grava, só mostra o que mudaria}';

    protected $description = 'Compara os rostos da galeria com as referências (use --simular para ver antes de gravar)';

    public function handle(FaceMatcher $matcher): int
    {
        $event = Event::where('slug', $this->argument('slug'))->first();
        $gallery = $event?->photoGallery;
        if ($gallery === null) {
            $this->error('Evento ou galeria não encontrados.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('simular');
        $result = $matcher->match($gallery, $dry);

        $this->table(['Item', 'Total'], collect($result)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info($dry ? 'Simulação: nada foi gravado.' : 'Comparação gravada.');

        return self::SUCCESS;
    }
}
