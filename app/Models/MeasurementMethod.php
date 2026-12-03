<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeasurementMethod extends Model
{
    protected $fillable = ['name', 'active'];

    protected function casts(): array { return ['active' => 'boolean']; }
}
