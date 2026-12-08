<?php

namespace App\Models\Radius;

use Illuminate\Database\Eloquent\Model;

class Radpostauth extends Model
{
    protected $connection = 'radius';

    protected $table = 'radpostauth';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = [
        'username',
        'pass',
        'reply',
        'authdate',
    ];
}
