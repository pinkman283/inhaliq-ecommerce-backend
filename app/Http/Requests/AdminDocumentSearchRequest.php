<?php

namespace App\Http\Requests;

use App\Services\GlobalDocumentSearchService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminDocumentSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user !== null && $user->isActive() && $user->isStaffOrAdmin();
    }

    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'type' => ['nullable', 'string', Rule::in(array_merge(['all'], GlobalDocumentSearchService::ALL_TYPES))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('q')) {
            $this->merge(['q' => trim((string) $this->input('q'))]);
        }
        if ($this->has('type') && $this->input('type') !== null) {
            $this->merge(['type' => strtolower(trim((string) $this->input('type')))]);
        }
    }
}
