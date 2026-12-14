<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Models\Discount;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateHqDiscountRequest extends FormRequest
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
        $isPercent = $this->input('type') === DiscountType::Percent->value;

        return [
            'label' => ['required', 'string', 'max:255'],
            'kind' => ['required', 'string', Rule::in(array_column(DiscountKind::cases(), 'value'))],
            'type' => ['required', 'string', Rule::in(array_column(DiscountType::cases(), 'value'))],
            'value' => array_values(array_filter([
                'required',
                'numeric',
                'gt:0',
                $isPercent ? 'max:100' : 'max:9999999.99',
            ])),
            'scope' => ['required', 'string', Rule::in(['global', 'branch'])],
            'branch_id' => [
                Rule::requiredIf($isBranchScoped),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true),
            ],
            'starts_at' => ['nullable', 'date_format:Y-m-d'],
            'ends_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_at'],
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

                /** @var Discount $discount */
                $discount = $this->route('discount');
                $label = (string) $this->input('label');
                $branchId = $this->input('scope') === 'branch' ? (int) $this->input('branch_id') : null;

                $exists = Discount::query()
                    ->where('id', '!=', $discount->id)
                    ->whereRaw('LOWER(label) = ?', [mb_strtolower($label)])
                    ->when(
                        $branchId === null,
                        static fn ($q) => $q->whereNull('branch_id'),
                        static fn ($q) => $q->where('branch_id', $branchId),
                    )
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('label', 'A discount or promo with this label already exists in the selected scope.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawLabel = $this->input('label');
        $rawKind = $this->input('kind');
        $rawType = $this->input('type');
        $rawValue = $this->input('value');
        $scope = $this->input('scope', 'global');
        $branchId = $scope === 'branch' ? $this->input('branch_id') : null;
        $startsAt = $this->input('starts_at');
        $endsAt = $this->input('ends_at');

        $this->merge([
            'label' => is_string($rawLabel) ? (string) Str::of($rawLabel)->trim()->replaceMatches('/\s+/', ' ') : $rawLabel,
            'kind' => is_string($rawKind) ? Str::lower(trim($rawKind)) : $rawKind,
            'type' => is_string($rawType) ? Str::lower(trim($rawType)) : $rawType,
            'value' => is_numeric($rawValue) ? Money::round((string) $rawValue) : $rawValue,
            'scope' => is_string($scope) ? Str::lower(trim($scope)) : $scope,
            'branch_id' => $branchId === '' ? null : $branchId,
            'starts_at' => $startsAt === '' ? null : $startsAt,
            'ends_at' => $endsAt === '' ? null : $endsAt,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
