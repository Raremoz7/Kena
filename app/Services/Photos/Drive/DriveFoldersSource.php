<?php

namespace App\Services\Photos\Drive;

use App\Services\Photos\PhotoSource;
use Closure;

/**
 * Várias pastas do Drive na mesma galeria (um fotógrafo por pasta, por
 * exemplo). Lista todas antes de baixar a primeira foto, para a barra do
 * painel já saber o total. A mesma foto em duas pastas entra uma vez só
 * (a chave é o id do arquivo no Drive).
 */
final class DriveFoldersSource implements PhotoSource
{
    /** @var list<DriveFolderSource> */
    private readonly array $sources;

    /** @var (Closure(int): void)|null */
    private ?Closure $onListed = null;

    /** @param  list<string>  $folders */
    public function __construct(DriveClient $drive, array $folders)
    {
        $this->sources = array_map(fn (string $f): DriveFolderSource => new DriveFolderSource($drive, $f), $folders);
    }

    public function onListed(Closure $callback): static
    {
        $this->onListed = $callback;

        return $this;
    }

    public function photos(): iterable
    {
        $total = 0;
        foreach ($this->sources as $source) {
            $total += count($source->files());
        }
        if ($this->onListed !== null) {
            ($this->onListed)($total);
        }

        $seen = [];
        foreach ($this->sources as $source) {
            foreach ($source->photos() as $photo) {
                if (isset($seen[$photo->ref])) {
                    continue;
                }
                $seen[$photo->ref] = true;

                yield $photo;
            }
        }
    }
}
