<?php

declare(strict_types=1);

namespace App\Property\Media\Infrastructure\Storage;

use App\Property\Media\Application\MediaStorage;
use App\Property\Media\Application\MediaStorageException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage sur disque, HORS de public/ (jamais servi directement par le serveur web : seul MediaController,
 * apres le Voter, sert les fichiers).
 *
 * Securite des chemins : une cle n'est acceptee que si elle a EXACTEMENT la forme produite par l'application
 * (2 hexa / 32 hexa [-variante] . extension fixe) ; le repertoire resolu doit rester sous la racine
 * (realpath : un lien symbolique ne permet pas de s'echapper).
 */
final class LocalMediaStorage implements MediaStorage
{
    public const KEY_PATTERN = '/\A[0-9a-f]{2}\/[0-9a-f]{32}(?:-(?:thumb|medium))?\.(?:jpg|png|webp)\z/D';

    public function __construct(
        #[Autowire('%app.media_dir%')]
        private readonly string $root,
    ) {
    }

    public function write(string $key, string $contents): void
    {
        $path = $this->pathFor($key);
        $directory = \dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0o750, true) && !is_dir($directory)) {
            throw new MediaStorageException('Cannot create the media directory.');
        }
        $this->assertInsideRoot($directory);

        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (false === @file_put_contents($temporary, $contents, \LOCK_EX)) {
            @unlink($temporary);
            throw new MediaStorageException('Cannot write the media file.');
        }
        @chmod($temporary, 0o640);
        // Remplacement atomique : un lecteur voit l'ancien ou le nouveau fichier, jamais un fichier a moitie ecrit.
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new MediaStorageException('Cannot move the media file in place.');
        }
    }

    public function read(string $key): string
    {
        $path = $this->existingPath($key);
        $contents = @file_get_contents($path);
        if (false === $contents) {
            throw new MediaStorageException('Cannot read the media file.');
        }

        return $contents;
    }

    public function stream(string $key)
    {
        $handle = @fopen($this->existingPath($key), 'rb');
        if (false === $handle) {
            throw new MediaStorageException('Cannot open the media file.');
        }

        return $handle;
    }

    public function size(string $key): int
    {
        $size = @filesize($this->existingPath($key));
        if (false === $size) {
            throw new MediaStorageException('Cannot read the media file size.');
        }

        return $size;
    }

    public function exists(string $key): bool
    {
        $path = $this->pathFor($key);

        return is_file($path) && $this->isInsideRoot(\dirname($path));
    }

    public function delete(string $key): void
    {
        $path = $this->pathFor($key);
        if (!file_exists($path)) {
            return;
        }
        $this->assertInsideRoot(\dirname($path));
        if (!@unlink($path) && file_exists($path)) {
            throw new MediaStorageException('Cannot delete the media file.');
        }
    }

    private function pathFor(string $key): string
    {
        if (1 !== preg_match(self::KEY_PATTERN, $key)) {
            throw new MediaStorageException('Invalid media storage key.');
        }

        return rtrim($this->root, '/\\').\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $key);
    }

    private function existingPath(string $key): string
    {
        $path = $this->pathFor($key);
        if (!is_file($path)) {
            throw new MediaStorageException('The media file does not exist.');
        }
        $this->assertInsideRoot(\dirname($path));

        return $path;
    }

    private function assertInsideRoot(string $directory): void
    {
        if (!$this->isInsideRoot($directory)) {
            throw new MediaStorageException('The media path escapes the storage root.');
        }
    }

    private function isInsideRoot(string $directory): bool
    {
        $root = realpath($this->root);
        $real = realpath($directory);
        if (false === $root || false === $real) {
            return false;
        }

        return $real === $root || str_starts_with($real, $root.\DIRECTORY_SEPARATOR);
    }
}
