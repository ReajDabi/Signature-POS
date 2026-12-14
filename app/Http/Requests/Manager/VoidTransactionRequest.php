<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class VoidTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        /** @var Transaction|null $transaction */
        $transaction = $this->route('transaction');

        return $user !== null
            && $user->branch_id !== null
            && $transaction instanceof Transaction
            && (int) $transaction->branch_id === (int) $user->branch_id;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $raw = $this->input('void_reason');

        $this->merge([
            'void_reason' => is_string($raw)
                ? (string) Str::of($raw)->trim()->replaceMatches('/\s+/', ' ')
                : $raw,
        ]);
    }
}
