<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Models\Service;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateHqServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isHq() ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $isBranchScoped = $this->input('scope') === 'branch';

        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:30', Rule::in(StoreHqServiceRequest::ALLOWED_CATEGORIES)],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'duration_min' => ['required', 'integer', 'min:1', 'max:1440'],
            'scope' => ['required', 'string', Rule::in(['global', 'branch'])],
            'branch_id' => [
                Rule::requiredIf($isBranchScoped),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true),
            ],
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

                /** @var Service $service */
                $service = $this->route('service');
                $name = (string) $this->input('name');
                $branchId = $this->input('scope') === 'branch' ? (int) $this->input('branch_id') : null;

                $exists = Service::query()
                    ->where('id', '!=', $service->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->when(
                        $branchId === null,
                        static fn ($q) => $q->whereNull('branch_id'),
                        static fn ($q) => $q->where('branch_id', $branchId),
                    )
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('name', 'A service with this name already exists in the selected scope.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');
        $rawCategory = $this->input('category');
        $rawPrice = $this->input('price');
        $scope = $this->input('scope', 'global');
        $branchId = $scope === 'branch' ? $this->input('branch_id') : null;

        $this->merge([
            'name' => is_string($rawName) ? (string) Str::of($rawName)->trim()->replaceMatches('/\s+/', ' ') : $rawName,
            'category' => is_string($rawCategory) ? trim($rawCategory) : $rawCategory,
            'price' => is_numeric($rawPrice) ? Money::round((string) $rawPrice) : $rawPrice,
            'scope' => is_string($scope) ? Str::lower(trim($scope)) : $scope,
            'branch_id' => $branchId === '' ? null : $branchId,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
