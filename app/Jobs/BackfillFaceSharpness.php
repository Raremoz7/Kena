<?php

namespace App\Jobs;

use App\Models\PhotoGallery;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceSharpnessBackfill;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Mede a nitidez dos rostos de uma galeria, na fila das fotos. Só preenche a
 * coluna de nitidez (ver FaceSharpnessBackfill); pode ser repetido sem risco.
 */
class BackfillFaceSharpness implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 7200;

    public int $tries = 1;

    public int $uniqueFor = 7200;

    public function __construct(public readonly int $galleryId)
    {
        $this->onConnection(config('kena.photos.queue_connection'));
    }

    public function uniqueId(): string
    {
        return (string) $this->galleryId;
    }

    public function handle(FaceDetector $detector, FaceSharpnessBackfill $backfill): void
    {
        $gallery = PhotoGallery::find($this->galleryId);
        if ($gallery === null || ! $detector->isAvailable()) {
            return;
        }

        $backfill->run($gallery, $detector);
    }
}
