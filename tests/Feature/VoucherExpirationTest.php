<?php

namespace Tests\Feature;

use App\Models\Radius\Radcheck;
use App\Models\Radius\Radpostauth;
use App\Models\Radius\Radusergroup;
use App\Models\ServicePackage;
use App\Models\User;
use App\Models\Voucher;
use App\Services\RadiusStatusService;
use App\Services\VoucherExpirationService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VoucherExpirationTest extends TestCase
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

        Schema::connection('radius')->create('radpostauth', function (Blueprint $table) {
            $table->increments('id');
            $table->string('username')->default('');
            $table->string('pass')->default('');
            $table->string('reply')->default('');
            $table->dateTime('authdate')->nullable();
        });
    }

    public function test_validity_parser_supports_standard_indonesian_and_clock_formats(): void
    {
        $this->assertSame(18000, RadiusStatusService::validityToSeconds('5h'));
        $this->assertSame(18000, RadiusStatusService::validityToSeconds('5 jam'));
        $this->assertSame(18000, RadiusStatusService::validityToSeconds('5j'));
        $this->assertSame(18000, RadiusStatusService::validityToSeconds('05:00:00'));
        $this->assertSame(129600, RadiusStatusService::validityToSeconds('1d12h'));
        $this->assertSame(1800, RadiusStatusService::validityToSeconds('30 menit'));
        $this->assertSame(86400, RadiusStatusService::validityToSeconds('1 hari'));
        $this->assertSame(604800, RadiusStatusService::validityToSeconds('1 minggu'));
        $this->assertSame(2592000, RadiusStatusService::validityToSeconds('1 bulan'));
    }

    public function test_used_5_hour_voucher_shows_exp_from_radpostauth_and_auto_stamps_radcheck(): void
    {
        $admin = User::factory()->create(['is_active' => true]);

        $pkg = ServicePackage::create([
            'name' => 'Paket-5Jam',
            'code' => 'PKT-5H',
            'service_type' => 'hotspot',
            'rate_limit' => '5M/5M',
            'validity' => '5 jam',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 3000,
            'selling_price' => 3000,
            'is_active' => true,
        ]);

        // Voucher with null validity column (tests fallback to ServicePackage validity)
        $voucher = Voucher::create([
            'service_package_id' => $pkg->id,
            'batch_code' => 'B5H',
            'username' => 'VC5H01',
            'password' => 'VC5H01',
            'user_mode' => 'vc',
            'profile' => 'Paket-5Jam',
            'validity' => null,
            'price' => 3000,
        ]);
        $voucher->forceFill(['created_at' => Carbon::now()->subHours(2)])->save();

        Radcheck::create(['username' => 'VC5H01', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'VC5H01']);
        Radusergroup::create(['username' => 'VC5H01', 'groupname' => 'Paket-5Jam', 'priority' => 1]);

        // Only radpostauth recorded (e.g., radacct missed or accounting was off) 1 hour ago
        Radpostauth::create([
            'username' => 'VC5H01',
            'pass' => 'VC5H01',
            'reply' => 'Access-Accept',
            'authdate' => Carbon::now()->subHour()->format('Y-m-d H:i:s'),
        ]);

        $res = $this->actingAs($admin)->get('/radius/users');
        $res->assertOk();

        $users = $res->original->getData()['page']['props']['users'];
        $this->assertCount(1, $users);
        $this->assertSame('exp', $users[0]['status_type']);
        $this->assertStringStartsWith('Exp: ', $users[0]['status_label']);
        $this->assertTrue($users[0]['is_used']);

        // Automatically stamped Expiration into radcheck so FreeRADIUS enforces wall-clock expiry
        $this->assertNotNull(
            Radcheck::where('username', 'VC5H01')->where('attribute', 'Expiration')->value('value')
        );
    }

    public function test_expired_5_hour_voucher_is_automatically_deleted_by_expiration_service(): void
    {
        $pkg = ServicePackage::create([
            'name' => 'Paket-5Jam',
            'code' => 'PKT-5H',
            'service_type' => 'hotspot',
            'rate_limit' => '5M/5M',
            'validity' => '5h',
            'expire_mode' => 'rem',
            'shared_users' => 1,
            'price' => 3000,
            'selling_price' => 3000,
            'is_active' => true,
        ]);

        $voucher = Voucher::create([
            'service_package_id' => $pkg->id,
            'batch_code' => 'B5H',
            'username' => 'VC5H_EXP',
            'password' => 'VC5H_EXP',
            'user_mode' => 'vc',
            'profile' => 'Paket-5Jam',
            'validity' => '5h',
            'price' => 3000,
        ]);
        $voucher->forceFill(['created_at' => Carbon::now()->subHours(8)])->save();

        Radcheck::create(['username' => 'VC5H_EXP', 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => 'VC5H_EXP']);
        Radusergroup::create(['username' => 'VC5H_EXP', 'groupname' => 'Paket-5Jam', 'priority' => 1]);

        // Logged in 6 hours ago (> 5h validity)
        Radpostauth::create([
            'username' => 'VC5H_EXP',
            'pass' => 'VC5H_EXP',
            'reply' => 'Access-Accept',
            'authdate' => Carbon::now()->subHours(6)->format('Y-m-d H:i:s'),
        ]);

        $result = app(VoucherExpirationService::class)->process(removeExpired: true, kickOnline: false);

        $this->assertNull($result['error']);
        $this->assertSame(1, $result['removed']);
        $this->assertDatabaseMissing('vouchers', ['username' => 'VC5H_EXP']);
        $this->assertNull(Radcheck::where('username', 'VC5H_EXP')->first());
        $this->assertNull(Radusergroup::where('username', 'VC5H_EXP')->first());
    }
}
