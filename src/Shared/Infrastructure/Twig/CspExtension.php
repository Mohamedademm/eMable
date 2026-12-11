<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Twig;

use App\Shared\Infrastructure\Http\SecurityHeadersSubscriber;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CspExtension extends AbstractExtension
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('csp_nonce', $this->nonce(...))];
    }

    public function nonce(): string
    {
        $nonce = $this->requestStack->getMainRequest()?->attributes->get(SecurityHeadersSubscriber::NONCE_ATTRIBUTE);

        return \is_string($nonce) ? $nonce : '';
    }
}
