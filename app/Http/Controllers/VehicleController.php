<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\Vehicle;
use Illuminate\Http\Request;

class VehicleController extends Controller
{
    /**
     * Office cars are linked to an office record (created on first use), and the office
     * name is stored in one spelling, so the same office is never counted twice.
     * Private cars have no office.
     */
    private static function withOffice(array $data, ?Vehicle $vehicle = null): array
    {
        if (! array_key_exists('office_name', $data) && ! array_key_exists('type', $data)) {
            return $data;
        }

        $type = array_key_exists('type', $data) ? $data['type'] : $vehicle?->type;
        $name = array_key_exists('office_name', $data) ? $data['office_name'] : $vehicle?->office_name;
        $office = $type === 'private' ? null : Office::findOrCreateByName($name);

        $data['office_id'] = $office?->id;
        $data['office_name'] = $office?->name;

        return $data;
    }

    /** Office names already in use, for the vehicle form's suggestions. */
    public function offices()
    {
        return response()->json(Office::orderBy('name')->pluck('name'));
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $vehicles = Vehicle::all();
            return response()->json($vehicles, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to retrieve vehicles', 'message' => $this->safeError($e)], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'vehicle_number' => 'required|string|unique:vehicles,vehicle_number',
                'trailer_number' => 'nullable|string',
                'badge_number'   => 'required|string',
                'notes'          => 'nullable|string',
                'type'           => 'nullable|string',
                'office_name'    => 'nullable|string',
            ]);
            $vehicle = Vehicle::create(self::withOffice($validatedData));
            return response()->json(
                [
                    'message' => 'Vehicle created successfully',
                    'data'    => $vehicle
                ],
                201
            );
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to create vehicle', 'message' => $this->safeError($e)], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            $vehicle = Vehicle::findOrFail($id);

            $validatedData = $request->validate([
                'vehicle_number' => 'sometimes|required|string|unique:vehicles,vehicle_number,' . $vehicle->id,
                'trailer_number' => 'sometimes|nullable|string',
                'badge_number'   => 'sometimes|required|string',
                'notes'          => 'sometimes|nullable|string',
                'type'           => 'sometimes|nullable|string',
                'office_name'    => 'sometimes|nullable|string',
            ]);

            $vehicle->update(self::withOffice($validatedData, $vehicle));

            return response()->json(
                [
                    'message' => 'Vehicle updated successfully',
                    'data'    => $vehicle
                ],
                200
            );
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to update vehicle', 'message' => $this->safeError($e)], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        try {
            $user = auth()->user();
            if (!$user->hasRole('admin')) {
                return response()->json(['error' => 'ليس لديك صلاحية لتنفيذ هذه العملية.'], 403);
            }
            $vehicle = Vehicle::findOrFail($id);
            if ($blocked = $this->refuseIfInUse([
                'البوالص' => \App\Models\VehicleDriverAssignment::where('vehicle_id', $vehicle->id)->exists(),
                'أوامر التشغيل' => \App\Models\OperatingOrderVehicle::where('vehicle_id', $vehicle->id)->exists(),
            ])) {
                return $blocked;
            }
            $vehicle->delete();
            return response()->json(['message' => 'Vehicle deleted successfully'], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to delete vehicle', 'message' => $this->safeError($e)], 500);
        }
    }
}
