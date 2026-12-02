<?php

namespace App\Support;

use App\Models\PhotoPerson;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Endereço das imagens das galerias (miniatura, prévia, rosto) com uma
 * versão no fim. Quando as imagens são refeitas (marca d'água nova), a
 * versão muda e todo navegador baixa de novo em vez de usar o que guardou.
 */
final class PhotoImageUrl
{
    private const CACHE_KEY = 'photos:image-version';

    public static function photo(int $photoId, string $variant): string
    {
        return route('photos.image', ['photo' => $photoId, 'variant' => $variant, 'v' => self::version()], false);
    }

    public static function face(PhotoPerson $person): string
    {
        return route('photos.face', ['person' => $person, 'v' => self::version()], false);
    }

    public static function version(): string
    {
        return (string) Cache::rememberForever(self::CACHE_KEY, fn (): string => Str::lower(Str::random(6)));
    }

    /** Chame depois de refazer as imagens: os endereços mudam e o cache antigo deixa de valer. */
    public static function bump(): void
    {
        Cache::forever(self::CACHE_KEY, Str::lower(Str::random(6)));
    }
}
