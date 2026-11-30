<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreBranchStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User
            && $actor->hasRole(UserRole::BranchManager->value)
            && $actor->branch_id !== null
            && $actor->can('create', User::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in([UserRole::BranchCashier->value])],
            'branch_id' => ['required', 'integer', Rule::in([(int) $this->user()?->branch_id])],
            'is_active' => ['required', 'boolean'],
            'password' => ['required', 'string', Password::defaults()],
        ];
    }

    protected function prepareForValidation(): void
    {
        $actor = $this->user();

        $this->merge([
            'username' => is_string($this->input('username')) ? Str::lower(trim($this->input('username'))) : $this->input('username'),
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? Str::lower(trim($this->input('email'))) : $this->input('email'),
            'role' => UserRole::BranchCashier->value,
            'branch_id' => $actor?->branch_id,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
