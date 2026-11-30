<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\StoreHqUserRequest;
use App\Http\Requests\Hq\UpdateHqUserRequest;
use App\Models\Branch;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', User::class);

        $users = User::query()
            ->with(['branch:id,code,name', 'roles:id,name'])
            ->orderByRaw('branch_id IS NOT NULL')
            ->orderBy('branch_id')
            ->orderBy('name')
            ->get();

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        return view('hq.users.index', [
            'users' => $users,
            'branches' => $branches,
            'currentUserId' => $request->user()?->id,
        ]);
    }

    public function store(StoreHqUserRequest $request, UserService $userService): RedirectResponse
    {
        $created = $userService->create($request->validated());

        return redirect()
            ->route('hq.users.index')
            ->with('status', "{$created->name} added.");
    }

    public function update(UpdateHqUserRequest $request, User $user, UserService $userService): RedirectResponse
    {
        $updated = $userService->update($user, $request->validated());

        return redirect()
            ->route('hq.users.index')
            ->with('status', "{$updated->name} updated.");
    }
}
