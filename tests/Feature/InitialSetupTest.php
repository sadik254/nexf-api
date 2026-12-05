<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InitialSetupTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'admin_name' => 'NEXF Owner',
            'admin_email' => 'owner@example.test',
            'admin_phone' => '01712345678',
            'admin_password' => 'password123',
            'admin_password_confirmation' => 'password123',
            'store_name' => 'NEXF Lifestyle',
            'sku_prefix' => 'NEXF',
            'store_email' => 'support@example.test',
            'store_phone' => '01812345678',
            'address_line' => '12 Test Road',
            'address_district' => 'Dhaka',
            'address_area' => 'Gulshan',
        ], $overrides);
    }

    public function test_setup_saves_the_same_store_contact_fields_as_seller_signup(): void
    {
        $this->post('/setup', $this->payload())->assertRedirect('/');

        $store = Store::primary();
        $this->assertNotNull($store);
        $this->assertSame('NEXF', $store->sku_prefix);
        $this->assertSame('support@example.test', $store->support_email);
        $this->assertSame('01812345678', $store->support_phone);
        $this->assertSame('12 Test Road, Gulshan, Dhaka', $store->store_address);
        $admin = Admin::where('email', 'owner@example.test')->firstOrFail();
        $this->assertSame('super_admin', $admin->role);
        $this->assertTrue(Hash::check('password123', $admin->password));
    }

    public function test_setup_shows_plain_validation_errors(): void
    {
        $this->from('/setup')->post('/setup', $this->payload([
            'sku_prefix' => 'ABC',
            'address_area' => 'Not a Dhaka thana',
            'admin_password_confirmation' => 'different',
        ]))->assertRedirect('/setup')->assertSessionHasErrors([
            'sku_prefix' => 'Choose a 4-letter SKU code, like ARSH.',
            'address_area' => 'Select your thana.',
            'admin_password' => "Passwords don't match.",
        ]);
    }

    public function test_setup_page_renders_the_signup_fields(): void
    {
        $this->get('/setup')->assertOk()
            ->assertSee('Full name')
            ->assertSee('SKU code')
            ->assertSee('Area / Thana')
            ->assertSee('Store logo')
            ->assertSee('name="store_email"', false)
            ->assertSee('name="store_phone"', false)
            ->assertDontSee('name="support_email"', false);
    }

    public function test_setup_uses_plain_messages_for_length_password_and_logo_rules(): void
    {
        $this->from('/setup')->post('/setup', $this->payload([
            'admin_name' => str_repeat('A', 256),
            'store_name' => str_repeat('S', 256),
            'address_line' => str_repeat('R', 256),
            'admin_password' => 'short',
            'admin_password_confirmation' => 'short',
            'store_logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
        ]))->assertRedirect('/setup')->assertSessionHasErrors([
            'admin_name' => 'Use 255 characters or fewer.',
            'store_name' => 'Use 255 characters or fewer.',
            'address_line' => 'Use 255 characters or fewer.',
            'admin_password' => 'Use at least 8 characters.',
            'store_logo' => 'Choose a PNG or JPG image.',
        ]);

        $this->from('/setup')->post('/setup', $this->payload([
            'store_logo' => UploadedFile::fake()->image('logo.png')->size(6144),
        ]))->assertRedirect('/setup')->assertSessionHasErrors(['store_logo' => 'Choose an image up to 5 MB.']);
    }
}
