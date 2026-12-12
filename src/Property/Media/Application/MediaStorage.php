<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

/**
 * Port de stockage des fichiers medias (L2-g) : adaptateur local en dev (hors public/), S3 plus tard.
 *
 * Les cles sont CREEES PAR L'APPLICATION (hexadecimal aleatoire + variante + extension fixe) ; une
 * implementation refuse toute autre forme (traversee de chemin, octet nul, separateurs inattendus).
 * delete() est idempotent (cle absente = succes).
 */
interface MediaStorage
{
    /**
     * @throws MediaStorageException
     */
    public function write(string $key, string $contents): void;

    /**
     * @throws MediaStorageException
     */
    public function read(string $key): string;

    /**
     * Flux en lecture seule (le consommateur le ferme).
     *
     * @return resource
     *
     * @throws MediaStorageException
     */
    public function stream(string $key);

    /**
     * @throws MediaStorageException
     */
    public function size(string $key): int;

    public function exists(string $key): bool;

    /**
     * @throws MediaStorageException
     */
    public function delete(string $key): void;
}
