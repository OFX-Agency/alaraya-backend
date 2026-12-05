<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // access to the old and new order is checked inside the controller's transaction
    }

    public function rules(): array
    {
        return [
            'ship_order_data_id' => 'sometimes|required|exists:ship_order_data,id',
            'operating_order_id' => 'sometimes|required|exists:operating_orders,id',
            'covenant_amount' => 'nullable|numeric|min:0',
            'policy_type' => 'sometimes|boolean',
            'policy_aging_date' => 'required_if:policy_type,true|nullable|string',
            'policy_loading_date' => 'required_if:policy_type,true|nullable|string|after_or_equal:policy_aging_date',
            'vehicle_driver_assignments' => 'sometimes|array|min:1|max:1', // one car per bill
            'vehicle_driver_assignments.*.vehicle_id' => 'required|exists:vehicles,id',
            'vehicle_driver_assignments.*.driver_id' => 'required|exists:drivers,id',
            'vehicle_driver_assignments.*.ship_container_ids' => 'required|array|min:1',
            'vehicle_driver_assignments.*.ship_container_ids.*' => 'required|exists:ship_containers_details,id',
        ];
    }
}
