<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VpnPeer extends Model
{
    protected $fillable = [
        'vpn_hub_id',
        'router_id',
        'purpose',
        'name',
        'protocol',
        'vpn_ip',
        'wg_public_key',
        'wg_private_key',
        'ppp_username',
        'ppp_password',
        'radius_secret',
        'service_type',
        'api_port',
        'api_username',
        'api_password',
        'nat_api_enabled',
        'nat_api_port',
        'coa_port',
        'synced_to_chr',
        'profiles_synced_at',
        'is_active',
        'notes',
    ];

    protected $hidden = [
        'wg_private_key',
        'ppp_password',
        'api_password',
    ];

    protected function casts(): array
    {
        return [
            'api_port' => 'integer',
            'nat_api_enabled' => 'boolean',
            'nat_api_port' => 'integer',
            'coa_port' => 'integer',
            'synced_to_chr' => 'boolean',
            'profiles_synced_at' => 'datetime',
            'is_active' => 'boolean',
            'wg_private_key' => 'encrypted',
            'ppp_password' => 'encrypted',
            'api_password' => 'encrypted',
        ];
    }

    public function hub(): BelongsTo
    {
        return $this->belongsTo(VpnHub::class, 'vpn_hub_id');
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function portForwards(): HasMany
    {
        return $this->hasMany(VpnPortForward::class, 'vpn_peer_id')->orderBy('public_port');
    }
}
