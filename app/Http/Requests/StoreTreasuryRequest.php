<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTreasuryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', \App\Models\Treasury::class);
    }

    /**
     * The opening balance can only be set when the treasury is created.
     * Afterwards the balance changes only through deposits, transfers and deductions.
     */
    public function rules(): array
    {
        return [
            'is_main' => 'required|boolean',
            'name' => 'required|string|max:255',
            'balance' => 'nullable|numeric|min:0|decimal:0,2',
        ];
    }
}
