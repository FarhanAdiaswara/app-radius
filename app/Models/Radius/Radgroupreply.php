<?php

namespace App\Models\Radius;

use Illuminate\Database\Eloquent\Model;

class Radgroupreply extends Model
{
    protected $connection = 'radius';

    protected $table = 'radgroupreply';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = [
        'groupname',
        'attribute',
        'op',
        'value',
    ];
}
