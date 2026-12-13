<?php

declare(strict_types=1);

namespace App\Admin\Audit\Ui;

use App\Admin\Audit\Application\AuditCursor;
use App\Admin\Audit\Application\AuditFilter;
use App\Admin\Audit\Application\AuditReader;
use App\Admin\Audit\Application\IpDisclosureAudit;
use App\Admin\Shell\Ui\AdminController;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Consultation du journal d'audit, LECTURE SEULE (L3-k) : GET uniquement, aucun export, aucune action. L'adresse IP
 * n'est lue que si l'utilisateur a la permission admin.audit.view_ip (sinon la valeur n'atteint jamais le gabarit).
 */
#[Route('/{_locale}/admin/audit', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminAuditView)]
final class AuditController extends AdminController
{
    private const MAX_FILTER_LENGTH = 100;

    public function __construct(
        private readonly AuditReader $reader,
        private readonly IpDisclosureAudit $ipDisclosure,
    ) {
    }

    #[Route('', name: 'admin_audit', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $errors = [];
        $actor = $this->text($request, 'actor');
        $actorId = null;
        if ('' !== $actor) {
            if (Uuid::isValid($actor)) {
                $actorId = Uuid::fromString($actor);
            } else {
                $errors[] = 'actor';
            }
        }

        $from = $this->date($request, 'from', $errors);
        $until = $this->date($request, 'until', $errors)?->modify('+1 day');

        $outcome = $this->text($request, 'outcome');
        if ('' !== $outcome && !\in_array($outcome, [AuditFilter::OUTCOME_FAILURE, AuditFilter::OUTCOME_SUCCESS], true)) {
            $errors[] = 'outcome';
            $outcome = '';
        }

        $cursor = null;
        $rawCursor = $this->text($request, 'cursor', 200);
        if ('' !== $rawCursor && null === ($cursor = AuditCursor::decode($rawCursor))) {
            $errors[] = 'cursor';
        }

        $filter = new AuditFilter(
            $actorId,
            $this->text($request, 'action'),
            $this->text($request, 'subject_type'),
            $this->text($request, 'subject_id'),
            $from,
            $until,
            '' === $outcome ? null : $outcome,
        );

        $showIp = $this->isGranted(Permission::AdminAuditViewIp->value);
        $page = $this->reader->page($filter, $cursor, $showIp);
        if ($showIp && [] !== array_filter($page->entries, static fn ($entry): bool => null !== $entry->ipAddress)) {
            // Des IP vont etre affichees : l'acces est lui-meme journalise (une ligne par session et fenetre).
            $this->ipDisclosure->recordDisplay($this->currentUser()->getId(), $request->hasSession() ? $request->getSession() : null, \count($page->entries));
        }

        return $this->renderAdmin('admin/audit/index.html.twig', [
            'page' => $page,
            'errors' => $errors,
            'show_ip' => $showIp,
            'filters' => [
                'actor' => $actor,
                'action' => $this->text($request, 'action'),
                'subject_type' => $this->text($request, 'subject_type'),
                'subject_id' => $this->text($request, 'subject_id'),
                'from' => $this->text($request, 'from'),
                'until' => $this->text($request, 'until'),
                'outcome' => $outcome,
            ],
        ], [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function text(Request $request, string $name, int $max = self::MAX_FILTER_LENGTH): string
    {
        return mb_substr(trim($request->query->getString($name)), 0, $max);
    }

    /**
     * @param list<string> $errors
     */
    private function date(Request $request, string $name, array &$errors): ?\DateTimeImmutable
    {
        $value = $this->text($request, $name);
        if ('' === $value) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $value) {
            $errors[] = $name;

            return null;
        }

        return $date;
    }
}
