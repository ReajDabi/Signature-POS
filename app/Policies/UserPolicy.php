<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->isHq() || $actor->hasRole(UserRole::BranchManager->value);
    }

    public function view(User $actor, User $target): bool
    {
        if ($actor->isHq()) {
            return true;
        }

        return $actor->hasRole(UserRole::BranchManager->value)
            && $actor->branch_id !== null
            && $actor->branch_id === $target->branch_id;
    }

    public function create(User $actor): bool
    {
        return $actor->isHq() || $actor->hasRole(UserRole::BranchManager->value);
    }

    public function update(User $actor, User $target): bool
    {
        if ($actor->isHq()) {
            return true;
        }

        return $actor->hasRole(UserRole::BranchManager->value)
            && $actor->branch_id !== null
            && $actor->branch_id === $target->branch_id
            && $target->hasRole(UserRole::BranchCashier->value);
    }

    public function delete(User $actor, User $target): bool
    {
        return false; // accounts are deactivated, never deleted
    }
}
