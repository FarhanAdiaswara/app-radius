<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CloudflareTunnelReverbTest extends TestCase
{
    use RefreshDatabase;

    public function test_reverb_props_resolve_https_443_behind_cloudflare_tunnel(): void
    {
        config()->set('broadcasting.default', 'reverb');
        config()->set('broadcasting.connections.reverb.key', 'test-reverb-key');
        config()->set('broadcasting.connections.reverb.options.host', '127.0.0.1');
        config()->set('broadcasting.connections.reverb.options.port', 8080);
        config()->set('broadcasting.connections.reverb.options.scheme', 'http');

        $res = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'CF-Visitor' => '{"scheme":"https"}',
        ])->get('http://radius.example.com/login');

        $res->assertOk();
        $reverb = $res->original->getData()['page']['props']['reverb'];

        $this->assertTrue($reverb['enabled']);
        $this->assertSame('radius.example.com', $reverb['host']);
        $this->assertSame(443, $reverb['port']);
        $this->assertSame('https', $reverb['scheme']);
    }

    public function test_reverb_props_preserve_custom_http_port_over_lan(): void
    {
        config()->set('broadcasting.default', 'reverb');
        config()->set('broadcasting.connections.reverb.key', 'test-reverb-key');
        config()->set('broadcasting.connections.reverb.options.host', '127.0.0.1');
        config()->set('broadcasting.connections.reverb.options.port', 8080);
        config()->set('broadcasting.connections.reverb.options.scheme', 'http');

        $res = $this->withHeaders([
            'Host' => '192.168.1.50:8088',
        ])->get('http://192.168.1.50:8088/login');

        $res->assertOk();
        $reverb = $res->original->getData()['page']['props']['reverb'];

        $this->assertSame('192.168.1.50', $reverb['host']);
        $this->assertSame(8088, $reverb['port']);
        $this->assertSame('http', $reverb['scheme']);
    }
}
