<?php

namespace App\Jobs;

use App\Models\PhotoGallery;
use App\Services\Photos\Drive\DriveClient;
use App\Services\Photos\Drive\DriveException;
use App\Services\Photos\Drive\DriveFoldersSource;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\PhotoImporter;
use App\Services\Photos\SourcePhoto;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;
use Throwable;

/**
 * Importa as fotos da pasta do Drive da galeria. Roda na fila porque baixar e
 * processar centenas de originais leva minutos. O resultado fica na própria
 * galeria (`import_status` e `import_report`) para o painel mostrar.
 */
class ImportPhotosFromDrive implements ShouldQueue
{
    use Queueable;

    // Centenas de originais de 24 MP, com reconhecimento de rostos, passam de uma hora.
    public int $timeout = 10800;

    public int $tries = 1;

    public function __construct(public readonly int $galleryId)
    {
        $this->onConnection(config('kena.photos.queue_connection'));
    }

    public function handle(PhotoImporter $importer, DriveClient $drive, ?FaceDetector $faces = null): void
    {
        $faces ??= app(FaceDetector::class);

        $gallery = PhotoGallery::find($this->galleryId);
        if ($gallery === null) {
            return;
        }

        $gallery->update(['import_status' => 'running', 'import_report' => null]);

        // Originais em alta ocupam bastante memória ao decodificar.
        $limit = ini_get('memory_limit');
        if ($limit !== '-1' && (int) $limit < 1024 && ! str_contains((string) $limit, 'G')) {
            ini_set('memory_limit', '1G');
        }

        // Andamento para a barra do painel, gravado a cada foto.
        $started = now();
        $progress = ['total' => null, 'done' => 0, 'imported' => 0, 'skipped' => 0, 'failed' => 0, 'current' => null];
        $save = function () use ($gallery, &$progress, $started): void {
            $gallery->update(['import_report' => ['progress' => [
                ...$progress,
                'elapsed' => (int) $started->diffInSeconds(now(), true),
            ]]]);
        };

        try {
            $folders = $gallery->driveFolders();
            if ($folders === []) {
                throw new InvalidArgumentException('Cadastre ao menos uma pasta do Drive antes de importar.');
            }

            $source = (new DriveFoldersSource($drive, $folders))
                ->onListed(function (int $total) use (&$progress, $save): void {
                    $progress['total'] = $total;
                    $save();
                });

            $result = $importer->import($gallery, $source, function (SourcePhoto $item, string $outcome) use (&$progress, $save): void {
                $progress['done']++;
                $progress[match ($outcome) {
                    'importada' => 'imported',
                    'existente' => 'skipped',
                    default => 'failed',
                }]++;
                $progress['current'] = $item->filename;
                $save();
            });

            $gallery->update([
                'import_status' => 'done',
                'import_report' => $result->toArray(),
                'import_finished_at' => now(),
            ]);

            // Com referências de rosto, compara as fotos novas logo em seguida.
            if ($faces->isAvailable() && (filled($gallery->faces_folder) || $gallery->people()->whereNotNull('reference_embedding')->exists())) {
                $gallery->update(['faces_status' => 'queued', 'faces_report' => null]);
                RecognizeGalleryFaces::dispatch($gallery->id);
            }
        } catch (DriveException|InvalidArgumentException $e) {
            $this->markFailed($gallery, $e->getMessage());
        }
    }

    public function failed(Throwable $e): void
    {
        $gallery = PhotoGallery::find($this->galleryId);
        if ($gallery !== null) {
            $this->markFailed($gallery, 'A importação parou por um erro inesperado: '.$e->getMessage());
        }
    }

    private function markFailed(PhotoGallery $gallery, string $message): void
    {
        $gallery->update([
            'import_status' => 'failed',
            'import_report' => ['error' => $message],
            'import_finished_at' => now(),
        ]);
    }
}
