<?php

namespace App\Http\Requests;

use App\Models\ShipOrderData;
use Illuminate\Foundation\Http\FormRequest;

class StoreShipOrderDataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // any signed-in user; the treasury is checked in the controller
    }

    /**
     * A number in the system's format is always taken from the shared counter when the
     * order is saved, so it is not checked for uniqueness here. A number typed by hand
     * is kept and must be unique.
     */
    public function isAutoNumber(): bool
    {
        return is_string($this->input('order_number'))
            && preg_match(ShipOrderData::AUTO_NUMBER_PATTERN, $this->input('order_number')) === 1;
    }

    public function rules(): array
    {
        return [
            // Ship Order Data
            'order_number' => $this->isAutoNumber() ? 'required|string' : 'required|string|unique:ship_order_data,order_number',
            'order_type' => 'required|in:import,export',
            'client_requirements' => 'nullable|string',
            'noloans' => 'nullable|numeric|min:0|decimal:0,2',
            'shipping_date' => 'nullable',
            'aging_date' => 'nullable',
            'notes' => 'nullable|string',
            'containers_type' => 'nullable|string',
            'containers_number' => 'nullable|string',
            'loading_way' => 'nullable|string',
            'handel_way' => 'nullable|string',
            'transfers_count' => 'nullable|integer',

            // Ship Line Client Data
            'client_id' => 'required|exists:clients,id',
            'shipping_line_id' => 'required|exists:shipping_lines,id',
            'destination_id' => 'required|exists:destinations,id',

            // Factories (array)
            'factories' => 'required|array|min:1',
            'factories.*.factory_id' => 'required|exists:factories,id',

            // Ship Policies (array) - mutually exclusive with bookings
            'policies' => 'required_without:bookings|array|min:1',
            'policies.*.policy_number' => 'required|string|unique:ship_policies,policy_number',
            'policies.*.containers' => 'sometimes|array',
            'policies.*.containers.*.container_number' => 'sometimes|string',

            // Ship Bookings (array) - mutually exclusive with policies
            'bookings' => 'required_without:policies|array|min:1',
            'bookings.*.booking_number' => 'required|string|unique:ship_bookings,booking_number',
            'bookings.*.containers' => 'sometimes|array',
            'bookings.*.containers.*.container_number' => 'sometimes|string',

            // Ship Contact Data
            'contact_loading_name' => 'required|string',
            'contact_loading_number' => 'required|string',
            'contact_customs_officer_name' => 'required|string',
            'contact_customs_officer_number' => 'required|string',

            // Clearance Data (optional)
            'clearance_data' => 'nullable|array',
            'clearance_data.clearance_type' => 'nullable|string',
            'clearance_data.customs_location' => 'nullable|string',
            'clearance_data.redirect_location' => 'nullable|string',
            'treasury_id' => 'nullable|integer|exists:treasuries,id',
        ];
    }
}
