<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Models\BranchInventory;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBranchInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        /** @var BranchInventory|null $inventory */
        $inventory = $this->route('inventory');

        return $user !== null
            && $user->branch_id !== null
            && $inventory instanceof BranchInventory
            && (int) $inventory->branch_id === (int) $user->branch_id;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(['restock', 'deduct'])],
            'qty' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'low_stock_threshold' => ['required', 'numeric', 'min:0', 'max:999999.99'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var BranchInventory $inventory */
                $inventory = $this->route('inventory');
                $mode = (string) $this->input('mode');
                $qty = Money::round((string) $this->input('qty'));

                if ($mode === 'restock' && Money::compare($qty, '0.00') <= 0) {
                    $validator->errors()->add('qty', 'Restock quantity must be greater than 0.');
                }

                if ($mode === 'deduct' && Money::compare($qty, (string) $inventory->qty_on_hand) > 0) {
                    $validator->errors()->add('qty', 'Deduction quantity cannot exceed current stock on hand.');
                }
            },
        ];
    }
}
