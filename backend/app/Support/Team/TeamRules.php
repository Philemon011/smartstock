<?php

namespace App\Support\Team;

use App\Enums\TenantRole;

final class TeamRules
{
    /**
     * Les rôles qu'un rôle peut attribuer. Ce sont aussi ceux dont il peut gérer les membres.
     *
     * @return list<TenantRole>
     */
    public static function assignable(TenantRole $actor): array
    {
        return match ($actor) {
            TenantRole::Owner => [
                TenantRole::Owner,
                TenantRole::Admin,
                TenantRole::StockManager,
                TenantRole::Seller,
                TenantRole::Viewer,
            ],
            TenantRole::Admin => [TenantRole::StockManager, TenantRole::Seller, TenantRole::Viewer],
            default => [],
        };
    }

    public static function canAssign(TenantRole $actor, TenantRole $role): bool
    {
        return in_array($role, self::assignable($actor), true);
    }

    /** Peut agir sur un membre qui a actuellement ce rôle. */
    public static function canManage(TenantRole $actor, TenantRole $target): bool
    {
        return self::canAssign($actor, $target);
    }

    /** Ordre d'affichage : propriétaire, administrateur, gestionnaire de stock, vendeur, lecture seule. */
    public static function rank(TenantRole $role): int
    {
        return match ($role) {
            TenantRole::Owner => 0,
            TenantRole::Admin => 1,
            TenantRole::StockManager => 2,
            TenantRole::Seller => 3,
            TenantRole::Viewer => 4,
        };
    }
}