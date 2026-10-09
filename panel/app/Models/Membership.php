<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A user's place in a hosting account.
 *
 * @property int $hosting_account_id
 * @property int $user_id
 * @property string $role owner, developer or viewer (HostingAccount::ROLES)
 */
class Membership extends Pivot
{
    protected $table = 'hosting_account_user';

    public $incrementing = true;
}
