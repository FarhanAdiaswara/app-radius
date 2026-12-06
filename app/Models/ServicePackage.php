<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServicePackage extends Model
{
    protected $fillable = [
        'name',
        'code',
        'service_type',
        'rate_limit',
        'validity',
        'expire_mode',
        'mikrotik_group',
        'local_address',
        'remote_pool',
        'shared_users',
        'add_mac_cookie',
        'mac_cookie_timeout',
        'price',
        'selling_price',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'shared_users' => 'integer',
            'add_mac_cookie' => 'boolean',
            'price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
