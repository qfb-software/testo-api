<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BranchForm extends Model
{
    protected $casts = ['translations' => 'array'];
}
