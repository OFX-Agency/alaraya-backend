<?php

namespace App\Http\Requests;

use App\Models\ShipOrderData;
use Illuminate\Foundation\Http\FormRequest;

class UpdateShipOrderDataRequest extends FormRequest
{
    private ?ShipOrderData $order = null;

    /** The order being edited (404 if it does not exist). */
    public function order(): ShipOrderData
    {
        return $this->order ??= ShipOrderData::findOrFail($this->route('ship_order_datum'));
    }

    /** Runs before validation, so users outside the order's treasuries get 403, not field errors. */
    public function authorize(): bool
    {
        ShipOrderData::authorizeVisible($this->user(), $this->order()->id);

        return true;
    }

    public function rules(): array
    {
        return [
            'order_number' => 'required|string|unique:ship_order_data,order_number,'.$this->order()->id,
            'order_type' => 'required|in:import,export',
            'client_requirements' => 'nullable|string',
            'noloans' => 'nullable|numeric|min:0|decimal:0,2',
            'shipping_date' => 'nullable|date',
            'aging_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'containers_type' => 'nullable|string',
            'containers_number' => 'nullable|string',
            'loading_way' => 'nullable|string',
            'handel_way' => 'nullable|string',
            'transfers_count' => 'nullable|integer',

            'client_id' => 'required|exists:clients,id',
            'shipping_line_id' => 'required|exists:shipping_lines,id',
            'destination_id' => 'required|exists:destinations,id',

            'factories' => 'required|array|min:1',
            'factories.*.factory_id' => 'required|exists:factories,id',

            'policies' => 'required_without:bookings|array|min:1',
            'policies.*.id' => 'nullable|integer|exists:ship_policies,id',
            'policies.*.policy_number' => 'required|string',
            'policies.*.containers' => 'sometimes|array',
            'policies.*.containers.*.id' => 'nullable|integer|exists:ship_containers_details,id',
            'policies.*.containers.*.container_number' => 'sometimes|string',

            'bookings' => 'required_without:policies|array|min:1',
            'bookings.*.id' => 'nullable|integer|exists:ship_bookings,id',
            'bookings.*.booking_number' => 'required|string',
            'bookings.*.containers' => 'sometimes|array',
            'bookings.*.containers.*.id' => 'nullable|integer|exists:ship_containers_details,id',
            'bookings.*.containers.*.container_number' => 'sometimes|string',

            'contact_loading_name' => 'required|string',
            'contact_loading_number' => 'required|string',
            'contact_customs_officer_name' => 'required|string',
            'contact_customs_officer_number' => 'required|string',

            'clearance_data' => 'nullable|array',
            'clearance_data.clearance_type' => 'nullable|string',
            'clearance_data.customs_location' => 'nullable|string',
            'clearance_data.redirect_location' => 'nullable|string',
            'treasury_id' => 'nullable|integer|exists:treasuries,id',
        ];
    }
}
