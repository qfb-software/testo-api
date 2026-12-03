<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FormNode extends Model
{
    protected $fillable = ['parent_id', 'type', 'title', 'fields', 'metadata', 'position', 'active'];
    protected function casts(): array { return ['fields' => 'array', 'metadata' => 'array', 'active' => 'boolean']; }
    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }
    public function children() { return $this->hasMany(self::class, 'parent_id')->orderBy('position'); }
}
