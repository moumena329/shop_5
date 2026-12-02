<?php

namespace App\Modules\Users\Services;

use App\Modules\Users\Models\User;
use App\Shared\Contracts\UserDirectory;
use App\Shared\DTO\UserSnapshot;

class UserDirectoryService implements UserDirectory
{
    public function find(int $userId): ?UserSnapshot
    {
        $u = User::onWriteConnection()->find($userId, ['id', 'name', 'email']);

        return $u ? new UserSnapshot($u->id, $u->name, $u->email) : null;
    }
}
