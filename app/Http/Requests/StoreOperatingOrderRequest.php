<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreOperatingOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // access to the ship order is checked in the controller after validation
    }

    public function rules(): array
    {
        return [
            // Operating Order Data
            'ship_order_data_id' => 'required|exists:ship_order_data,id',
            'is_operating_order' => 'required|boolean',
            'cause_note' => 'nullable|string',
            'operating_order_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'operating_order_location' => 'nullable|string',
            'operating_order_mail_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',

            // Torrents Data
            'is_torrents' => 'nullable|boolean',
            'torrents_cause_note' => 'nullable|string',
            'torrents_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'pull_torrents_date' => 'nullable|date',
            'load_torrents_date' => 'nullable|date',

            // Release and Assignment Data
            'release_and_assignment_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'release_and_assignment_requirements' => 'nullable|string',

            // Vehicles and Drivers Data
            'driver_ids' => 'nullable|array',
            'driver_ids.*' => 'exists:drivers,id',
            'vehicle_ids' => 'nullable|array',
            'vehicle_ids.*' => 'exists:vehicles,id',

            // Torrent Containers Data
            'torrent_containers' => 'nullable|array',
            'torrent_containers.*.container_id' => 'required|exists:ship_containers_details,id',
            'torrent_containers.*.torrent_number' => 'required|string',
        ];
    }
}
