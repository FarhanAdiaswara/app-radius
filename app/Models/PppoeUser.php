<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PppoeUser extends Model
{
    protected $fillable = [
        'service_package_id',
        'customer_name',
        'username',
        'password',
        'profile',
        'static_ip',
        'caller_id',
        'is_active',
        'synced_to_radius',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'synced_to_radius' => 'boolean',
        ];
    }

    public function servicePackage(): BelongsTo
    {
        return $this->belongsTo(ServicePackage::class);
    }
}
