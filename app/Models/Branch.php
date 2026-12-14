<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Branch extends Model
{
    protected $fillable = ['name', 'country_code', 'branch_type', 'timezone', 'active', 'shift_schedule', 'translations'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'shift_schedule' => 'array', 'translations' => 'array'];
    }

    public function businessDate(?Carbon $dateTime = null): string
    {
        $localDateTime = ($dateTime?->copy() ?? now())->setTimezone($this->timezone);

        if ($localDateTime->format('H:i') < '05:00') {
            $localDateTime->subDay();
        }

        return $localDateTime->toDateString();
    }

    public function users()
    {
        return $this->belongsToMany(User::class)->withPivot('notify_missing_forms');
    }

    public function forms()
    {
        return $this->belongsToMany(FormNode::class, 'branch_forms')->withPivot(['custom_title', 'custom_fields', 'translations', 'position', 'shifts', 'category']);
    }

    public function submissions()
    {
        return $this->hasMany(DailySubmission::class);
    }
}
