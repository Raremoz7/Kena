<?php

namespace App\Services\Photos\Drive;

use App\Models\Photo;
use App\Services\Photos\PhotoOriginal;
use App\Services\Photos\PhotoOriginalStore;
use Illuminate\Support\Facades\Log;

/**
 * Originais guardados no Google Drive (`original_ref` = `drive:<id>`). O Drive
 * continua sendo a fonte; cada original baixado fica num cache em disco local
 * (config kena.photos.originals_cache_path, descartável) e os próximos
 * downloads saem direto dele. O comprador nunca recebe link do Drive.
 *
 * O arquivo em cache é permanente do ponto de vista de quem entrega
 * (`temporary: false`); a limpeza é o comando kena:prune-originals-cache.
 */
class DrivePhotoOriginalStore implements PhotoOriginalStore
{
    public function __construct(private readonly DriveClient $drive) {}

    public static function handles(Photo $photo): bool
    {
        return str_starts_with((string) $photo->original_ref, DriveFolderSource::REF_PREFIX);
    }

    /** Barato: só olha a referência, sem chamar o Drive (a lista de "minhas fotos" usa isto). */
    public function has(Photo $photo): bool
    {
        return self::handles($photo) && $this->fileId($photo) !== '';
    }

    public function open(Photo $photo): ?PhotoOriginal
    {
        if (! $this->has($photo)) {
            return null;
        }

        $cached = $this->cachedPath($photo);
        if ($cached === null) {
            if (! $this->warm($photo)) {
                return null;
            }
            $cached = $this->cachedPath($photo);
            if ($cached === null) {
                return null;
            }
        } else {
            // Marca o uso: a limpeza apaga o que não é tocado há muito tempo.
            @touch($cached);
        }

        return new PhotoOriginal(
            path: $cached,
            downloadName: self::downloadName($photo),
            mimeType: 'image/jpeg',
            temporary: false,
        );
    }

    /** Garante o original no cache. Falha (Drive fora, sem permissão no disco) devolve false e não deixa parcial. */
    public function warm(Photo $photo): bool
    {
        if (! $this->has($photo)) {
            return false;
        }
        if ($this->cachedPath($photo) !== null) {
            return true;
        }

        $destination = $this->partialPath($photo);
        if ($destination === null) {
            return false;
        }

        try {
            $this->drive->download($this->fileId($photo), $destination);
        } catch (DriveException $e) {
            @unlink($destination);
            Log::error('Falha ao baixar o original do Drive.', ['photo' => $photo->id, 'erro' => $e->getMessage()]);

            return false;
        }

        return $this->commit($photo, $destination);
    }

    /**
     * Aquece várias fotos em paralelo (4 por vez). Fotos já em cache não são baixadas.
     *
     * @param  iterable<Photo>  $photos
     * @return array<int, bool> id da foto => está em cache agora
     */
    public function warmMany(iterable $photos): array
    {
        $result = [];
        $pending = [];
        foreach ($photos as $photo) {
            if (! $this->has($photo)) {
                $result[$photo->id] = false;
            } elseif ($this->cachedPath($photo) !== null) {
                $result[$photo->id] = true;
            } elseif (($partial = $this->partialPath($photo)) === null) {
                $result[$photo->id] = false;
            } else {
                $pending[$photo->id] = [$photo, $partial];
            }
        }

        if ($pending === []) {
            return $result;
        }

        $destinations = [];
        foreach ($pending as [$photo, $partial]) {
            $destinations[$this->fileId($photo)] = $partial;
        }

        $errors = $this->drive->downloadMany($destinations, 4);

        foreach ($pending as $photoId => [$photo, $partial]) {
            $fileId = $this->fileId($photo);
            $error = array_key_exists($fileId, $errors) ? $errors[$fileId] : 'sem resposta';
            if ($error !== null) {
                @unlink($partial);
                Log::error('Falha ao baixar o original do Drive.', ['photo' => $photoId, 'erro' => $error]);
                $result[$photoId] = false;

                continue;
            }
            $result[$photoId] = $this->commit($photo, $partial);
        }

        return $result;
    }

    /** Caminho do original em cache, se existir e não estiver vazio. */
    public function cachedPath(Photo $photo): ?string
    {
        $path = $this->finalPath($photo);

        return is_file($path) && filesize($path) > 0 ? $path : null;
    }

    /** Move o parcial para o lugar final de uma vez (rename atômico), só se tiver conteúdo. */
    private function commit(Photo $photo, string $partial): bool
    {
        if (! is_file($partial) || filesize($partial) === 0) {
            @unlink($partial);
            Log::error('O Drive devolveu o original vazio.', ['photo' => $photo->id]);

            return false;
        }

        if (! @rename($partial, $this->finalPath($photo))) {
            @unlink($partial);

            return false;
        }

        return true;
    }

    /** O caminho vem só do id da foto (inteiro), nunca de entrada do usuário. */
    private function finalPath(Photo $photo): string
    {
        $id = (int) $photo->id;

        return rtrim((string) config('kena.photos.originals_cache_path'), '/\\')
            .DIRECTORY_SEPARATOR.intdiv($id, 1000).DIRECTORY_SEPARATOR.$id.'.jpg';
    }

    /** Arquivo temporário na mesma pasta do destino (rename atômico). Null se a pasta não é gravável. */
    private function partialPath(Photo $photo): ?string
    {
        $dir = dirname($this->finalPath($photo));
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            Log::error('Não consegui criar a pasta do cache de originais.', ['pasta' => $dir]);

            return null;
        }

        $path = @tempnam($dir, '.partial-');

        return $path === false ? null : $path;
    }

    private function fileId(Photo $photo): string
    {
        return substr((string) $photo->original_ref, strlen(DriveFolderSource::REF_PREFIX));
    }

    private static function downloadName(Photo $photo): string
    {
        $base = pathinfo($photo->filename, PATHINFO_FILENAME) ?: 'foto-'.$photo->id;
        $ext = strtolower(pathinfo($photo->filename, PATHINFO_EXTENSION)) ?: 'jpg';

        return $base.'.'.$ext;
    }
}
