<?php

declare(strict_types=1);

namespace App\Admin\Referentials\Ui;

use App\Admin\Referentials\Application\ReferenceDataAdminKind;
use App\Admin\Shell\Ui\RequiresPermission;
use App\Identity\Domain\Permission;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Referentiel « quartiers » (L4, tache 4.0) : toutes les actions sont dans ReferenceDataController.
 */
#[Route('/{_locale}/admin/referentials/districts', name: 'admin_ref_district_', requirements: ['_locale' => self::LOCALES])]
#[RequiresPermission(Permission::AdminReferentialsManage)]
final class DistrictController extends ReferenceDataController
{
    protected static function kind(): ReferenceDataAdminKind
    {
        return ReferenceDataAdminKind::District;
    }
}
