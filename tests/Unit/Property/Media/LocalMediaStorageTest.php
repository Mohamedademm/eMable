<?php

declare(strict_types=1);

namespace App\Tests\Unit\Property\Media;

use App\Property\Media\Application\MediaStorageException;
use App\Property\Media\Infrastructure\Storage\LocalMediaStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Stockage disque : cles fermees, aucune traversee de chemin, ecritures atomiques, suppression idempotente.
 */
final class LocalMediaStorageTest extends TestCase
{
    private const KEY = 'ab/0123456789abcdef0123456789abcdef.jpg';

    private string $base;
    private string $root;
    private LocalMediaStorage $storage;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'emable-storage-'.bin2hex(random_bytes(6));
        $this->root = $this->base.\DIRECTORY_SEPARATOR.'root';
        mkdir($this->root, 0o700, true);
        $this->storage = new LocalMediaStorage($this->root);
    }

    protected function tearDown(): void
    {
        // Une jonction Windows se retire avec rmdir (sans toucher sa cible) ; removeTree ne doit jamais la suivre.
        @rmdir($this->root.\DIRECTORY_SEPARATOR.'ab');
        $this->removeTree($this->base);
    }

    public function testAFileCanBeWrittenReadStreamedSizedAndDeleted(): void
    {
        self::assertFalse($this->storage->exists(self::KEY));

        $this->storage->write(self::KEY, 'image-bytes');

        self::assertTrue($this->storage->exists(self::KEY));
        self::assertSame('image-bytes', $this->storage->read(self::KEY));
        self::assertSame(11, $this->storage->size(self::KEY));
        $stream = $this->storage->stream(self::KEY);
        self::assertSame('image-bytes', stream_get_contents($stream));
        fclose($stream);

        $this->storage->delete(self::KEY);
        self::assertFalse($this->storage->exists(self::KEY));
        $this->storage->delete(self::KEY); // idempotent
    }

    public function testAnExistingFileIsReplacedAtomicallyAndNoTemporaryFileRemains(): void
    {
        $this->storage->write(self::KEY, 'first');
        $this->storage->write(self::KEY, 'second');

        self::assertSame('second', $this->storage->read(self::KEY));
        self::assertSame([basename(self::KEY)], array_values(array_diff(scandir($this->root.\DIRECTORY_SEPARATOR.'ab') ?: [], ['.', '..'])));
    }

    public function testReadingAMissingFileFailsCleanly(): void
    {
        foreach (['read', 'size', 'stream'] as $method) {
            try {
                $this->storage->{$method}(self::KEY);
                self::fail($method.' of a missing file must fail');
            } catch (MediaStorageException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileKeys(): iterable
    {
        yield 'remontee de repertoire' => ['../../../etc/passwd'];
        yield 'remontee apres le prefixe' => ['ab/../../0123456789abcdef0123456789abcdef.jpg'];
        yield 'chemin absolu' => ['/etc/passwd'];
        yield 'chemin Windows' => ['C:\\Windows\\win.ini'];
        yield 'antislash' => ['ab\\0123456789abcdef0123456789abcdef.jpg'];
        yield 'octet nul' => ["ab/0123456789abcdef0123456789abcdef.jpg\0.php"];
        yield 'double extension executable' => ['ab/0123456789abcdef0123456789abcdef.jpg.php'];
        yield 'extension php' => ['ab/0123456789abcdef0123456789abcdef.php'];
        yield 'variante inconnue' => ['ab/0123456789abcdef0123456789abcdef-original.jpg'];
        yield 'nom du client' => ['ab/mon-appartement.jpg'];
        yield 'saut de ligne final' => ["ab/0123456789abcdef0123456789abcdef.jpg\n"];
        yield 'vide' => [''];
        yield 'url encodee' => ['ab%2F..%2F0123456789abcdef0123456789abcdef.jpg'];
    }

    #[DataProvider('hostileKeys')]
    public function testAnyKeyThatIsNotExactlyTheGeneratedShapeIsRefusedByEveryOperation(string $key): void
    {
        foreach (['write' => [$key, 'x'], 'read' => [$key], 'size' => [$key], 'stream' => [$key], 'exists' => [$key], 'delete' => [$key]] as $method => $arguments) {
            try {
                $this->storage->{$method}(...$arguments);
                self::fail($method.' must refuse the key '.addcslashes($key, "\0..\37"));
            } catch (MediaStorageException) {
                $this->addToAssertionCount(1);
            }
        }

        // Rien n'a ete ecrit hors de la racine (ni dans son parent) ni dans la racine.
        self::assertSame(['root'], array_values(array_diff(scandir($this->base) ?: [], ['.', '..'])));
        self::assertSame([], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testASymbolicLinkCannotLeadOutsideTheRoot(): void
    {
        $outside = $this->base.\DIRECTORY_SEPARATOR.'outside';
        mkdir($outside);
        file_put_contents($outside.\DIRECTORY_SEPARATOR.basename(self::KEY), 'secret');

        $link = $this->root.\DIRECTORY_SEPARATOR.'ab';
        if (!@symlink($outside, $link)) {
            // Windows sans droit de creer des liens symboliques : une jonction (mklink /J) ne demande aucun droit particulier.
            if ('Windows' === \PHP_OS_FAMILY) {
                @exec(\sprintf('cmd /c mklink /J %s %s 2>&1', escapeshellarg($link), escapeshellarg($outside)));
            }
            if (!is_link($link) && !is_dir($link.\DIRECTORY_SEPARATOR.'.') || !file_exists($link.\DIRECTORY_SEPARATOR.basename(self::KEY))) {
                self::markTestSkipped('Neither a symbolic link nor a junction could be created here.');
            }
        }

        foreach (['read', 'size', 'stream', 'delete'] as $method) {
            try {
                $this->storage->{$method}(self::KEY);
                self::fail($method.' must not follow a link out of the root');
            } catch (MediaStorageException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            $this->storage->write(self::KEY, 'overwrite');
            self::fail('write must not follow a link out of the root');
        } catch (MediaStorageException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame('secret', file_get_contents($outside.\DIRECTORY_SEPARATOR.basename(self::KEY)));
        self::assertFalse($this->storage->exists(self::KEY));
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path) || @rmdir($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->removeTree($path.\DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($path);
    }
}
