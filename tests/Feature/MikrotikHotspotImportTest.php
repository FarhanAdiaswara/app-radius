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
}
