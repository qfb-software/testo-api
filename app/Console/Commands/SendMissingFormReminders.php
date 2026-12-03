<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\DailySubmission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendMissingFormReminders extends Command
{
    protected $signature = 'testo:send-missing-reminders';
    protected $description = 'Şubelerde o gün gönderilmeyen formlar için e-posta gönderir.';

    public function handle(): int
    {
        foreach (Branch::where('active', true)->with('forms', 'users')->get() as $branch) {
            $localNow = now($branch->timezone);
            if ($localNow->format('H:i') < '20:00' || $localNow->format('H:i') >= '20:30') continue;
            $date = $localNow->toDateString();
            if (DB::table('missing_form_reminders')->where('branch_id', $branch->id)->whereDate('reminder_date', $date)->exists()) continue;
            $forms = $branch->forms->where('type', 'form')->where('active', true);
            $completed = DailySubmission::where('branch_id', $branch->id)->whereDate('submission_date', $date)->pluck('form_node_id');
            $missing = $forms->whereNotIn('id', $completed)->pluck('title');
            if ($missing->isEmpty()) continue;
            $recipients = $branch->users->filter(fn ($user) => $user->is_active && (bool) $user->pivot->notify_missing_forms)->pluck('email')->all();
            if (!$recipients) continue;
            $list = $forms->whereNotIn('id', $completed)->map(fn ($form) => '• '.($form->pivot->custom_title ?: $form->title))->implode("\n");
            foreach ($recipients as $email) {
                Mail::raw("{$branch->name} şubesi için {$date} tarihli aşağıdaki formlar henüz gönderilmedi:\n\n{$list}\n\nFormlar, şube tabletinden gün bitmeden tamamlanmalıdır.", function ($message) use ($email, $branch, $date): void {
                    $message->to($email)->subject("Eksik günlük formlar · {$branch->name} · {$date}");
                });
            }
            DB::table('missing_form_reminders')->insert(['branch_id' => $branch->id, 'reminder_date' => $date, 'created_at' => now(), 'updated_at' => now()]);
            $this->info("Hatırlatma gönderildi: {$branch->name}");
        }
        return self::SUCCESS;
    }
}
