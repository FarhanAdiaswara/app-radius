<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VpnPortForward extends Model
{
    protected $fillable = [
        'vpn_hub_id',
        'vpn_peer_id',
        'label',
        'service_preset',
        'protocol',
        'public_port',
        'target_ip',
        'target_port',
        'is_active',
        'synced_to_chr',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'public_port' => 'integer',
            'target_port' => 'integer',
            'is_active' => 'boolean',
            'synced_to_chr' => 'boolean',
        ];
    }

    public function hub(): BelongsTo
    {
        return $this->belongsTo(VpnHub::class, 'vpn_hub_id');
    }

    public function peer(): BelongsTo
    {
        return $this->belongsTo(VpnPeer::class, 'vpn_peer_id');
    }
}
