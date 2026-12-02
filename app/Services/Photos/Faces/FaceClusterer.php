<?php

namespace App\Services\Photos\Faces;

use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use Illuminate\Support\Facades\DB;

/**
 * Agrupa os rostos que não bateram com nenhuma criança da lista: cada grupo
 * é provavelmente a mesma pessoa (uma aluna sem foto de referência, a
 * professora, a organizadora). A equipe dá nome ao grupo ou o ignora.
 *
 * - Rosto pequeno demais (plateia ao fundo) ou detecção fraca fica de fora.
 * - Agrupa pelo centro de cada grupo (média das assinaturas), do maior rosto
 *   para o menor: o rosto nítido define o grupo antes dos borrados.
 * - Só vira grupo quem aparece em pelo menos `min_photos` fotos diferentes.
 *
 * Refaz tudo a cada chamada; o número do grupo vale até a próxima.
 */
final class FaceClusterer
{
    /** @return int quantidade de grupos */
    public function cluster(PhotoGallery $gallery): int
    {
        $threshold = (float) config('kena.photos.faces.cluster_threshold', 0.5);
        $minWidth = (float) config('kena.photos.faces.cluster_min_width', 0.02);
        $minPhotos = (int) config('kena.photos.faces.cluster_min_photos', 2);

        $photoIds = $gallery->photos()->pluck('id');

        $faces = [];
        foreach (PhotoFace::whereIn('photo_id', $photoIds)->whereNull('status')->where('det_score', '>=', 0.6)
            ->get(['id', 'photo_id', 'box', 'embedding']) as $face) {
            $width = (float) ($face->box[2] ?? 0);
            $vector = $width >= $minWidth ? FaceMatcher::decode($face->embedding) : null;
            if ($vector !== null) {
                $faces[] = ['id' => $face->id, 'photo' => $face->photo_id, 'width' => $width, 'vector' => $vector];
            }
        }
        usort($faces, fn (array $a, array $b): int => $b['width'] <=> $a['width']);

        /** @var list<array{sum: list<float>, center: list<float>, faces: list<int>, photos: array<int, true>}> $groups */
        $groups = [];
        foreach ($faces as $face) {
            $best = null;
            $bestScore = $threshold;
            foreach ($groups as $i => $group) {
                $score = self::dot($face['vector'], $group['center']);
                if ($score >= $bestScore) {
                    $best = $i;
                    $bestScore = $score;
                }
            }

            if ($best === null) {
                $groups[] = ['sum' => $face['vector'], 'center' => $face['vector'], 'faces' => [$face['id']], 'photos' => [$face['photo'] => true]];

                continue;
            }

            $group = $groups[$best];
            $sum = $group['sum'];
            foreach ($face['vector'] as $k => $value) {
                $sum[$k] += $value;
            }
            $group['sum'] = $sum;
            $group['center'] = self::normalize($sum);
            $group['faces'][] = $face['id'];
            $group['photos'][$face['photo']] = true;
            $groups[$best] = $group;
        }

        $groups = array_values(array_filter($groups, fn (array $g): bool => count($g['photos']) >= $minPhotos));
        usort($groups, fn (array $a, array $b): int => count($b['photos']) <=> count($a['photos']));

        DB::transaction(function () use ($photoIds, $groups): void {
            PhotoFace::whereIn('photo_id', $photoIds)->whereNotNull('cluster')->update(['cluster' => null]);
            foreach ($groups as $i => $group) {
                foreach (array_chunk($group['faces'], 500) as $chunk) {
                    PhotoFace::whereIn('id', $chunk)->update(['cluster' => $i + 1]);
                }
            }
        });

        return count($groups);
    }

    /**
     * Assinatura média de um grupo, normalizada: serve de referência para a
     * pessoa nova quando a equipe dá nome ao grupo.
     *
     * @param  iterable<PhotoFace>  $faces
     */
    public static function center(iterable $faces): ?string
    {
        $sum = null;
        foreach ($faces as $face) {
            $vector = FaceMatcher::decode($face->embedding);
            if ($vector === null) {
                continue;
            }
            if ($sum === null) {
                $sum = $vector;

                continue;
            }
            foreach ($vector as $k => $value) {
                $sum[$k] += $value;
            }
        }

        return $sum === null ? null : base64_encode(pack('g*', ...self::normalize($sum)));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $k => $value) {
            $sum += $value * $b[$k];
        }

        return $sum;
    }

    /**
     * @param  array<int, float>  $vector
     * @return list<float>
     */
    private static function normalize(array $vector): array
    {
        $length = sqrt(array_sum(array_map(fn (float $x): float => $x * $x, $vector))) ?: 1.0;

        return array_values(array_map(fn (float $x): float => $x / $length, $vector));
    }
}
