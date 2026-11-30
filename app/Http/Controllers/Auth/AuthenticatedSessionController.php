<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request, AuthService $auth): RedirectResponse
    {
        $validated = $request->validated();

        $redirectRoute = $auth->login(
            $request,
            $validated['email'],
            $validated['password'],
            (bool) ($validated['remember'] ?? false),
        );

        return redirect()->intended(route($redirectRoute));
    }

    public function destroy(Request $request, AuthService $auth): RedirectResponse
    {
        $auth->logout($request);

        return redirect()
            ->route('login')
            ->with('status', 'Signed out of Signature POS.');
    }
}
