<?php

namespace App\Shared\Contracts;

use App\Shared\DTO\UserSnapshot;

interface UserDirectory
{
    public function find(int $userId): ?UserSnapshot;
}
