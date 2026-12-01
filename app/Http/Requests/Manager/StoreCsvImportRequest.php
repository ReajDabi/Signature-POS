<?php

declare(strict_types=1);

namespace App\Http\Requests\Manager;

use App\Enums\ImportType;
use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCsvImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->hasRole(UserRole::BranchManager->value)
            && $user->branch_id !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::enum(ImportType::class)],
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.required' => 'Please select an import type.',
            'type.Illuminate\Validation\Rules\Enum' => 'The selected import type is invalid.',
            'file.required' => 'Please choose a CSV file to upload.',
            'file.file' => 'The uploaded file is invalid.',
            'file.mimes' => 'Only .csv files are accepted.',
            'file.max' => 'The CSV file must not exceed 2 MB.',
        ];
    }
}
