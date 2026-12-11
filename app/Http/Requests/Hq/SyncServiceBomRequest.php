<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncServiceBomRequest extends FormRequest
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
        return [
            'items' => ['nullable', 'array'],
            'items.*.product_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('products', 'id')->where('is_active', true),
            ],
            'items.*.qty_consumed' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.*.product_id.distinct' => 'Each ingredient can only appear once in a service recipe.',
            'items.*.product_id.exists' => 'Selected ingredient must be an active catalog product.',
            'items.*.qty_consumed.gt' => 'Consumed quantity must be greater than 0.',
        ];
    }
}
