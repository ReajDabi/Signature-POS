<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Models\Technician;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class StoreTechnicianRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->branch_id !== null;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:100'],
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

                $exists = Technician::query()
                    ->where('branch_id', (int) $this->user()->branch_id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $this->input('name'))])
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('name', 'A technician with this name already exists in your branch.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');
        $rawRate = $this->input('commission_rate');

        $this->merge([
            'name' => is_string($rawName) ? (string) Str::of($rawName)->trim()->replaceMatches('/\s+/', ' ') : $rawName,
            'commission_rate' => is_numeric($rawRate) ? Money::round((string) $rawRate) : $rawRate,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
