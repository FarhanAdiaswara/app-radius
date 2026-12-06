<?php

namespace App\Models\Radius;

use Illuminate\Database\Eloquent\Model;

class Radgroupcheck extends Model
{
    protected $connection = 'radius';

    protected $table = 'radgroupcheck';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = [
        'groupname',
        'attribute',
        'op',
        'value',
    ];
}
