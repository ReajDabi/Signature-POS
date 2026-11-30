<?php

declare(strict_types=1);

namespace App\Http\Requests\Hq;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HqReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isHq();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'preset' => ['nullable', 'string', Rule::in(['today', 'week', '7d', 'mtd', 'custom'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $branchId = $this->input('branch_id');

        $this->merge([
            'branch_id' => ($branchId === '' || $branchId === 'all') ? null : $branchId,
            'preset' => $this->input('preset') === '' ? null : $this->input('preset'),
            'date_from' => $this->input('date_from') === '' ? null : $this->input('date_from'),
            'date_to' => $this->input('date_to') === '' ? null : $this->input('date_to'),
        ]);
    }
}
