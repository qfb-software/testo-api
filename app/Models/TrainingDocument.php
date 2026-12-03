<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrainingDocument extends Model
{
    protected $fillable = ['uploaded_by', 'title', 'original_name', 'mime_type', 'file_path'];
    public function uploader() { return $this->belongsTo(User::class, 'uploaded_by'); }
}
