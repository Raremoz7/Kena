<?php

namespace App\Jobs;

use App\Models\Photo;
use App\Services\Photos\Drive\DrivePhotoOriginalStore;
use App\Services\Photos\PhotoOriginalStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Aquece o cache local dos originais de fotos recém-compradas, para o primeiro
 * download já sair do disco. Um job por lote pequeno (no máximo BATCH fotos),
 * na fila padrão: não pode ocupar a fila `photos`, que roda um processo só com
 * jobs de horas. Falha de uma foto é registrada e não derruba as outras; o
 * download continua funcionando sem o aquecimento (baixa na hora do Drive).
 */
class WarmPurchasedOriginals implements ShouldQueue
{
    use Queueable;

    public const BATCH = 10;

    public int $tries = 3;

    public int $timeout = 300;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    /** @param  array<int, int>  $photoIds */
    public function __construct(public readonly array $photoIds)
    {
        $this->afterCommit();
    }

    public function handle(PhotoOriginalStore $originals): void
    {
        $photos = Photo::whereIn('id', $this->photoIds)->get()
            ->filter(fn (Photo $photo): bool => DrivePhotoOriginalStore::handles($photo));

        $results = $originals->warmMany($photos);
        $failed = array_keys(array_filter($results, fn (bool $ok): bool => ! $ok));

        if ($failed !== []) {
            Log::warning('Algumas fotos compradas não foram aquecidas no cache.', ['photos' => $failed]);
            // Deixa a fila tentar de novo só se sobrou foto sem cache (tries 3 com backoff).
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 120);
            }
        }
    }
}
