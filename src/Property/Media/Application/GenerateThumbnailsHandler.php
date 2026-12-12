<?php

declare(strict_types=1);

namespace App\Property\Media\Application;

use App\Property\Media\Domain\MediaError;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Une panne de stockage est reessayee (retry_strategy du transport "async", puis failure transport) ;
 * une image stockee indecodable ne s'ameliorera pas en reessayant : echec definitif.
 */
#[AsMessageHandler]
final class GenerateThumbnailsHandler
{
    public function __construct(private readonly ThumbnailGenerator $generator)
    {
    }

    public function __invoke(GenerateThumbnails $message): void
    {
        try {
            $this->generator->generate($message->mediaId);
        } catch (MediaError $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
    }
}
