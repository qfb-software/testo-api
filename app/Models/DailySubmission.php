<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailySubmission extends Model
{
    protected $fillable = ['branch_id', 'form_node_id', 'user_id', 'submission_date', 'answers', 'submitted_at', 'shift', 'notes'];
    protected function casts(): array { return ['answers' => 'array', 'notes' => 'array', 'submission_date' => 'date', 'submitted_at' => 'datetime']; }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function form() { return $this->belongsTo(FormNode::class, 'form_node_id'); }
    public function user() { return $this->belongsTo(User::class); }
}
