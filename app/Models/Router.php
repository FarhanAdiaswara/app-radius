<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Router extends Model
{
    protected $fillable = [
        'name',
        'host',
        'port',
        'username',
        'password',
        'timeout',
        'use_ssl',
        'radius_secret',
        'coa_port',
        'service_type',
        'description',
        'is_active',
        'configure_mikrotik_radius',
        'radius_server_ip',
    ];

    protected $hidden = [
        'password',
        'radius_secret',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'timeout' => 'integer',
            'coa_port' => 'integer',
            'use_ssl' => 'boolean',
            'is_active' => 'boolean',
            'configure_mikrotik_radius' => 'boolean',
            'password' => 'encrypted',
        ];
    }
}
