<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // access to the order is checked in the controller after validation
    }

    public function rules(): array
    {
        return [
            'ship_order_data_id' => 'required|exists:ship_order_data,id',
            'operating_order_id' => 'required|exists:operating_orders,id',
            'covenant_amount' => 'nullable|numeric|min:0',
            'policy_type' => 'boolean',
            'policy_aging_date' => 'required_if:policy_type,true|nullable|string',
            'policy_loading_date' => 'required_if:policy_type,true|nullable|string',
            'vehicle_driver_assignments' => 'required|array|min:1|max:1', // one car per bill
            'vehicle_driver_assignments.*.vehicle_id' => 'required|exists:vehicles,id',
            'vehicle_driver_assignments.*.driver_id' => 'required|exists:drivers,id',
            'vehicle_driver_assignments.*.ship_container_ids' => 'nullable|array',
            'vehicle_driver_assignments.*.ship_container_ids.*' => 'nullable|exists:ship_containers_details,id',
        ];
    }
}
