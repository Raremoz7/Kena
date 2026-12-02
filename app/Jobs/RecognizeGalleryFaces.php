<?php

namespace App\Jobs;

use App\Models\PhotoGallery;
use App\Services\Photos\Drive\DriveException;
use App\Services\Photos\Faces\FaceClusterer;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceDetectorException;
use App\Services\Photos\Faces\FaceMatcher;
use App\Services\Photos\Faces\FaceReferenceImporter;
use App\Services\Photos\Faces\FaceScanner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;
use Throwable;

/**
 * Reconhecimento facial da galeria, em três etapas: lê as fotos de
 * referência (uma por criança), acha os rostos das fotos ainda não
 * analisadas e compara tudo. O andamento fica em `faces_report.progress`
 * para a barra do painel.
 */
class RecognizeGalleryFaces implements ShouldBeUnique, ShouldQueue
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

    public function handle(FaceDetector $detector, FaceReferenceImporter $references, FaceScanner $scanner, FaceMatcher $matcher, FaceClusterer $clusterer): void
    {
        $gallery = PhotoGallery::find($this->galleryId);
        if ($gallery === null) {
            return;
        }

        $gallery->update(['faces_status' => 'running', 'faces_report' => null]);

        $started = now();
        $save = function (string $stage, int $done, ?int $total, string $current = '') use ($gallery, $started): void {
            $gallery->update(['faces_report' => ['progress' => [
                'stage' => $stage,
                'done' => $done,
                'total' => $total,
                'current' => $current !== '' ? $current : null,
                'elapsed' => (int) $started->diffInSeconds(now(), true),
            ]]]);
        };

        try {
            if (! $detector->isAvailable()) {
                throw new FaceDetectorException('O reconhecimento de rostos não está instalado neste servidor.');
            }

            $refReport = null;
            if (filled($gallery->faces_folder)) {
                $save('referencias', 0, null);
                $refReport = $references->import($gallery, $detector, fn (int $d, int $t, string $n) => $save('referencias', $d, $t, $n));
            }

            $scan = $scanner->scan($gallery, $detector, fn (int $d, int $t, string $f) => $save('fotos', $d, $t, $f));

            $save('comparando', 0, null);
            $match = $matcher->match($gallery);
            $unknownGroups = $clusterer->cluster($gallery);

            $gallery->update([
                'faces_status' => 'done',
                'faces_finished_at' => now(),
                'faces_report' => [
                    'references' => $refReport['references'] ?? 0,
                    'unchanged' => $refReport['unchanged'] ?? 0,
                    'noFace' => array_slice($refReport['noFace'] ?? [], 0, 50),
                    'ignored' => array_slice($refReport['ignored'] ?? [], 0, 50),
                    'scanned' => $scan['scanned'],
                    'scanFailed' => $scan['failed'],
                    ...$match,
                    'unknownGroups' => $unknownGroups,
                ],
            ]);
        } catch (FaceDetectorException|DriveException|InvalidArgumentException $e) {
            $this->markFailed($gallery, $e->getMessage());
        }
    }

    public function failed(Throwable $e): void
    {
        $gallery = PhotoGallery::find($this->galleryId);
        if ($gallery !== null) {
            $this->markFailed($gallery, 'O reconhecimento parou por um erro inesperado: '.$e->getMessage());
        }
    }

    private function markFailed(PhotoGallery $gallery, string $message): void
    {
        $gallery->update([
            'faces_status' => 'failed',
            'faces_report' => ['error' => $message],
            'faces_finished_at' => now(),
        ]);
    }
}
