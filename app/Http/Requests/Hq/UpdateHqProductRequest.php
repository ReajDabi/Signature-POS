<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateHqProductRequest extends FormRequest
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
        /** @var Product $product */
        $product = $this->route('product');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('products', 'name')->ignore($product->id)],
            'unit' => ['required', 'string', Rule::in(StoreHqProductRequest::ALLOWED_UNITS)],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var Product $product */
                $product = $this->route('product');
                $name = $this->input('name');

                if (is_string($name) && $name !== '') {
                    $exists = Product::query()
                        ->where('id', '!=', $product->id)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                        ->exists();

                    if ($exists) {
                        $validator->errors()->add('name', 'A product with this name already exists in the catalog.');
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');
        $rawUnit = $this->input('unit');

        $this->merge([
            'name' => is_string($rawName) ? (string) Str::of($rawName)->trim()->replaceMatches('/\s+/', ' ') : $rawName,
            'unit' => is_string($rawUnit) ? Str::lower(trim($rawUnit)) : $rawUnit,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
