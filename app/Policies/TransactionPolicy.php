<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class TransactionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active && $user->hasAnyRole([
            UserRole::HqAdmin->value,
            UserRole::BranchManager->value,
            UserRole::BranchCashier->value,
        ]);
    }

    public function create(User $user): bool
    {
        return $user->is_active
            && $user->branch_id !== null
            && $user->hasRole(UserRole::BranchCashier->value);
    }
}
