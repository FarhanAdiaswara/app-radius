<?php

namespace Tests\Feature;

use App\Models\PppoeUser;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_hotspot_profile_in_use_by_voucher_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $profile = ServicePackage::create([
            'name' => 'Paket-1Hari',
            'code' => 'PKT-1D',
            'service_type' => 'hotspot',
            'rate_limit' => '5M/5M',
            'validity' => '1d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 3000,
            'selling_price' => 5000,
            'is_active' => true,
        ]);

        Voucher::create([
            'batch_code' => 'BATCH-TEST',
            'username' => 'vc001',
            'password' => 'vc001',
            'user_mode' => 'vc',
            'profile' => 'Paket-1Hari',
            'price' => 5000,
            'validity' => '1d',
        ]);

        $response = $this->actingAs($admin)->delete("/radius/profiles/{$profile->id}");

        $response->assertRedirect('/radius/profiles?type=hotspot');
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('service_packages', ['id' => $profile->id]);
    }

    public function test_pppoe_profile_in_use_by_pppoe_user_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $profile = ServicePackage::create([
            'name' => 'PPPoE-20M',
            'code' => 'PPP-20M',
            'service_type' => 'pppoe',
            'rate_limit' => '20M/20M',
            'expire_mode' => 'unlimited',
            'shared_users' => 1,
            'price' => 150000,
            'selling_price' => 175000,
            'is_active' => true,
        ]);

        PppoeUser::create([
            'username' => 'pelanggan01',
            'password' => 'secret123',
            'profile' => 'PPPoE-20M',
            'customer_name' => 'Budi',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->delete("/radius/profiles/{$profile->id}");

        $response->assertRedirect('/radius/profiles?type=pppoe');
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('service_packages', ['id' => $profile->id]);
    }

    public function test_unused_profile_can_be_deleted(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $profile = ServicePackage::create([
            'name' => 'Unused-Profile',
            'code' => 'UNUSED-1',
            'service_type' => 'hotspot',
            'rate_limit' => '2M/2M',
            'validity' => '1h',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 1000,
            'selling_price' => 2000,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->delete("/radius/profiles/{$profile->id}");

        $response->assertRedirect('/radius/profiles?type=hotspot');
        $response->assertSessionHas('success');
        $this->assertDatabaseMissing('service_packages', ['id' => $profile->id]);
    }
}
