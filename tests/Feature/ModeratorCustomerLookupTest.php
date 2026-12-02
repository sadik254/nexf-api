<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModeratorCustomerLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_moderator_can_lookup_an_active_customer_by_full_phone_only(): void
    {
        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'lookup-mod@example.test', 'password' => 'password123', 'role' => 'moderator']);
        $customer = Customer::create(['name' => 'Signed up buyer', 'email' => 'buyer@example.test', 'phone' => '01712345678', 'password' => 'password123']);
        $customer->forceFill(['email_verified_at' => now()])->save();
        CustomerAddress::create(['customer_id' => $customer->id, 'label' => 'Home', 'recipient' => $customer->name, 'phone' => $customer->phone, 'line' => '12 Road', 'area' => 'Uttara', 'district' => 'Dhaka', 'is_default' => true]);
        $archived = Customer::create(['name' => 'Archived', 'email' => 'archived@example.test', 'phone' => '01712345679', 'password' => 'password123']);
        $archived->forceFill(['roster_archived_at' => now()])->save();

        $token = $moderator->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/customers/lookup?phone=%2B8801712345678')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.is_account', true)
            ->assertJsonPath('data.0.default_address.area', 'Uttara');

        $this->withToken($token)->getJson('/api/admin/customers/lookup?phone=01712')
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'Enter a full mobile number.');
        $this->withToken($token)->getJson('/api/admin/customers')->assertForbidden();
    }
}
