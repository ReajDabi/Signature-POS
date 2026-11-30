<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateHqUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $target */
        $target = $this->route('user');

        return $target instanceof User && ($this->user()?->can('update', $target) ?? false);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var User $target */
        $target = $this->route('user');
        $role = $this->input('role');
        $requiresBranch = in_array($role, [UserRole::BranchManager->value, UserRole::BranchCashier->value], true);

        return [
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($target->id)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($target->id)],
            'role' => ['required', 'string', Rule::in(array_column(UserRole::cases(), 'value'))],
            'branch_id' => [
                Rule::requiredIf($requiresBranch),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true),
            ],
            'is_active' => ['required', 'boolean'],
            'password' => ['nullable', 'string', Password::defaults()],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var User $target */
                $target = $this->route('user');

                if ($this->user()?->id === $target->id) {
                    if (! $this->boolean('is_active')) {
                        $validator->errors()->add('is_active', 'You cannot deactivate your own HQ account.');
                    }

                    if ($this->input('role') !== UserRole::HqAdmin->value) {
                        $validator->errors()->add('role', 'You cannot remove your own HQ Super Admin role.');
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $role = $this->input('role');
        $branchId = $role === UserRole::HqAdmin->value ? null : $this->input('branch_id');
        $password = $this->input('password');

        $this->merge([
            'username' => is_string($this->input('username')) ? Str::lower(trim($this->input('username'))) : $this->input('username'),
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? Str::lower(trim($this->input('email'))) : $this->input('email'),
            'branch_id' => $branchId === '' ? null : $branchId,
            'is_active' => $this->boolean('is_active'),
            'password' => ($password === '' || $password === null) ? null : $password,
        ]);
    }
}
