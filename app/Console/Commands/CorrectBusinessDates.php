<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\DailySubmission;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CorrectBusinessDates extends Command
{
    protected $signature = 'testo:correct-business-dates {--apply : Apply every validated historical correction}';

    protected $description = 'Finds and corrects historical submissions assigned to the wrong business date.';

    public function handle(): int
    {
        try {
            DB::transaction(function (): void {
                $branches = Branch::query()->get()->keyBy('id');
                $submissions = DailySubmission::query()
                    ->with('form:id,title,metadata')
                    ->orderBy('id')
                    ->when($this->option('apply'), fn ($query) => $query->lockForUpdate())
                    ->get();

                [$candidates, $ignored] = $this->findCandidates($submissions, $branches);

                if ($candidates->isEmpty()) {
                    $this->info('05:00 öncesinde yapıldığı halde yanlış iş gününe yazılmış kayıt bulunamadı.');
                    $this->line("Şube veya saat dilimi bilgisi eksik olduğu için incelenemeyen kayıt: {$ignored}");

                    return;
                }

                $candidateIds = $candidates->pluck('id')->all();
                $blocked = $this->findCollisions($candidates, $candidateIds);

                $this->table(
                    ['Kayıt', 'Şube', 'Form', 'Vardiya tarihi', 'Mevcut tarih', 'Gönderim saati'],
                    $candidates->map(fn (array $candidate): array => [
                        $candidate['id'],
                        $candidate['branch'],
                        $candidate['form'],
                        $candidate['to'],
                        $candidate['from'],
                        $candidate['submitted_at'],
                    ])->all()
                );

                $this->line("Toplam aday: {$candidates->count()} · Çakışma: {$blocked->count()} · İncelenemeyen kayıt: {$ignored}");

                if ($blocked->isNotEmpty()) {
                    foreach ($blocked as $message) {
                        $this->error($message);
                    }

                    throw new RuntimeException('Çakışma bulundu; hiçbir kayıt değiştirilmedi. Önce listelenen kayıtları inceleyin.');
                }

                if (! $this->option('apply')) {
                    $this->warn('Deneme modu: değişiklik yapılmadı. Listeyi inceleyip uygulamak için --apply kullanın.');

                    return;
                }

                foreach ($candidates as $candidate) {
                    $candidate['submission']->submission_date = $candidate['to'];
                    $candidate['submission']->save();
                }

                $this->info("{$candidates->count()} kaydın vardiya tarihi düzeltildi; submitted_at değiştirilmedi.");
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, DailySubmission>  $submissions
     * @param  Collection<int, Branch>  $branches
     * @return array{0: Collection<int, array{id: int, branch_id: int, branch: string, form_node_id: ?int, form: string, from: string, to: string, submitted_at: string, submission: DailySubmission}>, 1: int}
     */
    private function findCandidates(Collection $submissions, Collection $branches): array
    {
        $candidates = collect();
        $ignored = 0;

        foreach ($submissions as $submission) {
            $branch = $branches->get($submission->branch_id);
            if (! $branch || ! $branch->timezone) {
                $ignored++;

                continue;
            }

            $localSubmittedAt = $submission->submitted_at?->copy()->setTimezone($branch->timezone);
            if (! $localSubmittedAt || $localSubmittedAt->format('H:i') >= '05:00') {
                continue;
            }

            $submittedLocalDate = $localSubmittedAt->toDateString();
            if ($submission->submission_date->toDateString() !== $submittedLocalDate) {
                continue;
            }

            $form = $submission->form;
            $candidates->push([
                'id' => $submission->id,
                'branch_id' => $branch->id,
                'branch' => $branch->name,
                'form_node_id' => $submission->form_node_id,
                'form' => $form?->title ?? '(silinmiş form)',
                'from' => $submittedLocalDate,
                'to' => $branch->businessDate($submission->submitted_at),
                'submitted_at' => $localSubmittedAt->format('Y-m-d H:i:s T'),
                'submission' => $submission,
            ]);
        }

        return [$candidates, $ignored];
    }

    /**
     * @param  Collection<int, array{id: int, branch_id: int, branch: string, form_node_id: ?int, form: string, from: string, to: string, submitted_at: string, submission: DailySubmission}>  $candidates
     * @param  array<int, int>  $candidateIds
     * @return Collection<int, string>
     */
    private function findCollisions(Collection $candidates, array $candidateIds): Collection
    {
        $collisions = collect();

        foreach ($candidates as $candidate) {
            if (! $candidate['form_node_id']) {
                continue;
            }

            $exists = DailySubmission::query()
                ->where('branch_id', $candidate['branch_id'])
                ->where('form_node_id', $candidate['form_node_id'])
                ->where('shift', $candidate['submission']->shift)
                ->whereDate('submission_date', $candidate['to'])
                ->whereNotIn('id', $candidateIds)
                ->exists();

            if ($exists) {
                $collisions->push("#{$candidate['id']} {$candidate['branch']} / {$candidate['form']} → {$candidate['to']}: hedef gün ve vardiyada mevcut kayıt var.");
            }
        }

        return $collisions->unique()->values();
    }
}
