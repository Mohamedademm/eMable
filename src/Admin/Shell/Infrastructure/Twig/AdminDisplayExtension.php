<?php

declare(strict_types=1);

namespace App\Admin\Shell\Infrastructure\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Affichage lisible des valeurs techniques du back-office, dans la langue de la requete (jamais un identifiant brut) :
 *
 *  - admin_datetime : date et heure localisees (ICU, ext-intl) ; une date illisible est affichee telle quelle, jamais d'erreur ;
 *  - admin_duration : une duree en secondes en « 1 h 05 min » (cles admin.duration.*) ;
 *  - admin_role     : ROLE_MODERATOR -> libelle (cle admin.role.<code en minuscules sans ROLE_>) ;
 *  - admin_event    : code d'evenement d'audit -> libelle (cle audit.event.<code>), ex. audit.event.admin.user.suspended ;
 *  - admin_area     : surface avec unite (cle admin.unit.area).
 *
 * Un role ou un evenement SANS libelle traduit retombe sur son code (jamais sur le nom de la cle) : un nouveau code ne
 * casse aucun ecran, il apparait simplement non traduit.
 */
final class AdminDisplayExtension extends AbstractExtension
{
    public const ROLE_KEY_PREFIX = 'admin.role.';
    public const EVENT_KEY_PREFIX = 'audit.event.';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requests,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('admin_datetime', $this->datetime(...)),
            new TwigFilter('admin_duration', $this->duration(...)),
            new TwigFilter('admin_role', $this->role(...)),
            new TwigFilter('admin_event', $this->event(...)),
            new TwigFilter('admin_area', $this->area(...)),
        ];
    }

    public function datetime(\DateTimeInterface|string|null $value, bool $withSeconds = false): string
    {
        if (null === $value || '' === $value) {
            return '';
        }

        try {
            $date = $value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable($value);
        } catch (\Exception) {
            return (string) $value;
        }

        $formatter = new \IntlDateFormatter(
            $this->locale(),
            \IntlDateFormatter::MEDIUM,
            $withSeconds ? \IntlDateFormatter::MEDIUM : \IntlDateFormatter::SHORT,
            $date->getTimezone(),
        );
        $formatted = $formatter->format($date);

        return false === $formatted ? $date->format('Y-m-d H:i') : $formatted;
    }

    public function duration(int|float|string|null $seconds): string
    {
        if (null === $seconds || !is_numeric($seconds) || $seconds < 0) {
            return '';
        }

        $minutes = (int) round(((float) $seconds) / 60);
        if ($minutes < 1) {
            return $this->translator->trans('admin.duration.under_minute');
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        if (0 === $hours) {
            return $this->translator->trans('admin.duration.minutes', ['minutes' => $minutes]);
        }

        return 0 === $rest
            ? $this->translator->trans('admin.duration.hours', ['hours' => $hours])
            : $this->translator->trans('admin.duration.hours_minutes', ['hours' => $hours, 'minutes' => $rest]);
    }

    public function role(string $role): string
    {
        $code = strtolower((string) preg_replace('/^ROLE_/', '', $role));

        return $this->labelOr($role, self::ROLE_KEY_PREFIX.$code);
    }

    public function event(string $action): string
    {
        return $this->labelOr($action, self::EVENT_KEY_PREFIX.$action);
    }

    public function area(int|float|string|null $area): string
    {
        if (null === $area || '' === $area) {
            return '';
        }

        return $this->translator->trans('admin.unit.area', ['area' => is_numeric($area) ? (float) $area : 0.0]);
    }

    private function locale(): string
    {
        return $this->requests->getCurrentRequest()?->getLocale() ?? $this->translator->getLocale();
    }

    private function labelOr(string $fallback, string $key): string
    {
        if ($this->translator instanceof TranslatorBagInterface
            && !$this->translator->getCatalogue($this->locale())->has($key)) {
            return $fallback;
        }

        return $this->translator->trans($key);
    }
}
