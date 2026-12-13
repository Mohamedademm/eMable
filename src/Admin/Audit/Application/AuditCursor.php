<?php

declare(strict_types=1);

namespace App\Admin\Audit\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Curseur de pagination (date de la derniere ligne affichee + identifiant) : opaque, sans autorite. Les filtres et les
 * permissions sont reevalues a chaque page ; un curseur falsifie ne peut que deplacer la fenetre de lecture.
 */
final readonly class AuditCursor
{
    public function __construct(public \DateTimeImmutable $occurredAt, public Uuid $id)
    {
    }

    public function encode(): string
    {
        $json = json_encode([$this->occurredAt->format(\DATE_ATOM), $this->id->toRfc4122()], \JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    public static function decode(string $cursor): ?self
    {
        if (\strlen($cursor) > 200 || 1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $cursor)) {
            return null;
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (false === $json) {
            return null;
        }

        try {
            $data = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($data) || 2 !== \count($data) || !isset($data[0], $data[1]) || !\is_string($data[0]) || !\is_string($data[1])) {
            return null;
        }

        $at = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $data[0]);
        if (false === $at || !Uuid::isValid($data[1])) {
            return null;
        }

        return new self($at, Uuid::fromString($data[1]));
    }
}
