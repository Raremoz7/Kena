<?php

namespace App\Console\Commands;

use App\Jobs\BackfillFaceSharpness;
use App\Models\Event;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceDetectorException;
use App\Services\Photos\Faces\FaceSharpnessBackfill;
use Illuminate\Console\Command;

/**
 * Mede a nitidez dos rostos já reconhecidos de um evento, sem refazer o reconhecimento.
 * Sem opção, só diz quantas fotos faltam. --amostra=N mede N fotos e mostra a distribuição
 * sem gravar (serve para calibrar o limite). --gravar manda medir tudo para a fila das fotos.
 */
class MeasureFaceSharpness extends Command
{
    protected $signature = 'fotos:nitidez {slug : Evento da galeria} {--amostra= : Mede N fotos e mostra a distribuição, sem gravar} {--gravar : Mede tudo na fila das fotos}';

    protected $description = 'Mede a nitidez dos rostos já reconhecidos (sem refazer o reconhecimento)';

    public function handle(FaceSharpnessBackfill $backfill, FaceDetector $detector): int
    {
        $gallery = Event::where('slug', $this->argument('slug'))->first()?->photoGallery;
        if ($gallery === null) {
            $this->error('Evento ou galeria não encontrados.');

            return self::FAILURE;
        }

        $pending = $backfill->pending($gallery);
        $this->info("Fotos com rosto sem nitidez medida: {$pending}");

        if ($this->option('amostra') !== null) {
            if (! $detector->isAvailable()) {
                $this->error('O reconhecimento de rostos não está instalado neste servidor.');

                return self::FAILURE;
            }

            try {
                $r = $backfill->run($gallery, $detector, max(1, (int) $this->option('amostra')), write: false);
            } catch (FaceDetectorException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->line("Amostra: {$r['photos']} fotos, {$r['faces']} rostos, {$r['failed']} falhas. Nada foi gravado.");
            $this->distribution($r['values']);

            return self::SUCCESS;
        }

        if ($this->option('gravar')) {
            BackfillFaceSharpness::dispatch($gallery->id);
            $this->info('Medição enviada para a fila das fotos. Só preenche a nitidez; marcações e revisões não mudam.');
        }

        return self::SUCCESS;
    }

    /** @param  list<array{0: float, 1: float}>  $values */
    private function distribution(array $values): void
    {
        if ($values === []) {
            return;
        }

        $groups = ['área < 0,25%' => [], 'área 0,25% a 1%' => [], 'área >= 1%' => []];
        foreach ($values as [$area, $sharp]) {
            $key = $area < 0.0025 ? 'área < 0,25%' : ($area < 0.01 ? 'área 0,25% a 1%' : 'área >= 1%');
            $groups[$key][] = $sharp;
        }

        $rows = [];
        foreach (['todos' => array_column($values, 1)] + $groups as $label => $list) {
            if ($list === []) {
                continue;
            }
            sort($list);
            $n = count($list);
            $at = fn (int $p): float => $list[min($n - 1, (int) ($n * $p / 100))];
            $rows[] = [$label, $n, $at(10), $at(25), $at(50), $at(75), $at(90)];
        }

        $this->table(['Grupo', 'Rostos', 'p10', 'p25', 'p50', 'p75', 'p90'], $rows);
    }
}
