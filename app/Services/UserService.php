<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

final class UserService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{username: string, name: string, email: string, role: string, branch_id: int|null, is_active: bool, password: string}  $data
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $role = UserRole::from($data['role']);
            $branchId = $role === UserRole::HqAdmin ? null : (int) $data['branch_id'];

            $user = User::create([
                'username' => $data['username'],
                'name' => $data['name'],
                'email' => $data['email'],
                'branch_id' => $branchId,
                'is_active' => $data['is_active'],
                'password' => $data['password'],
            ]);

            Role::findOrCreate($role->value, 'web');
            $user->syncRoles([$role->value]);

            $this->audit->record(
                'user.created',
                $user,
                null,
                $this->snapshot($user, $role->value),
            );

            return $user->fresh(['branch', 'roles']);
        });
    }

    /**
     * @param  array{username: string, name: string, email: string, role: string, branch_id: int|null, is_active: bool, password?: string|null}  $data
     */
    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data): User {
            $previousRole = $user->roleEnum()?->value;
            $previousActive = (bool) $user->is_active;
            $before = $this->snapshot($user, $previousRole);

            $role = UserRole::from($data['role']);
            $branchId = $role === UserRole::HqAdmin ? null : (int) $data['branch_id'];
            $passwordChanged = filled($data['password'] ?? null);
            $deactivated = $previousActive && ! $data['is_active'];

            $attributes = [
                'username' => $data['username'],
                'name' => $data['name'],
                'email' => $data['email'],
                'is_active' => $data['is_active'],
            ];

            if ($passwordChanged) {
                $attributes['password'] = $data['password'];
            }

            if ($user->branch_id !== $branchId) {
                // BelongsToBranch blocks cross-branch moves; HQ can reassign a user's branch explicitly.
                $user->forceFill(['branch_id' => $branchId]);
                $user->saveQuietly();
            }

            $user->fill($attributes);
            $user->save();

            Role::findOrCreate($role->value, 'web');
            if ($previousRole !== $role->value) {
                $user->syncRoles([$role->value]);
            }

            $after = $this->snapshot($user, $role->value);

            if ($before !== $after) {
                $this->audit->record('user.updated', $user, $before, $after);
            }

            if ($deactivated) {
                $this->audit->record(
                    'user.deactivated',
                    $user,
                    ['is_active' => true],
                    ['is_active' => false],
                );
            }

            if ($passwordChanged) {
                $this->audit->record(
                    'user.password_changed',
                    $user,
                    null,
                    ['password_changed' => true],
                );
            }

            if ($deactivated || $passwordChanged) {
                $this->invalidateSessions($user);
            }

            return $user->fresh(['branch', 'roles']);
        });
    }

    public function invalidateSessions(User $user): void
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        $sessionTable = (string) config('session.table', 'sessions');

        if (Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)->where('user_id', $user->id)->delete();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(User $user, ?string $role): array
    {
        return [
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role,
            'branch_id' => $user->branch_id,
            'is_active' => (bool) $user->is_active,
        ];
    }
}
