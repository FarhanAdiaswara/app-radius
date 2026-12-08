<?php

namespace Tests\Feature;

use App\Models\PppoeUser;
use App\Models\Radius\Radcheck;
use App\Models\Radius\Radreply;
use App\Models\Radius\Radusergroup;
use App\Models\Router;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MikrotikHotspotImportTest extends TestCase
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

    public function test_guest_cannot_access_mikrotik_import_endpoints(): void
    {
        $this->postJson('/radius/users/import-mikrotik/preview', ['router_id' => 1])->assertStatus(401);
        $this->post('/radius/users/import-mikrotik', [])->assertRedirect('/login');
    }

    public function test_admin_can_import_hotspot_users_from_mikrotik_and_sync_to_freeradius(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $router = Router::create([
            'name' => 'MT-Cabang-A',
            'host' => '10.99.0.10',
            'port' => 8728,
            'username' => 'admin',
            'password' => 'secret',
            'timeout' => 3,
            'radius_secret' => 'radsec',
            'coa_port' => 3799,
            'service_type' => 'hotspot',
            'is_active' => true,
        ]);

        $pkg = ServicePackage::create([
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

        // Existing voucher & PPPoE user to test duplicate protection
        Voucher::create([
            'batch_code' => 'EXISTING',
            'username' => 'DUP001',
            'password' => 'DUP001',
            'user_mode' => 'vc',
            'profile' => 'Paket-1Hari',
            'price' => 5000,
        ]);

        PppoeUser::create([
            'username' => 'pppoe_client',
            'password' => 'pass123',
            'customer_name' => 'Budi',
            'profile' => 'PPPoE-20M',
            'is_active' => true,
        ]);

        $res = $this->actingAs($admin)->post('/radius/users/import-mikrotik', [
            'router_id' => $router->id,
            'service_package_id' => $pkg->id,
            'profile' => $pkg->name,
            'batch_label' => 'Migrasi-MT-A',
            'skip_existing' => true,
            'remove_from_mikrotik' => false,
            'users' => [
                ['mikrotik_id' => '*1', 'username' => 'VC1001', 'password' => '', 'comment' => 'Reseller-1'],
                ['mikrotik_id' => '*2', 'username' => 'member01', 'password' => 'rahasia99', 'comment' => ''],
                ['mikrotik_id' => '*3', 'username' => 'DUP001', 'password' => 'DUP001', 'comment' => 'dup'],
                ['mikrotik_id' => '*4', 'username' => 'pppoe_client', 'password' => 'x', 'comment' => 'collide'],
            ],
        ]);

        $res->assertRedirect();
        $res->assertSessionHas('success');

        // 2 new users imported; DUP001 & pppoe_client skipped
        $this->assertDatabaseHas('vouchers', [
            'username' => 'VC1001',
            'password' => 'VC1001',
            'user_mode' => 'vc',
            'profile' => 'Paket-1Hari',
            'comment' => 'Reseller-1',
            'synced_to_radius' => true,
        ]);

        $this->assertDatabaseHas('vouchers', [
            'username' => 'member01',
            'password' => 'rahasia99',
            'user_mode' => 'up',
            'profile' => 'Paket-1Hari',
            'comment' => 'Migrasi-MT-A',
            'synced_to_radius' => true,
        ]);

        // Synced cleanly to FreeRADIUS tables
        $this->assertSame('VC1001', Radcheck::where('username', 'VC1001')->where('attribute', 'Cleartext-Password')->value('value'));
        $this->assertSame('rahasia99', Radcheck::where('username', 'member01')->where('attribute', 'Cleartext-Password')->value('value'));
        $this->assertSame('Paket-1Hari', Radusergroup::where('username', 'VC1001')->value('groupname'));
        $this->assertSame('5M/5M', Radreply::where('username', 'member01')->where('attribute', 'Mikrotik-Rate-Limit')->value('value'));
        $this->assertNull(Radcheck::where('username', 'pppoe_client')->first());
    }

    public function test_import_supports_unlimited_users_and_per_profile_mapping_to_radius_profiles(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $router = Router::create([
            'name' => 'MT-Big',
            'host' => '10.99.0.15',
            'port' => 8728,
            'username' => 'admin',
            'password' => 'secret',
            'timeout' => 3,
            'radius_secret' => 'radsec',
            'coa_port' => 3799,
            'service_type' => 'hotspot',
            'is_active' => true,
        ]);

        $pkg6h = ServicePackage::create([
            'name' => 'RADIUS-6Jam',
            'code' => 'RAD-6H',
            'service_type' => 'hotspot',
            'rate_limit' => '3M/3M',
            'validity' => '6h',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 2000,
            'selling_price' => 2000,
            'is_active' => true,
        ]);

        $pkg30d = ServicePackage::create([
            'name' => 'RADIUS-Bulanan',
            'code' => 'RAD-30D',
            'service_type' => 'hotspot',
            'rate_limit' => '10M/10M',
            'validity' => '30d',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 50000,
            'selling_price' => 50000,
            'is_active' => true,
        ]);

        // Generate 2,000 MikroTik users across 2 different MikroTik profiles (verifies no 500 cap on import OR index page)
        $bulkUsers = [];
        for ($i = 1; $i <= 2000; $i++) {
            $isMonthly = $i > 1800;
            $bulkUsers[] = [
                'mikrotik_id' => '*'.$i,
                'username' => sprintf('MTUSER%04d', $i),
                'password' => '',
                'mt_profile' => $isMonthly ? 'MT-Bulan-Lama' : 'MT-2000-Lama',
                'comment' => 'Batch-Big',
            ];
        }

        $res = $this->actingAs($admin)->post('/radius/users/import-mikrotik', [
            'router_id' => $router->id,
            'service_package_id' => $pkg6h->id,
            'profile' => $pkg6h->name,
            'profile_map' => [
                'MT-2000-Lama' => $pkg6h->id,
                'MT-Bulan-Lama' => $pkg30d->id,
            ],
            'skip_existing' => true,
            'remove_from_mikrotik' => false,
            'users' => $bulkUsers,
        ]);

        $res->assertRedirect();
        $res->assertSessionHas('success');

        $this->assertSame(2000, Voucher::count());
        $this->assertSame(2000, Radcheck::where('attribute', 'Cleartext-Password')->count());
        $this->assertDatabaseHas('vouchers', [
            'username' => 'MTUSER0001',
            'profile' => 'RADIUS-6Jam',
            'validity' => '6h',
            'rate_limit' => '3M/3M',
        ]);
        $this->assertDatabaseHas('vouchers', [
            'username' => 'MTUSER2000',
            'profile' => 'RADIUS-Bulanan',
            'validity' => '30d',
            'rate_limit' => '10M/10M',
        ]);
        $this->assertSame('RADIUS-6Jam', Radusergroup::where('username', 'MTUSER0001')->value('groupname'));
        $this->assertSame('RADIUS-Bulanan', Radusergroup::where('username', 'MTUSER2000')->value('groupname'));

        // Verify /radius/users displays all 2,000 imported users (not truncated to 500)
        $indexRes = $this->actingAs($admin)->get('/radius/users');
        $indexRes->assertOk();
        $props = $indexRes->original->getData()['page']['props'];
        $this->assertCount(2000, $props['users']);
    }
}
