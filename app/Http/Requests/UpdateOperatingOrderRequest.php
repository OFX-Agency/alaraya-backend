<?php

namespace App\Http\Requests;

use App\Models\OperatingOrder;
use App\Models\ShipOrderData;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOperatingOrderRequest extends FormRequest
{
    private ?OperatingOrder $operatingOrder = null;

    /** The operating order being edited (404 if it does not exist). */
    public function operatingOrder(): OperatingOrder
    {
        return $this->operatingOrder ??= OperatingOrder::findOrFail($this->route('operating_order'));
    }

    /** Runs before validation, so users outside the order's treasuries get 403, not field errors. */
    public function authorize(): bool
    {
        ShipOrderData::authorizeVisible($this->user(), $this->operatingOrder()->ship_order_data_id, 'view_any operation_orders');

        return true;
    }

    public function rules(): array
    {
        return [
            // Operating Order Data
            'is_operating_order' => 'sometimes|boolean',
            'cause_note' => 'nullable|string',
            'operating_order_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'operating_order_location' => 'nullable|string',
            'operating_order_mail_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',

            // Torrents Data
            'is_torrents' => 'sometimes|boolean',
            'torrents_cause_note' => 'nullable|string',
            'torrents_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'pull_torrents_date' => 'nullable|date',
            'load_torrents_date' => 'nullable|date',

            // Release and Assignment Data
            'release_and_assignment_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'release_and_assignment_requirements' => 'nullable|string',

            // Vehicles and Drivers Data
            'driver_ids' => 'sometimes|array',
            'driver_ids.*' => 'exists:drivers,id',

            'vehicle_ids' => 'nullable|array',
            'vehicle_ids.*' => 'exists:vehicles,id',

            // Torrent Containers Data
            'torrent_containers' => 'sometimes|array',
            'torrent_containers.*.container_id' => 'required|exists:ship_containers_details,id',
            'torrent_containers.*.torrent_number' => 'required|string',
        ];
    }
}
