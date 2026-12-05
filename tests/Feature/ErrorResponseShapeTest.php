<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every JSON error carries "message"; older "error" bodies keep that key too. */
class ErrorResponseShapeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $this->admin = User::where('email', 'admin@alraya.com')->firstOrFail();
    }

    public function test_error_only_bodies_get_a_message(): void
    {
        $client = Client::create(['client_name' => 'C']);
        $user = User::create(['full_name' => 'acc', 'user_name' => 'acc', 'email' => 'acc@example.test',
            'password' => 'password', 'phone_number' => '01000000777']);
        $user->assignRole('محاسب');

        $this->actingAs($user)->deleteJson('/api/clients/'.$client->id)->assertForbidden()
            ->assertExactJson(['error' => 'ليس لديك صلاحية لتنفيذ هذه العملية.', 'message' => 'ليس لديك صلاحية لتنفيذ هذه العملية.']);

        $this->actingAs($this->admin)->getJson('/api/clients/999999')->assertNotFound()
            ->assertExactJson(['error' => 'Client not found', 'message' => 'Client not found']);
    }

    public function test_bodies_that_already_have_a_message_and_successes_are_untouched(): void
    {
        $this->actingAs($this->admin);

        // Validation errors keep Laravel's shape (no "error" key is added).
        $response = $this->postJson('/api/clients', [])->assertUnprocessable();
        $this->assertArrayHasKey('errors', $response->json());
        $this->assertArrayNotHasKey('error', $response->json());

        // Same for other endpoints using validation.
        $this->postJson('/api/reports/vehicle-statements/clearance', ['clear_ids' => [], 'treasury_id' => 1])
            ->assertUnprocessable()->assertJsonMissingPath('error');

        // Success responses are not changed.
        $client = Client::create(['client_name' => 'C2']);
        $this->getJson('/api/clients/'.$client->id)->assertOk()->assertJsonMissingPath('message');
    }
}
