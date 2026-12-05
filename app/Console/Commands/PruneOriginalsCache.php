<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Apaga do cache local de originais os arquivos sem uso há muito tempo (o
 * download marca o uso com touch). O cache é descartável: o Drive é a fonte,
 * e um original apagado volta ao cache no próximo download.
 */
class PruneOriginalsCache extends Command
{
    protected $signature = 'kena:prune-originals-cache {--days=60 : Apaga o que não foi usado há mais de N dias}';

    protected $description = 'Apaga do cache local os originais de fotos sem uso há mais de 60 dias.';

    public function handle(): int
    {
        $root = (string) config('kena.photos.originals_cache_path');
        if ($root === '' || ! is_dir($root)) {
            $this->info('Cache de originais vazio ou inexistente.');

            return self::SUCCESS;
        }

        $limit = now()->subDays(max(1, (int) $this->option('days')))->getTimestamp();
        $removed = 0;
        $bytes = 0;

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                // Pasta que ficou vazia: @rmdir falha se ainda houver algo dentro.
                @rmdir($file->getPathname());

                continue;
            }
            if ($file->isFile() && $file->getMTime() < $limit) {
                $size = $file->getSize();
                if (@unlink($file->getPathname())) {
                    $removed++;
                    $bytes += $size;
                }
            }
        }

        $this->info(sprintf('%d arquivo(s) apagado(s), %.1f MB liberados.', $removed, $bytes / 1048576));

        return self::SUCCESS;
    }
}
