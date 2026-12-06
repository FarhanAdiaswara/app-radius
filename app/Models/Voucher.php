<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Voucher extends Model
{
    protected $fillable = [
        'router_id',
        'service_package_id',
        'batch_code',
        'username',
        'password',
        'user_mode',
        'profile',
        'validity',
        'time_limit',
        'data_limit',
        'rate_limit',
        'price',
        'comment',
        'synced_to_radius',
        'printed_at',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'synced_to_radius' => 'boolean',
            'printed_at' => 'datetime',
        ];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function servicePackage(): BelongsTo
    {
        return $this->belongsTo(ServicePackage::class);
    }
}
