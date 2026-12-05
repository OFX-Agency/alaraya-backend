<?php

namespace App\Http\Controllers;

use App\Models\Client;
use Illuminate\Http\Request;

class ClientsController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $clients = Client::all();

            return response()->json($clients, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to retrieve clients'], 500);
        }
    }

    public function show(string $id)
    {
        try {
            $client = Client::with('factories')->findOrFail($id);

            return response()->json($client, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Client not found'], 404);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'client_name' => 'required|string|max:255|unique:clients,client_name',
                'contact_number' => 'required|string|max:20|unique:clients,contact_number',
                'notes' => 'nullable|string',
            ]);
            $client = Client::create($validatedData);

            return response()->json(
                [
                    'message' => 'Client created successfully',
                    'client' => $client,
                ],
                201
            );
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to create client: '.$this->safeError($e)], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            $client = Client::findOrFail($id);
            $validatedData = $request->validate([
                'client_name' => 'sometimes|required|string|max:255|unique:clients,client_name,'.$id,
                'contact_number' => 'sometimes|required|string|max:20|unique:clients,contact_number,'.$id,
                'notes' => 'nullable|string',
            ]);
            $client->update($validatedData);

            return response()->json(
                [
                    'message' => 'Client updated successfully',
                    'client' => $client,
                ],
                200
            );
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to update client', 'message' => $this->safeError($e)], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = auth()->user();
        try {

            if (! $user->hasRole('admin')) {
                return response()->json(['error' => 'ليس لديك صلاحية لتنفيذ هذه العملية.'], 403);
            }
            $client = Client::findOrFail($id);
            if ($blocked = $this->refuseIfInUse([
                'أوامر الشحن' => $client->shipLineClients()->exists(),
                'إيصالات الإذن' => \App\Models\OrderReceipt::where('client_id', $client->id)->exists(),
            ])) {
                return $blocked;
            }
            $client->delete();

            return response()->json(['message' => 'Client deleted successfully'], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to delete client'], 500);
        }
    }
}
