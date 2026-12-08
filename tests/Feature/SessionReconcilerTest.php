<?php

namespace Tests\Feature;

use App\Models\Radius\Radacct;
use App\Services\MikrotikProfileSyncService;
use App\Services\SessionReconcilerService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SessionReconcilerTest extends TestCase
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

        Schema::connection('radius')->create('radacct', function (Blueprint $table) {
            $table->increments('radacctid');
            $table->string('acctsessionid')->nullable();
            $table->string('username')->default('');
            $table->string('nasipaddress')->default('');
            $table->string('nasportid')->nullable();
            $table->string('nasporttype')->nullable();
            $table->string('framedprotocol')->nullable();
            $table->string('servicetype')->nullable();
            $table->string('framedipaddress')->nullable();
            $table->string('callingstationid')->nullable();
            $table->dateTime('acctstarttime')->nullable();
            $table->dateTime('acctstoptime')->nullable();
            $table->integer('acctsessiontime')->nullable();
            $table->bigInteger('acctinputoctets')->default(0);
            $table->bigInteger('acctoutputoctets')->default(0);
            $table->string('acctterminatecause')->nullable();
        });
    }

    public function test_closes_disconnected_hotspot_session_while_keeping_active_and_grace_sessions_online(): void
    {
        // 1. Disconnected phone (started 3 min ago, no longer on MikroTik) -> MUST be closed
        $disconnected = Radacct::create([
            'username' => 'user_pindah_wifi',
            'nasipaddress' => '10.99.0.10',
            'nasporttype' => 'Wireless-802.11',
            'framedipaddress' => '10.10.10.20',
            'callingstationid' => 'AA:BB:CC:DD:EE:01',
            'acctstarttime' => now()->subMinutes(3),
            'acctstoptime' => null,
            'acctsessiontime' => 180,
        ]);

        // 2. Active phone (same username on another device, still present on MikroTik!) -> MUST stay online
        $stillOnline = Radacct::create([
            'username' => 'user_pindah_wifi',
            'nasipaddress' => '10.99.0.10',
            'nasporttype' => 'Wireless-802.11',
            'framedipaddress' => '10.10.10.21',
            'callingstationid' => 'AA:BB:CC:DD:EE:02',
            'acctstarttime' => now()->subMinutes(2),
            'acctstoptime' => null,
            'acctsessiontime' => 120,
        ]);

        // 3. Brand-new login (started 4s ago, inside 15s grace window) -> MUST NOT be falsely closed
        $justLoggedIn = Radacct::create([
            'username' => 'user_baru_login',
            'nasipaddress' => '10.99.0.10',
            'nasporttype' => 'Wireless-802.11',
            'framedipaddress' => '10.10.10.22',
            'callingstationid' => 'AA:BB:CC:DD:EE:03',
            'acctstarttime' => now()->subSeconds(4),
            'acctstoptime' => null,
            'acctsessiontime' => 0,
        ]);

        $reconciler = new SessionReconcilerService(app(MikrotikProfileSyncService::class));

        $openRows = Radacct::query()->active()->get();
        $closed = $reconciler->closeMissingFromMikrotik($openRows, [
            'hotspot' => [
                [
                    'username' => 'user_pindah_wifi',
                    'address' => '10.10.10.21',
                    'caller_id' => 'AA:BB:CC:DD:EE:02',
                ],
            ],
            'pppoe' => [],
        ]);

        $this->assertSame(1, $closed);

        $disconnected->refresh();
        $stillOnline->refresh();
        $justLoggedIn->refresh();

        $this->assertNotNull($disconnected->acctstoptime);
        $this->assertSame('Lost-Carrier', $disconnected->acctterminatecause);

        $this->assertNull($stillOnline->acctstoptime);
        $this->assertNull($justLoggedIn->acctstoptime);
    }

    public function test_closes_older_duplicate_session_when_same_device_roams_to_another_wifi_router(): void
    {
        // Older session on Router A
        $older = Radacct::create([
            'username' => 'adminnoc',
            'nasipaddress' => '10.25.25.2',
            'callingstationid' => '5E:60:F0:04:D6:1F',
            'acctstarttime' => now()->subMinutes(20),
            'acctstoptime' => null,
        ]);

        // Newer session on Router B (same phone MAC)
        $newer = Radacct::create([
            'username' => 'adminnoc',
            'nasipaddress' => '10.99.0.10',
            'callingstationid' => '5E:60:F0:04:D6:1F',
            'acctstarttime' => now()->subMinutes(1),
            'acctstoptime' => null,
        ]);

        $reconciler = new SessionReconcilerService(app(MikrotikProfileSyncService::class));
        $openNewestFirst = Radacct::query()->active()->orderByDesc('radacctid')->get();
        $closedDup = $reconciler->closeDuplicateSameDeviceSessions($openNewestFirst);

        $this->assertSame(1, $closedDup);
        $this->assertNotNull($older->fresh()->acctstoptime);
        $this->assertSame('User-Request', $older->fresh()->acctterminatecause);
        $this->assertNull($newer->fresh()->acctstoptime);
    }
}
