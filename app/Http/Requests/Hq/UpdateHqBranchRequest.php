<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateHqBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isHq() ?? false;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        /** @var Branch $branch */
        $branch = $this->route('branch');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('branches', 'name')->ignore($branch->id)],
            'code' => ['required', 'string', 'min:2', 'max:12', 'alpha_num', Rule::unique('branches', 'code')->ignore($branch->id)],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Branch $branch */
                $branch = $this->route('branch');

                if (Branch::query()->where('id', '!=', $branch->id)->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $this->input('name'))])->exists()) {
                    $validator->errors()->add('name', 'A branch with this name already exists.');
                }

                if (Branch::query()->where('id', '!=', $branch->id)->whereRaw('UPPER(code) = ?', [mb_strtoupper((string) $this->input('code'))])->exists()) {
                    $validator->errors()->add('code', 'A branch with this code already exists.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');
        $rawCode = $this->input('code');
        $rawAddress = $this->input('address');
        $cleanAddress = is_string($rawAddress) ? (string) Str::of($rawAddress)->trim()->replaceMatches('/\s+/', ' ') : $rawAddress;

        $this->merge([
            'name' => is_string($rawName) ? (string) Str::of($rawName)->trim()->replaceMatches('/\s+/', ' ') : $rawName,
            'code' => is_string($rawCode) ? Str::upper((string) Str::of($rawCode)->trim()->replaceMatches('/\s+/', '')) : $rawCode,
            'address' => $cleanAddress === '' ? null : $cleanAddress,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
