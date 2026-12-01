<?php

namespace App\Services\Photos\Faces;

use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Services\Photos\Drive\DriveClient;
use App\Services\Photos\Drive\DriveFolderSource;
use App\Services\Photos\PhotoRenditions;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Lê a pasta de referências: uma foto por criança, com o nome dela no nome
 * do arquivo ("Alice Braga.HEIC"). Cada foto vira a assinatura da criança e
 * o rostinho que aparece no filtro da galeria. Subpastas ficam de fora (sem
 * nome no arquivo não dá para saber de quem é).
 */
final class FaceReferenceImporter
{
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/heic', 'image/heif', 'image/webp'];

    public function __construct(
        private readonly DriveClient $drive,
        private readonly PhotoRenditions $renditions,
    ) {}

    /**
     * @param  (Closure(int $done, int $total, string $name): void)|null  $progress
     * @return array{references: int, unchanged: int, noFace: list<string>, ignored: list<string>}
     */
    public function import(PhotoGallery $gallery, FaceDetector $detector, ?Closure $progress = null): array
    {
        $folderId = DriveFolderSource::extractId((string) $gallery->faces_folder);
        if ($folderId === null) {
            throw new InvalidArgumentException('Não entendi o link da pasta de rostos. Cole o link da pasta (drive.google.com/drive/folders/...).');
        }
        $this->drive->folder($folderId);

        $files = [];
        $ignored = [];
        foreach ($this->drive->children($folderId) as $child) {
            $mime = $child['mimeType'];
            $name = $child['name'];
            if (in_array($mime, self::IMAGE_TYPES, true) || preg_match('/\.(jpe?g|png|heic|heif|webp)$/i', $name)) {
                $files[] = $child;
            } elseif ($mime !== 'application/vnd.google-apps.folder') {
                $ignored[] = $name;
            } else {
                $ignored[] = $name.'/ (subpasta)';
            }
        }

        $people = $gallery->people()->get()->keyBy(fn (PhotoPerson $p): string => self::key($p->name));
        $report = ['references' => 0, 'unchanged' => 0, 'noFace' => [], 'ignored' => $ignored];
        $total = count($files);

        foreach ($files as $i => $file) {
            $name = self::nameOf((string) $file['name']);
            $progress?->__invoke($i, $total, $name);

            if ($name === '') {
                $report['ignored'][] = (string) $file['name'];

                continue;
            }

            $person = $people[self::key($name)] ?? null;
            if ($person !== null && $person->reference_ref === $file['id'] && filled($person->reference_embedding)) {
                $report['unchanged']++;

                continue;
            }

            $tmp = (string) tempnam(sys_get_temp_dir(), 'kena-ref-');
            $jpeg = $tmp.'.jpg';
            try {
                $this->drive->download((string) $file['id'], $tmp);
                $faces = $detector->detect($tmp, $jpeg);
                if ($faces === []) {
                    $report['noFace'][] = $name;

                    continue;
                }

                // Foto de referência: a criança é o maior rosto.
                usort($faces, fn (DetectedFace $a, DetectedFace $b): int => $b->area() <=> $a->area());
                $face = $faces[0];

                $person ??= $people[self::key($name)] = $gallery->people()->create(['name' => $name]);
                $person->update([
                    'reference_embedding' => $face->embedding,
                    'reference_ref' => $file['id'],
                    'face_path' => $this->crop($jpeg, $face, $person) ?? $person->face_path,
                ]);
                $report['references']++;
            } catch (FaceDetectorException $e) {
                throw $e;
            } catch (Throwable $e) {
                $report['noFace'][] = $name.' ('.$e->getMessage().')';
            } finally {
                @unlink($tmp);
                @unlink($jpeg);
            }
        }
        $progress?->__invoke($total, $total, '');

        return $report;
    }

    /** Nome da criança a partir do arquivo: sem extensão, sem espaços sobrando. */
    public static function nameOf(string $filename): string
    {
        $name = preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', $filename) ?? $filename;

        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private static function key(string $name): string
    {
        return mb_strtolower(self::nameOf($name));
    }

    private function crop(string $jpeg, DetectedFace $face, PhotoPerson $person): ?string
    {
        $image = is_file($jpeg) ? @imagecreatefromjpeg($jpeg) : false;
        if ($image === false) {
            return null;
        }

        try {
            return $this->renditions->face(
                $image,
                $face->region(),
                sprintf('fotos/%d/rostos/%d.webp', $person->photo_gallery_id, $person->id),
            )['path'];
        } finally {
            imagedestroy($image);
        }
    }
}
