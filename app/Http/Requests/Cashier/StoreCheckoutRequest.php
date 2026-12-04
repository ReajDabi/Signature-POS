<?php

declare(strict_types=1);

namespace App\Http\Requests\Cashier;

use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;

class StoreCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Transaction::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'discount_id' => ['nullable', 'integer', 'min:1'],
            'cash_tendered' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.service_id' => ['required', 'integer', 'min:1'],
            'items.*.technician_id' => ['required', 'integer', 'min:1'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one service to the ticket before checking out.',
            'items.min' => 'Add at least one service to the ticket before checking out.',
            'items.*.technician_id.required' => 'Assign a technician to every service line item.',
            'cash_tendered.required' => 'Enter the cash tendered amount.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $discountId = $this->input('discount_id');

        if ($discountId === '' || $discountId === 0 || $discountId === '0') {
            $discountId = null;
        }

        $this->merge([
            'idempotency_key' => trim((string) $this->input('idempotency_key', '')),
            'discount_id' => $discountId,
        ]);
    }
}
