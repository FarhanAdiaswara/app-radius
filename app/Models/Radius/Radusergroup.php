<?php

namespace App\Models\Radius;

use Illuminate\Database\Eloquent\Model;

class Radusergroup extends Model
{
    protected $connection = 'radius';

    protected $table = 'radusergroup';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = [
        'username',
        'groupname',
        'priority',
    ];
}
