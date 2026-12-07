<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VpnHub extends Model
{
    protected $fillable = [
        'name',
        'public_host',
        'api_port',
        'api_username',
        'api_password',
        'api_use_ssl',
        'vm_protocol',
        'subnet',
        'hub_vpn_ip',
        'server_vpn_ip',
        'wg_interface',
        'wg_port',
        'chr_wg_public_key',
        'server_wg_private_key',
        'server_wg_public_key',
        'ppp_profile',
        'l2tp_ipsec_secret',
        'server_ppp_username',
        'server_ppp_password',
        'is_active',
        'chr_synced_at',
        'vm_connected_at',
        'last_error',
    ];

    protected $hidden = [
        'api_password',
        'server_wg_private_key',
        'l2tp_ipsec_secret',
        'server_ppp_password',
    ];

    protected function casts(): array
    {
        return [
            'api_port' => 'integer',
            'wg_port' => 'integer',
            'api_use_ssl' => 'boolean',
            'is_active' => 'boolean',
            'api_password' => 'encrypted',
            'server_wg_private_key' => 'encrypted',
            'l2tp_ipsec_secret' => 'encrypted',
            'server_ppp_password' => 'encrypted',
            'chr_synced_at' => 'datetime',
            'vm_connected_at' => 'datetime',
        ];
    }

    public function peers(): HasMany
    {
        return $this->hasMany(VpnPeer::class)->orderBy('id');
    }

    public function portForwards(): HasMany
    {
        return $this->hasMany(VpnPortForward::class)->orderBy('public_port');
    }

    public function cidrPrefix(): int
    {
        if (str_contains((string) $this->subnet, '/')) {
            $parts = explode('/', (string) $this->subnet, 2);
            $prefix = (int) ($parts[1] ?? 24);
            if ($prefix >= 8 && $prefix <= 30) {
                return $prefix;
            }
        }

        return 24;
    }
}
