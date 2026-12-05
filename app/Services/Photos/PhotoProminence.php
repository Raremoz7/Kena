<?php

namespace App\Services\Photos;

use App\Models\Photo;
use App\Models\PhotoFace;
use Illuminate\Support\Collection;

/**
 * Separa, em cada foto, as crianças que aparecem em destaque das que estão só ao
 * fundo (rosto pequeno, desfocado ou mal detectado). O reconhecimento marca até
 * quem está no fundo, e isso poluiria a galeria de quem procura a própria filha.
 *
 * Nenhuma foto some: quem filtra por uma criança vê primeiro as fotos em que ela
 * é destaque e, recolhidas, as em que ela está ao fundo. Os limites ficam em
 * config('kena.photos.prominence').
 */
final class PhotoProminence
{
    /**
     * @param  Collection<int, Photo>  $photos  com a relação `people` carregada (pivô incluso)
     * @return array<int, list<int>> id da foto => ids das crianças que estão ao fundo nela
     */
    public function background(Collection $photos): array
    {
        $minArea = (float) config('kena.photos.prominence.min_area', 0.0025);
        $minDet = (float) config('kena.photos.prominence.min_det', 0.6);
        $minSharp = config('kena.photos.prominence.min_sharpness');
        $minSharp = $minSharp === null ? null : (float) $minSharp;

        $faces = [];
        $rows = PhotoFace::whereIn('photo_id', $photos->pluck('id')->all())
            ->whereNotNull('photo_person_id')
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [PhotoFace::REJECTED, PhotoFace::IGNORED]))
            ->get(['photo_id', 'photo_person_id', 'det_score', 'sharpness']);
        foreach ($rows as $row) {
            $key = $row->photo_id.':'.$row->photo_person_id;
            if (! isset($faces[$key]) || $faces[$key]->det_score < $row->det_score) {
                $faces[$key] = $row;
            }
        }

        $out = [];
        foreach ($photos as $photo) {
            foreach ($photo->people as $person) {
                /** @var object{source: string|null, region: string|null} $pivot */
                $pivot = $person->getRelation('pivot');
                // O que a equipe marcou ou confirmou à mão é destaque, sem discussão.
                if ($pivot->source === 'manual') {
                    continue;
                }

                $region = is_string($pivot->region) ? json_decode($pivot->region, true) : null;
                $area = is_array($region) && isset($region['w'], $region['h']) ? (float) $region['w'] * (float) $region['h'] : null;
                $face = $faces[$photo->id.':'.$person->id] ?? null;

                $small = $area !== null && $area < $minArea;
                $blurry = $minSharp !== null && $face?->sharpness !== null && $face->sharpness < $minSharp;
                $unsure = $face !== null && $face->det_score < $minDet;

                if ($small || $blurry || $unsure) {
                    $out[$photo->id][] = $person->id;
                }
            }
        }

        return $out;
    }
}
