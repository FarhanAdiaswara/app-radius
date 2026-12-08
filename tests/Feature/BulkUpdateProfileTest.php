<?php

namespace Tests\Feature;

use App\Models\Radius\Radcheck;
use App\Models\Radius\Radreply;
use App\Models\Radius\Radusergroup;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BulkUpdateProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.connections.radius', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('radius');

        Schema::connection('radius')->create('radcheck', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username')->default('');
            $table->string('attribute')->default('');
            $table->string('op', 2)->default('==');
            $table->string('value')->default('');
        });

        Schema::connection('radius')->create('radreply', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username')->default('');
            $table->string('attribute')->default('');
            $table->string('op', 2)->default('=');
            $table->string('value')->default('');
        });

        Schema::connection('radius')->create('radusergroup', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username')->default('');
            $table->string('groupname')->default('');
            $table->integer('priority')->default(1);
        });

        Schema::connection('radius')->create('radacct', function (Blueprint $table) {
            $table->increments('radacctid');
            $table->string('username')->default('');
            $table->dateTime('acctstarttime')->nullable();
            $table->dateTime('acctstoptime')->nullable();
        });
    }

    public function test_guest_cannot_bulk_update_profiles(): void
    {
        $this->post('/radius/users/bulk-profile', [])->assertRedirect('/login');
    }

    public function test_admin_can_bulk_update_profile_by_comment_and_respects_only_unused(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $oldPkg = ServicePackage::create([
            'name' => 'Paket-Lama',
            'code' => 'OLD-1',
            'service_type' => 'hotspot',
            'rate_limit' => '2M/2M',
            'validity' => '6h',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 2000,
            'selling_price' => 2000,
            'is_active' => true,
        ]);

        $newPkg = ServicePackage::create([
            'name' => 'Paket-Baru-10M',
            'code' => 'NEW-10M',
            'service_type' => 'hotspot',
            'rate_limit' => '10M/10M',
            'validity' => '1d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 5000,
            'selling_price' => 5000,
            'is_active' => true,
        ]);

        Voucher::create([
            'service_package_id' => $oldPkg->id,
            'batch_code' => 'B1',
            'username' => 'VC_UNUSED',
            'password' => 'VC_UNUSED',
            'user_mode' => 'vc',
            'profile' => $oldPkg->name,
            'validity' => '6h',
            'rate_limit' => '2M/2M',
            'price' => 2000,
            'comment' => 'Reseller-A',
        ]);

        Voucher::create([
            'service_package_id' => $oldPkg->id,
            'batch_code' => 'B1',
            'username' => 'VC_USED',
            'password' => 'VC_USED',
            'user_mode' => 'vc',
            'profile' => $oldPkg->name,
            'validity' => '6h',
            'rate_limit' => '2M/2M',
            'price' => 2000,
            'comment' => 'Reseller-A',
        ]);

        Voucher::create([
            'service_package_id' => $oldPkg->id,
            'batch_code' => 'B2',
            'username' => 'VC_OTHER',
            'password' => 'VC_OTHER',
            'user_mode' => 'vc',
            'profile' => $oldPkg->name,
            'validity' => '6h',
            'rate_limit' => '2M/2M',
            'price' => 2000,
            'comment' => 'Reseller-B',
        ]);

        // Mark VC_USED as already used via Expiration attribute in radcheck
        Radcheck::create([
            'username' => 'VC_USED',
            'attribute' => 'Expiration',
            'op' => ':=',
            'value' => '09 Dec 2026 12:00:00',
        ]);

        $res = $this->actingAs($admin)->post('/radius/users/bulk-profile', [
            'mode' => 'comment',
            'source_comments' => ['Reseller-A'],
            'source_profiles' => [],
            'target_package_id' => $newPkg->id,
            'only_unused' => true,
        ]);

        $res->assertRedirect();
        $res->assertSessionHas('success');

        // VC_UNUSED updated & synced to FreeRADIUS
        $this->assertDatabaseHas('vouchers', [
            'username' => 'VC_UNUSED',
            'service_package_id' => $newPkg->id,
            'profile' => 'Paket-Baru-10M',
            'validity' => '1d',
            'rate_limit' => '10M/10M',
            'synced_to_radius' => true,
        ]);
        $this->assertSame('Paket-Baru-10M', Radusergroup::where('username', 'VC_UNUSED')->value('groupname'));
        $this->assertSame('10M/10M', Radreply::where('username', 'VC_UNUSED')->where('attribute', 'Mikrotik-Rate-Limit')->value('value'));

        // VC_USED skipped because only_unused=true, VC_OTHER untouched (different comment)
        $this->assertDatabaseHas('vouchers', ['username' => 'VC_USED', 'profile' => 'Paket-Lama']);
        $this->assertDatabaseHas('vouchers', ['username' => 'VC_OTHER', 'profile' => 'Paket-Lama']);
    }

    public function test_admin_can_bulk_update_profile_by_old_profile_for_many_users(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $newPkg = ServicePackage::create([
            'name' => 'RADIUS-Premium',
            'code' => 'RAD-PREM',
            'service_type' => 'hotspot',
            'rate_limit' => '20M/20M',
            'validity' => '30d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 75000,
            'selling_price' => 75000,
            'is_active' => true,
        ]);

        $rows = [];
        $now = now();
        for ($i = 1; $i <= 650; $i++) {
            $rows[] = [
                'batch_code' => 'IMP-1',
                'username' => sprintf('OLD%04d', $i),
                'password' => sprintf('OLD%04d', $i),
                'user_mode' => 'vc',
                'profile' => 'Profile-Legacy-MT',
                'validity' => '1d',
                'rate_limit' => '1M/1M',
                'price' => 1000,
                'comment' => 'Batch-'.($i % 5),
                'synced_to_radius' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Voucher::insert($chunk);
        }

        Voucher::create([
            'batch_code' => 'KEEP-1',
            'username' => 'STAY_USER',
            'password' => 'STAY_USER',
            'user_mode' => 'vc',
            'profile' => 'Profile-Tetap',
            'price' => 5000,
        ]);

        $res = $this->actingAs($admin)->post('/radius/users/bulk-profile', [
            'mode' => 'profile',
            'source_profiles' => ['Profile-Legacy-MT'],
            'target_package_id' => $newPkg->id,
            'only_unused' => false,
        ]);

        $res->assertRedirect();
        $res->assertSessionHas('success');

        $this->assertSame(650, Voucher::where('profile', 'RADIUS-Premium')->where('synced_to_radius', true)->count());
        $this->assertSame(650, Radusergroup::where('groupname', 'RADIUS-Premium')->count());
        $this->assertDatabaseHas('vouchers', ['username' => 'STAY_USER', 'profile' => 'Profile-Tetap']);
    }

    public function test_bulk_update_rejects_pppoe_target_package(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $pppoePkg = ServicePackage::create([
            'name' => 'PPPoE-50M',
            'code' => 'PPP-50M',
            'service_type' => 'pppoe',
            'rate_limit' => '50M/50M',
            'validity' => null,
            'expire_mode' => 'unlimited',
            'shared_users' => 1,
            'price' => 150000,
            'selling_price' => 150000,
            'is_active' => true,
        ]);

        $res = $this->actingAs($admin)->post('/radius/users/bulk-profile', [
            'mode' => 'comment',
            'source_comments' => ['Any'],
            'target_package_id' => $pppoePkg->id,
        ]);

        $res->assertSessionHasErrors('target_package_id');
    }
}
