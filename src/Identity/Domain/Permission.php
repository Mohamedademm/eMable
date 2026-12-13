<?php

declare(strict_types=1);

namespace App\Identity\Domain;

/**
 * Permissions atomiques (L1-a). La valeur sert d'attribut de Voter :
 * $this->isGranted(Permission::OrgMembersManage->value, $organization).
 *
 * Portee "organisation" : accordee par le role de l'adhesion (Membership) dans
 * l'organisation du sujet. Portee "plateforme" (prefixe admin./listing.moderate) :
 * accordee par les rôles ROLE_* de l'utilisateur.
 */
enum Permission: string
{
    // Organisation (portee : une agence)
    case OrgView = 'org.view';
    case OrgUpdate = 'org.update';
    case OrgDelete = 'org.delete';
    case OrgMembersView = 'org.members.view';
    case OrgMembersManage = 'org.members.manage';
    case OrgInvitationsManage = 'org.invitations.manage';
    case ListingView = 'listing.view';
    case ListingCreate = 'listing.create';
    case ListingUpdate = 'listing.update';
    case ListingPublish = 'listing.publish';
    case ListingDelete = 'listing.delete';
    case LeadView = 'lead.view';
    case LeadManage = 'lead.manage';

    // Plateforme (portee : globale)
    case ListingModerate = 'listing.moderate';
    case AdminUsersView = 'admin.users.view';
    case AdminUsersManage = 'admin.users.manage';
    case AdminOrganizationsView = 'admin.organizations.view';
    case AdminOrganizationsManage = 'admin.organizations.manage';
    case AdminAuditView = 'admin.audit.view';
    case AdminRolesManage = 'admin.roles.manage';

    // Plateforme, Lot 3 (back-office). `admin.access` = entree dans le back-office (tout role plateforme) ;
    // les autres ouvrent une section. Un drapeau de fonctionnalite n'est JAMAIS un controle d'acces (L3-j).
    case AdminAccess = 'admin.access';
    case AdminDashboardView = 'admin.dashboard.view';
    case AdminModerationView = 'admin.moderation.view';
    case AdminModerationDecide = 'admin.moderation.decide';
    case AdminReferentialsManage = 'admin.referentials.manage';
    case AdminSettingsManage = 'admin.settings.manage';
    case AdminFlagsManage = 'admin.flags.manage';
    case AdminAuditViewIp = 'admin.audit.view_ip';

    public function isOrganizationScoped(): bool
    {
        return !$this->isPlatformScoped();
    }

    public function isPlatformScoped(): bool
    {
        return self::ListingModerate === $this || str_starts_with($this->value, 'admin.');
    }
}
