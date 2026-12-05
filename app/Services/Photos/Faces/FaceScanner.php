<?php

namespace App\Services\Photos\Faces;

use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Services\Photos\PhotoOriginalStore;
use Closure;
use Illuminate\Support\Facades\DB;

/** Acha os rostos das fotos da galeria que ainda não foram analisadas. */
final class FaceScanner
{
    public function __construct(private readonly PhotoOriginalStore $originals) {}

    /**
     * @param  (Closure(int $done, int $total, string $filename): void)|null  $progress
     * @return array{scanned: int, failed: int}
     */
    public function scan(PhotoGallery $gallery, FaceDetector $detector, ?Closure $progress = null): array
    {
        $ids = $gallery->photos()->whereNull('faces_scanned_at')->orderBy('position')->pluck('id');
        $total = $ids->count();
        $result = ['scanned' => 0, 'failed' => 0];

        foreach ($ids as $i => $id) {
            $photo = Photo::whereKey($id)->first();
            if ($photo === null) {
                continue;
            }
            $progress?->__invoke($i, $total, $photo->filename);

            $original = $this->originals->open($photo);
            if ($original === null) {
                $result['failed']++;

                continue;
            }

            try {
                self::store($photo, $detector->detect($original->path));
                $result['scanned']++;
            } catch (FaceDetectorException $e) {
                throw $e;
            } catch (\Throwable) {
                $result['failed']++;
            } finally {
                $original->release();
            }
        }
        $progress?->__invoke($total, $total, '');

        return $result;
    }

    /**
     * Grava os rostos da foto (substitui os anteriores) e marca como analisada.
     *
     * @param  list<DetectedFace>  $faces
     */
    public static function store(Photo $photo, array $faces): void
    {
        DB::transaction(function () use ($photo, $faces): void {
            $photo->faces()->delete();
            foreach ($faces as $face) {
                PhotoFace::create([
                    'photo_id' => $photo->id,
                    'box' => $face->box,
                    'embedding' => $face->embedding,
                    'det_score' => $face->score,
                    'sharpness' => $face->sharpness,
                ]);
            }
            $photo->forceFill(['faces_scanned_at' => now()])->save();
        });
    }
}
