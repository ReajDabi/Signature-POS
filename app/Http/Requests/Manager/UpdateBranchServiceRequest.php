<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Http\Requests\Hq\StoreHqServiceRequest;
use App\Models\Service;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBranchServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        /** @var Service|null $service */
        $service = $this->route('service');

        return $user !== null
            && $user->branch_id !== null
            && $service instanceof Service
            && $service->branch_id !== null
            && (int) $service->branch_id === (int) $user->branch_id;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'string', 'max:30', Rule::in(StoreHqServiceRequest::ALLOWED_CATEGORIES)],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'duration_min' => ['required', 'integer', 'min:1', 'max:1440'],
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
                $branchId = (int) $this->user()->branch_id;
                $name = (string) $this->input('name');

                $exists = Service::query()
                    ->where('branch_id', $branchId)
                    ->where('id', '!=', $service->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('name', 'A branch service with this name already exists.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawName = $this->input('name');
        $rawCategory = $this->input('category');
        $rawPrice = $this->input('price');

        $this->merge([
            'name' => is_string($rawName) ? (string) Str::of($rawName)->trim()->replaceMatches('/\s+/', ' ') : $rawName,
            'category' => is_string($rawCategory) ? trim($rawCategory) : $rawCategory,
            'price' => is_numeric($rawPrice) ? Money::round((string) $rawPrice) : $rawPrice,
            'is_active' => $this->boolean('is_active'),
        ]);
    }
}
