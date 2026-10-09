<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Application;
use App\Models\User;

/**
 * Who may do what with a website. Access comes from the website's hosting account: a member's
 * role there, or being a platform administrator. Membership of one account never reaches the
 * websites of another.
 *
 *  - view: the overview, deployments, domains, workers and backups (every role)
 *  - operate: deploy, files, environment, settings, domains, database, workers, logs, backups
 *    (owner, developer)
 *  - delete: delete the website, drop its database, delete a backup (owner)
 */
final class ApplicationPolicy
{
    public function view(User $user, Application $application): bool
    {
        return $user->is_admin || $user->roleIn($application->hosting_account_id) !== null;
    }

    public function operate(User $user, Application $application): bool
    {
        return $user->is_admin || in_array($user->roleIn($application->hosting_account_id), ['owner', 'developer'], true);
    }

    public function delete(User $user, Application $application): bool
    {
        return $user->is_admin || $user->roleIn($application->hosting_account_id) === 'owner';
    }
}
