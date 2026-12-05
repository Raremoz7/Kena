<?php

namespace App\Services\Photos\Faces;

use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Services\Photos\PhotoOriginalStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mede a nitidez dos rostos que ainda não têm. Só preenche `photo_faces.sharpness`:
 * não refaz o reconhecimento e não mexe em pessoa, status, pontuação nem revisão.
 * Pode ser interrompido e repetido, porque só pega o que ainda está sem medida.
 */
final class FaceSharpnessBackfill
{
    public function __construct(private readonly PhotoOriginalStore $originals) {}

    /** @return int quantas fotos ainda têm rosto sem nitidez medida */
    public function pending(PhotoGallery $gallery): int
    {
        return $this->pendingQuery($gallery)->distinct()->count('photo_id');
    }

    /**
     * @param  int|null  $limit  só as primeiras N fotos (amostra)
     * @param  bool  $write  false = só mede e devolve os números, sem gravar
     * @return array{photos: int, faces: int, failed: int, values: list<array{0: float, 1: float}>} values = [área, nitidez]
     */
    public function run(PhotoGallery $gallery, FaceDetector $detector, ?int $limit = null, bool $write = true): array
    {
        $ids = $this->pendingQuery($gallery)->distinct()->orderBy('photo_id')->pluck('photo_id');
        if ($limit !== null) {
            $ids = $ids->take($limit);
        }

        $result = ['photos' => 0, 'faces' => 0, 'failed' => 0, 'values' => []];

        foreach ($ids as $id) {
            $photo = Photo::whereKey($id)->first();
            if ($photo === null) {
                continue;
            }

            $faces = PhotoFace::where('photo_id', $id)->whereNull('sharpness')->orderBy('id')->get(['id', 'box']);
            $original = $this->originals->open($photo);
            if ($original === null) {
                $result['failed']++;

                continue;
            }

            try {
                $boxes = [];
                foreach ($faces as $f) {
                    $boxes[] = [(float) $f->box[0], (float) $f->box[1], (float) $f->box[2], (float) $f->box[3]];
                }
                $values = $detector->sharpness($original->path, $boxes);

                foreach ($faces->values() as $i => $face) {
                    $value = $values[$i] ?? null;
                    if ($value === null) {
                        continue;
                    }
                    if ($write) {
                        // Direto na tabela: sem tocar em updated_at nem em nenhum outro campo.
                        DB::table($face->getTable())->where('id', $face->id)->update(['sharpness' => $value]);
                    }
                    $result['faces']++;
                    $result['values'][] = [(float) $face->box[2] * (float) $face->box[3], $value];
                }
                $result['photos']++;
            } catch (FaceDetectorException $e) {
                throw $e;
            } catch (\Throwable) {
                $result['failed']++;
            } finally {
                $original->release();
            }
        }

        return $result;
    }

    /** @return Builder<PhotoFace> */
    private function pendingQuery(PhotoGallery $gallery)
    {
        return PhotoFace::whereIn('photo_id', $gallery->photos()->select('id'))->whereNull('sharpness');
    }
}
