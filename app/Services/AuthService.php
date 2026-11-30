<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class AuthService
{
    /**
     * Authenticate credentials, enforce active account/branch checks, regenerate session,
     * and return the user's role-specific home route name.
     *
     * @throws ValidationException
     */
    public function login(Request $request, string $email, string $password, bool $remember = false): string
    {
        $authenticated = Auth::guard('web')->attempt(
            ['email' => $email, 'password' => $password],
            $remember,
        );

        if (! $authenticated) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $user->is_active) {
            $this->logout($request);

            throw ValidationException::withMessages([
                'email' => 'Your account is disabled. Please contact your administrator.',
            ]);
        }

        if (! $user->isHq()) {
            $hasActiveBranch = $user->branch_id !== null
                && Branch::query()->whereKey($user->branch_id)->where('is_active', true)->exists();

            if (! $hasActiveBranch) {
                $this->logout($request);

                throw ValidationException::withMessages([
                    'email' => 'Your branch is not available. Please contact HQ.',
                ]);
            }
        }

        $role = $user->roleEnum();

        if ($role === null) {
            $this->logout($request);

            throw ValidationException::withMessages([
                'email' => 'No portal role is assigned to this account. Please contact HQ.',
            ]);
        }

        $request->session()->regenerate();

        return $role->homeRoute();
    }

    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
