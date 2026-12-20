<?php

declare(strict_types=1);

namespace App\Tests\Functional\Public;

use App\Tests\Functional\Search\SearchWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Base des tests des pages publiques (Lot 4.B) : noyau SANS debug. En mode debug, Symfony remplace les pages d'erreur par sa page
 * d'exception (qui reflete le chemin demande et des details techniques) : on ne testerait pas ce que verra un visiteur en production.
 * Les erreurs sont donc rendues par les gabarits d'erreur du projet (templates/bundles/TwigBundle/Exception).
 */
abstract class PublicWebTestCase extends SearchWebTestCase
{
    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $server
     */
    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        return parent::createClient($options + ['debug' => false], $server);
    }
}
