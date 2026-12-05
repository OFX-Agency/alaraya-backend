<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTreasuryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', $this->route('treasury'));
    }

    /**
     * `balance` is intentionally not editable: changing it directly would make the
     * balance disagree with the ledger. Use deposits, transfers and deductions.
     */
    public function rules(): array
    {
        return [
            'is_main' => 'required|boolean',
            'name' => 'required|string|max:255',
        ];
    }
}
