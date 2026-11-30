<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreHqUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $role = $this->input('role');
        $requiresBranch = in_array($role, [UserRole::BranchManager->value, UserRole::BranchCashier->value], true);

        return [
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'string', Rule::in(array_column(UserRole::cases(), 'value'))],
            'branch_id' => [
                Rule::requiredIf($requiresBranch),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true),
            ],
            'is_active' => ['required', 'boolean'],
            'password' => ['required', 'string', Password::defaults()],
        ];
    }

    protected function prepareForValidation(): void
    {
        $role = $this->input('role');
        $branchId = $role === UserRole::HqAdmin->value ? null : $this->input('branch_id');

        $this->merge([
            'username' => is_string($this->input('username')) ? Str::lower(trim($this->input('username'))) : $this->input('username'),
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? Str::lower(trim($this->input('email'))) : $this->input('email'),
            'branch_id' => $branchId === '' ? null : $branchId,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
