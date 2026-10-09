<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Domain;
use App\Models\User;

/**
 * Who may do what with a managed domain (M4): as with websites, the domain's hosting account
 * decides. Connecting or forgetting its Cloudflare token and deleting it are the owner's;
 * suspending a domain is the administrator's.
 */
final class DomainPolicy
{
    public function view(User $user, Domain $domain): bool
    {
        return $user->is_admin || $user->roleIn($domain->hosting_account_id) !== null;
    }

    public function operate(User $user, Domain $domain): bool
    {
        return $user->is_admin || in_array($user->roleIn($domain->hosting_account_id), ['owner', 'developer'], true);
    }

    public function delete(User $user, Domain $domain): bool
    {
        return $user->is_admin || $user->roleIn($domain->hosting_account_id) === 'owner';
    }

    public function admin(User $user, Domain $domain): bool
    {
        return $user->is_admin;
    }
}
