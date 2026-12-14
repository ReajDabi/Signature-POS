<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Models\Discount;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBranchDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        /** @var Discount|null $discount */
        $discount = $this->route('discount');

        return $user !== null
            && $user->branch_id !== null
            && $discount instanceof Discount
            && $discount->branch_id !== null
            && (int) $discount->branch_id === (int) $user->branch_id;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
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
                $branchId = (int) $this->user()->branch_id;
                $label = (string) $this->input('label');

                $exists = Discount::query()
                    ->where('branch_id', $branchId)
                    ->where('id', '!=', $discount->id)
                    ->whereRaw('LOWER(label) = ?', [mb_strtolower($label)])
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('label', 'A discount or promo with this label already exists in your branch.');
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
        $startsAt = $this->input('starts_at');
        $endsAt = $this->input('ends_at');

        $this->merge([
            'label' => is_string($rawLabel) ? (string) Str::of($rawLabel)->trim()->replaceMatches('/\s+/', ' ') : $rawLabel,
            'kind' => is_string($rawKind) ? Str::lower(trim($rawKind)) : $rawKind,
            'type' => is_string($rawType) ? Str::lower(trim($rawType)) : $rawType,
            'value' => is_numeric($rawValue) ? Money::round((string) $rawValue) : $rawValue,
            'starts_at' => $startsAt === '' ? null : $startsAt,
            'ends_at' => $endsAt === '' ? null : $endsAt,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
