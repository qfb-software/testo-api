<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DailySubmission;
use App\Models\FormNode;
use App\Models\MeasurementMethod;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\TestoBranchAssignmentsSeeder;
use Database\Seeders\TestoCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TabletBranchFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_central_kitchen_catalog_seeds_answerable_forms_and_tablet_groups(): void
    {
        $this->seed([TestoCatalogSeeder::class, TestoBranchAssignmentsSeeder::class]);

        $branch = Branch::where('name', 'HUQQA MERKEZ MUTFAK')->firstOrFail();
        $forms = $branch->forms()->where('form_nodes.title', 'like', '0%')->get();

        $this->assertCount(9, $forms);

        $goodsAcceptance = $forms->firstWhere('title', '01-MAL KABUL FORMU');
        $this->assertNotNull($goodsAcceptance);
        $this->assertSame('select', collect($goodsAcceptance->fields)->firstWhere('label', 'ÜRÜNÜ KABUL EDİYORMUSUNUZ')['type']);
        $this->assertSame(['KABUL', 'ŞARTLI KABUL', 'RED'], collect($goodsAcceptance->fields)->firstWhere('label', 'ÜRÜNÜ KABUL EDİYORMUSUNUZ')['options']);
        $this->assertSame('checkbox', collect($goodsAcceptance->fields)->firstWhere('label', 'AMBALAJ UYGUNMUDUR')['type']);
        $this->assertSame('checkbox', collect($goodsAcceptance->fields)->firstWhere('label', 'ÜRÜN İÇERİSİNDE YABANCI MADDE VAR MI')['type']);

        $fridgeChecks = $forms->firstWhere('title', '02-DOLAP SICAKLIKLARI TAKİP FORMU');
        $this->assertCount(16, array_filter($fridgeChecks->fields, fn (array $field): bool => $field['type'] === 'temperature'));
        $this->assertTrue(collect($fridgeChecks->fields)->every(fn (array $field): bool => $field['required']));

        $warehouse = $branch->forms()->where('form_nodes.title', '06-DEPO HİJYENİ KONTROL FORMU')->firstOrFail();
        $this->assertCount(5, $warehouse->fields);
        $this->assertSame('checkbox', collect($warehouse->fields)->firstWhere('label', 'DEPO havalandırması çalışır durumda mı?')['type']);

        $production = $branch->forms()->where('form_nodes.title', '09-ÜRETİM PROSES KONTROL FORMU')->firstOrFail();
        $this->assertSame(['Uygun', 'Uygun değil'], collect($production->fields)->firstWhere('label', 'TAT')['options']);

        $thermometer = $branch->forms()->where('form_nodes.title', '11-TERMOMETRE DOĞRULAMA FORMU')->firstOrFail();
        $this->assertSame('Aylıktan yıllığa', $thermometer->metadata['tablet_group']);
    }

    public function test_tablet_form_returns_branch_questions_and_manual_metadata(): void
    {
        [$user, $branch, $form, $customFields] = $this->makeAssignedForm();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.0.fields', $customFields)
            ->assertJsonPath('forms.0.metadata.category', 'GENEL / GENERAL')
            ->assertJsonPath('forms.0.metadata.shifts.0', '1. Vardiya');
    }

    public function test_tablet_category_uses_translation_of_matching_folder_even_when_it_is_not_the_parent(): void
    {
        [$user, $branch, $form] = $this->makeAssignedForm();
        $parent = FormNode::create(['type' => 'folder', 'title' => 'Günlük Kontroller', 'fields' => [], 'metadata' => [], 'active' => true]);
        $categoryFolder = FormNode::create(['type' => 'folder', 'title' => 'BAR', 'fields' => [], 'metadata' => [], 'active' => true]);
        $form->update([
            'parent_id' => $parent->id,
            'metadata' => ['category' => 'BAR', 'frequency' => 'Günlük', 'shifts' => ['1. Vardiya']],
        ]);
        $branch->update([
            'branch_type' => 'international',
            'translations' => ['EN' => ['folders' => [(string) $categoryFolder->id => 'Bar']]],
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.0.category', 'BAR')
            ->assertJsonPath('forms.0.category_translation', 'Bar');
    }

    public function test_branch_admin_is_limited_to_assigned_branches_and_can_manage_local_categories(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['name' => 'Mutfak şubesi', 'timezone' => 'Europe/Istanbul']);
        $otherBranch = Branch::create(['name' => 'Bar şubesi', 'timezone' => 'Europe/Istanbul']);
        $this->actingAs($superAdmin, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'Atamasız yönetici', 'email' => 'unassigned@example.com', 'password' => 'very-secure-password',
            'role' => 'branch_admin',
        ])->assertUnprocessable()->assertJsonValidationErrors('branch_ids');
        $this->postJson('/api/admin/users', [
            'name' => 'Şube yöneticisi', 'email' => 'manager@example.com', 'password' => 'very-secure-password',
            'role' => 'branch_admin', 'branch_ids' => [$branch->id],
        ])->assertCreated();
        $manager = User::where('email', 'manager@example.com')->firstOrFail();
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Sıcaklık kontrolü',
            'fields' => [['id' => 'temperature', 'label' => 'Sıcaklık', 'type' => 'number', 'required' => true]],
            'metadata' => ['category' => 'MUTFAK', 'frequency' => 'Günlük', 'shifts' => ['1. Vardiya']],
            'active' => true,
        ]);
        $privateOtherForm = FormNode::create([
            'type' => 'form',
            'title' => 'Diğer şubeye özel form',
            'fields' => [],
            'metadata' => ['branch_scoped' => true],
            'active' => true,
        ]);
        $branch->forms()->attach($form->id, ['category' => 'MUTFAK']);
        $otherBranch->forms()->attach($form->id, ['category' => 'MUTFAK']);
        $otherBranch->forms()->attach($privateOtherForm->id);

        $this->actingAs($superAdmin, 'sanctum')
            ->putJson("/api/admin/branches/{$branch->id}/forms/{$form->id}/category", ['category' => 'MUTFAK'])
            ->assertOk();
        $this->putJson("/api/admin/branches/{$otherBranch->id}/forms/{$form->id}/category", ['category' => 'MUTFAK'])->assertOk();
        $category = DB::table('branch_form_categories')->where('branch_id', $branch->id)->where('name', 'MUTFAK')->first();
        $otherCategory = DB::table('branch_form_categories')->where('branch_id', $otherBranch->id)->where('name', 'MUTFAK')->first();
        $this->assertNotNull($category);
        $this->assertNotNull($otherCategory);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/branches')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $branch->id);
        $this->getJson("/api/admin/branches/{$otherBranch->id}/forms")->assertNotFound();
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->putJson("/api/admin/branches/{$branch->id}/categories/{$otherCategory->id}", ['active' => false])->assertNotFound();
        $this->assertDatabaseHas('branch_form_categories', ['id' => $otherCategory->id, 'active' => true]);
        $this->getJson('/api/admin/forms')->assertOk()->assertJsonMissing(['id' => $privateOtherForm->id]);
        $this->postJson("/api/admin/branches/{$branch->id}/forms", [
            'source_form_id' => $privateOtherForm->id,
            'form_mode' => 'required',
            'shifts' => ['1. Vardiya'],
        ])->assertNotFound();
        $this->putJson("/api/admin/branches/{$branch->id}/forms", ['form_ids' => [$privateOtherForm->id]])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Başka bir şubeye özel formlar atanamaz.');
        $this->getJson('/api/reports?date='.now('Europe/Istanbul')->toDateString().'&branch_id='.$otherBranch->id)
            ->assertOk()
            ->assertJsonCount(0, 'branches');
        $this->putJson("/api/admin/branches/{$branch->id}/categories/{$category->id}", ['active' => false])->assertOk();
        $this->getJson("/api/tablet/branches/{$branch->id}/forms")->assertOk()->assertJsonCount(0, 'forms');
        $this->deleteJson("/api/admin/branches/{$branch->id}/categories/{$category->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Pasif kategoriyi silmeden önce aktifleştirin.');
        $this->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", [
            'shift' => '1. Vardiya', 'answers' => ['temperature' => 4],
        ])->assertNotFound();
        $this->assertDatabaseHas('branch_form_categories', ['id' => $otherCategory->id, 'active' => true]);

        $this->putJson("/api/admin/branches/{$branch->id}/categories/{$category->id}", ['active' => true])->assertOk();
        $this->getJson("/api/tablet/branches/{$branch->id}/forms")->assertOk()->assertJsonCount(1, 'forms');
        $this->deleteJson("/api/admin/branches/{$branch->id}/categories/{$category->id}")->assertOk();
        $this->assertDatabaseHas('branch_forms', ['branch_id' => $branch->id, 'form_node_id' => $form->id, 'category' => '']);
        $this->assertDatabaseHas('branch_form_categories', ['id' => $otherCategory->id, 'active' => true]);
    }

    public function test_tablet_forms_keep_every_repeat_submission_as_a_separate_record(): void
    {
        [$user, $branch, $form] = $this->makeAssignedForm();
        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";
        $this->actingAs($user, 'sanctum')
            ->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => ['device_number' => 'T-01', 'temperature' => 3]])
            ->assertCreated();
        $this->postJson($endpoint, ['shift' => '1. Vardiya', 'repeat' => true, 'answers' => ['device_number' => 'T-02', 'temperature' => 8]])
            ->assertCreated();

        $this->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonCount(2, 'forms.0.submissions')
            ->assertJsonPath('forms.0.submissions.0.answers.device_number', 'T-01')
            ->assertJsonPath('forms.0.submissions.1.answers.device_number', 'T-02');
    }

    public function test_date_time_and_optional_end_answers_carry_form_into_second_shift_until_closed(): void
    {
        $user = User::factory()->create(['role' => 'branch_user']);
        $branch = Branch::create(['name' => 'Vardiya devir testi', 'timezone' => 'Europe/Istanbul']);
        $user->branches()->attach($branch->id);
        $fields = [
            ['id' => 'started_at', 'label' => 'Başlangıç zamanı', 'type' => 'date_time', 'required' => true],
            ['id' => 'ended_at', 'label' => 'Bitiş zamanı', 'type' => 'end', 'required' => true],
        ];
        $form = FormNode::create(['type' => 'form', 'title' => 'Vardiya devreden form', 'fields' => $fields, 'metadata' => ['form_mode' => 'required'], 'active' => true]);
        $branch->forms()->attach($form->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

        $this->actingAs($user, 'sanctum')
            ->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => ['started_at' => '2026-12-07 08:30']])
            ->assertCreated();

        $this->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.0.metadata.shifts.1', '2. Vardiya');

        $reportUrl = '/api/reports?date='.now($branch->timezone)->toDateString().'&branch_id='.$branch->id;
        $this->getJson($reportUrl)->assertOk()->assertJsonPath('branches.0.forms.0.shifts.1', '2. Vardiya');

        $carryId = DailySubmission::where('form_node_id', $form->id)->value('id');
        $this->postJson($endpoint, ['shift' => '2. Vardiya', 'carry_submission_id' => $carryId, 'answers' => ['started_at' => '2026-12-07 14:00']])
            ->assertCreated();
        $this->postJson($endpoint, ['shift' => '2. Vardiya', 'carry_submission_id' => $carryId, 'repeat' => true, 'answers' => ['started_at' => '2026-12-07 14:00', 'ended_at' => '2026-12-07 18:00']])
            ->assertCreated();
        $closedForm = FormNode::create(['type' => 'form', 'title' => 'Kapanmış vardiya formu', 'fields' => $fields, 'metadata' => ['form_mode' => 'required'], 'active' => true]);
        $branch->forms()->attach($closedForm->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
        $closedEndpoint = "/api/tablet/branches/{$branch->id}/forms/{$closedForm->id}/submit";
        $this->postJson($closedEndpoint, ['shift' => '1. Vardiya', 'answers' => ['started_at' => '2026-12-07 08:30', 'ended_at' => '2026-12-07 11:30']])->assertCreated();
        $this->postJson($closedEndpoint, ['shift' => '2. Vardiya', 'answers' => ['started_at' => '2026-12-07 14:00']])->assertUnprocessable();
    }

    public function test_all_open_end_submissions_carry_to_next_day_and_can_be_closed_independently(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Europe/Istanbul'));
        try {
            $user = User::factory()->create(['role' => 'branch_user']);
            $branch = Branch::create(['name' => 'Çözündürme taşıma testi', 'timezone' => 'Europe/Istanbul']);
            $user->branches()->attach($branch->id);
            $fields = [
                ['id' => 'product', 'label' => 'Ürün', 'type' => 'text', 'required' => true],
                ['id' => 'started_at', 'label' => 'Başlangıç', 'type' => 'date_time', 'required' => true],
                ['id' => 'ended_at', 'label' => 'Bitiş', 'type' => 'end', 'required' => true],
            ];
            $form = FormNode::create(['type' => 'form', 'title' => 'Çözündürme', 'fields' => $fields, 'metadata' => ['form_mode' => 'required'], 'active' => true]);
            $branch->forms()->attach($form->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
            $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

            $this->actingAs($user, 'sanctum')
                ->postJson($endpoint, ['shift' => '1. Vardiya', 'repeat' => true, 'answers' => ['product' => 'Tavuk', 'started_at' => '2026-12-07 08:30']])->assertCreated();
            $this->postJson($endpoint, ['shift' => '1. Vardiya', 'repeat' => true, 'answers' => ['product' => 'Balık', 'started_at' => '2026-12-07 09:00']])->assertCreated();
            $ids = DailySubmission::where('form_node_id', $form->id)->orderBy('id')->pluck('id')->all();
            $this->assertCount(2, $ids);

            Carbon::setTestNow(Carbon::parse('2026-12-08 08:00:00', 'Europe/Istanbul'));
            $this->getJson("/api/tablet/branches/{$branch->id}/forms")
                ->assertOk()
                ->assertJsonCount(2, 'forms.0.submissions')
                ->assertJsonPath('forms.0.metadata.shifts.1', '2. Vardiya');

            $this->postJson($endpoint, [
                'shift' => '1. Vardiya', 'repeat' => true, 'carry_submission_id' => $ids[0],
                'answers' => ['product' => 'Tavuk', 'started_at' => '2026-12-07 08:30', 'ended_at' => '2026-12-08 10:00'],
            ])->assertCreated();

            $this->getJson("/api/tablet/branches/{$branch->id}/forms")
                ->assertOk()
                ->assertJsonCount(2, 'forms.0.submissions')
                ->assertJsonPath('forms.0.submissions.0.id', $ids[0])
                ->assertJsonPath('forms.0.submissions.0.answers.ended_at', '2026-12-08 10:00')
                ->assertJsonPath('forms.0.submissions.1.id', $ids[1]);

            $this->postJson($endpoint, [
                'shift' => '2. Vardiya', 'repeat' => true, 'carry_submission_id' => $ids[1],
                'answers' => ['product' => 'Balık', 'started_at' => '2026-12-07 09:00', 'ended_at' => '2026-12-08 11:00'],
            ])->assertCreated();
            $this->postJson($endpoint, [
                'shift' => '2. Vardiya', 'repeat' => true, 'carry_submission_id' => $ids[0],
                'answers' => ['product' => 'Tavuk', 'started_at' => '2026-12-07 08:30', 'ended_at' => '2026-12-08 10:00'],
            ])->assertUnprocessable();

            $this->assertDatabaseCount('daily_submissions', 2);
            $first = DailySubmission::findOrFail($ids[0]);
            $second = DailySubmission::findOrFail($ids[1]);
            $this->assertSame('2026-12-08', $first->submission_date->toDateString());
            $this->assertSame('2026-12-08', $second->submission_date->toDateString());
            $this->assertSame('1. Vardiya', $first->shift);
            $this->assertSame('2. Vardiya', $second->shift);
            $this->getJson("/api/tablet/branches/{$branch->id}/forms")
                ->assertOk()
                ->assertJsonCount(2, 'forms.0.submissions')
                ->assertJsonPath('forms.0.completed_shifts.0', '1. Vardiya')
                ->assertJsonPath('forms.0.completed_shifts.1', '2. Vardiya');
            $report = $this->getJson('/api/reports?date=2026-12-08&branch_id='.$branch->id)->assertOk();
            $history = $report->json('branches.0.forms.0.submission_history_by_shift');
            $this->assertSame('Tavuk', $history['1. Vardiya'][0]['answers']['product']);
            $this->assertSame('Balık', $history['2. Vardiya'][0]['answers']['product']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_open_carry_submission_uses_the_current_shift_when_client_keeps_a_stale_shift_selected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Europe/Istanbul'));
        try {
            $user = User::factory()->create(['role' => 'branch_user']);
            $branch = Branch::create([
                'name' => 'Eski vardiya seçimi testi',
                'timezone' => 'Europe/Istanbul',
                'shift_schedule' => [
                    '1. Vardiya' => ['start' => '08:00', 'end' => '16:00'],
                    '2. Vardiya' => ['start' => '16:00', 'end' => '00:00'],
                ],
            ]);
            $user->branches()->attach($branch->id);
            $fields = [
                ['id' => 'product', 'label' => 'Ürün', 'type' => 'text', 'required' => true],
                ['id' => 'ended_at', 'label' => 'Bitiş', 'type' => 'end', 'required' => true],
            ];
            $form = FormNode::create(['type' => 'form', 'title' => 'Çözündürme', 'fields' => $fields, 'metadata' => ['form_mode' => 'required'], 'active' => true]);
            $branch->forms()->attach($form->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
            $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

            $this->actingAs($user, 'sanctum')
                ->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => ['product' => 'Tavuk']])
                ->assertCreated();
            $submission = DailySubmission::where('form_node_id', $form->id)->firstOrFail();

            Carbon::setTestNow(Carbon::parse('2026-12-08 17:00:00', 'Europe/Istanbul'));
            $this->postJson($endpoint, [
                'shift' => '1. Vardiya', // stale selection retained by the tablet
                'carry_submission_id' => $submission->id,
                'answers' => ['product' => 'Tavuk', 'ended_at' => '2026-12-08 17:00'],
            ])->assertCreated();

            $this->assertSame('2. Vardiya', $submission->fresh()->shift);
            $this->assertSame('2026-12-08', $submission->fresh()->submission_date->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_submit_validates_and_saves_the_branch_override_questions(): void
    {
        [$user, $branch, $form] = $this->makeAssignedForm();
        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

        $this->actingAs($user, 'sanctum')
            ->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => ['device_number' => 'T-04']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('answers.temperature');

        $this->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => [
            'device_number' => 'T-04',
            'temperature' => -18.5,
        ]])->assertCreated();

        $this->assertDatabaseHas('daily_submissions', [
            'branch_id' => $branch->id,
            'form_node_id' => $form->id,
            'answers' => json_encode(['device_number' => 'T-04', 'temperature' => -18.5]),
        ]);

        $date = now($branch->timezone)->toDateString();
        $reportUrl = "/api/reports?date={$date}&branch_id={$branch->id}";
        $this->getJson($reportUrl)
            ->assertOk()
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.label', 'Termometre numarasını giriniz')
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.1.value', -18.5);

        $this->get("/api/reports/pdf?date={$date}&branch_id={$branch->id}")
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_measurement_rules_are_returned_in_tablet_and_report(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Sınır test şubesi', 'timezone' => 'Europe/Istanbul']);
        $fields = [['id' => 'tpm', 'label' => 'TPM', 'type' => 'number', 'required' => true, 'warning_max' => 20, 'alarm_max' => 24, 'corrective_action' => 'Yağı değiştirin']];
        $form = FormNode::create(['type' => 'form', 'title' => 'Ölçüm', 'fields' => $fields, 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);
        $this->actingAs($user, 'sanctum')->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()->assertJsonPath('forms.0.fields.0.warning_max', 20)->assertJsonPath('forms.0.fields.0.alarm_max', 24);
        $this->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", ['answers' => ['tpm' => 25]])->assertCreated();
        $this->getJson('/api/reports?date='.now($branch->timezone)->toDateString().'&branch_id='.$branch->id)
            ->assertOk()->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.value', 25)
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.warning_max', 20)
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.alarm_max', 24)
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.corrective_action', 'Yağı değiştirin');
        $this->get('/api/reports/pdf?date='.now($branch->timezone)->toDateString().'&branch_id='.$branch->id)->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_measurement_methods_can_be_attached_to_any_field_and_are_saved_to_reports(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Ölçüm şekli şubesi', 'timezone' => 'Europe/Istanbul']);
        $method = MeasurementMethod::create(['name' => 'Daldırma yöntemi', 'active' => true]);
        $field = ['id' => 'package_check', 'label' => 'Ambalaj sağlam mı?', 'type' => 'checkbox', 'required' => true, 'measurement_method_ids' => [$method->id]];
        $form = FormNode::create(['type' => 'form', 'title' => 'Ambalaj kontrolü', 'fields' => [$field], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);
        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

        $this->actingAs($user, 'sanctum')->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()->assertJsonPath('forms.0.fields.0.measurement_methods.0', 'Daldırma yöntemi');
        $this->postJson($endpoint, ['answers' => ['package_check' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors('measurement_methods.package_check');
        $this->postJson($endpoint, ['answers' => ['package_check' => true], 'measurement_methods' => ['package_check' => 'Daldırma yöntemi']])
            ->assertCreated();

        $date = now($branch->timezone)->toDateString();
        $this->getJson("/api/reports?date={$date}&branch_id={$branch->id}")
            ->assertOk()->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.value', true)
            ->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.measurement_method', 'Daldırma yöntemi');
    }

    public function test_new_rule_can_be_autosaved_before_its_name_is_entered(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Kural taslağı testi',
            'fields' => [],
            'metadata' => [],
            'active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/forms/{$form->id}", [
                'fields' => [[
                    'id' => 'temperature',
                    'label' => 'Sıcaklığı girin',
                    'type' => 'temperature',
                    'required' => true,
                    'unit' => '°C',
                    'rules' => [[
                        'name' => '',
                        'operator' => 'gt',
                        'value' => '4',
                        'severity' => 'critical',
                        'action' => '',
                    ]],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('fields.0.rules.0.name', null)
            ->assertJsonPath('fields.0.rules.0.operator', 'gt');
    }

    public function test_select_answers_are_validated_against_options_without_nested_rule_arrays(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Ölçüm yöntemi test şubesi', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Ürün sıcaklıkları takip formu',
            'fields' => [['id' => 'method', 'label' => 'Sıcaklık ölçüm şeklini seçiniz', 'type' => 'select', 'options' => ['Daldırmalı', 'Infrared ölçüm (yüzey sıcaklığı)'], 'required' => true]],
            'metadata' => [],
            'active' => true,
        ]);
        $branch->forms()->attach($form->id);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", [
                'answers' => ['method' => 'Infrared ölçüm (yüzey sıcaklığı)'],
            ])
            ->assertCreated();
    }

    public function test_assigned_shifts_are_specific_to_each_branch(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $first = Branch::create(['name' => 'Birinci', 'timezone' => 'Europe/Istanbul']);
        $second = Branch::create(['name' => 'İkinci', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create(['type' => 'form', 'title' => 'Kontrol', 'fields' => [['id' => 'ok', 'label' => 'Uygun mu?', 'type' => 'checkbox', 'required' => true]], 'metadata' => [], 'active' => true]);
        $first->forms()->attach($form->id);
        $second->forms()->attach($form->id);
        $this->actingAs($user, 'sanctum')->putJson("/api/admin/branches/{$first->id}/forms/{$form->id}/shifts", ['shifts' => ['1. Vardiya']])->assertOk();
        $this->putJson("/api/admin/branches/{$second->id}/forms/{$form->id}/shifts", ['shifts' => ['2. Vardiya']])->assertOk();
        $this->getJson("/api/tablet/branches/{$first->id}/forms")->assertOk()->assertJsonPath('forms.0.metadata.shifts.0', '1. Vardiya');
        $this->getJson("/api/tablet/branches/{$second->id}/forms")->assertOk()->assertJsonPath('forms.0.metadata.shifts.0', '2. Vardiya');
        $this->postJson("/api/tablet/branches/{$first->id}/forms/{$form->id}/submit", ['shift' => '2. Vardiya', 'answers' => ['ok' => true]])->assertUnprocessable();
        $this->postJson("/api/tablet/branches/{$first->id}/forms/{$form->id}/submit", ['shift' => '1. Vardiya', 'answers' => ['ok' => true]])->assertCreated();
        $this->getJson("/api/tablet/branches/{$first->id}/forms")->assertJsonPath('forms.0.completed_shifts.0', '1. Vardiya');
        $this->getJson("/api/admin/branches/{$second->id}/forms")->assertJsonPath("overrides.{$form->id}.shifts.0", '2. Vardiya');
    }

    public function test_branch_form_creation_copies_templates_without_changing_existing_branch_forms(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $first = Branch::create(['name' => 'Yeni şube A', 'timezone' => 'Europe/Istanbul']);
        $second = Branch::create(['name' => 'Yeni şube B', 'timezone' => 'Europe/Istanbul']);
        $sourceFields = [['id' => 'source_q', 'label' => 'Kaynak soru', 'type' => 'text', 'required' => true]];
        $source = FormNode::create([
            'type' => 'form', 'title' => 'Ortak şablon', 'fields' => $sourceFields,
            'metadata' => ['category' => 'GENEL', 'frequency' => 'Günlük'], 'active' => true,
        ]);
        $first->forms()->attach($source->id);
        $second->forms()->attach($source->id);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/branches/{$first->id}/forms", [
                'source_form_id' => $source->id,
                'title' => 'Şubeye özel kontrol',
                'form_mode' => 'required',
                'shifts' => ['1. Vardiya'],
            ])
            ->assertCreated()
            ->assertJsonPath('metadata.branch_scoped', true)
            ->assertJsonPath('metadata.category', 'GENEL');

        $created = FormNode::where('title', 'Şubeye özel kontrol')->firstOrFail();
        $this->assertSame($sourceFields, $created->fields);
        $this->assertSame($sourceFields, $source->fresh()->fields);
        $this->getJson("/api/admin/branches/{$first->id}/forms")
            ->assertOk()
            ->assertJsonPath('form_ids.1', $created->id)
            ->assertJsonPath("overrides.{$created->id}.shifts.0", '1. Vardiya');
        $this->getJson("/api/admin/branches/{$second->id}/forms")
            ->assertOk()
            ->assertJsonPath('form_ids.0', $source->id)
            ->assertJsonCount(1, 'form_ids');

        $branchFields = [['id' => 'branch_q', 'label' => 'Yalnız A şubesinde', 'type' => 'checkbox', 'required' => true]];
        $this->putJson("/api/admin/branches/{$first->id}/forms/{$created->id}", [
            'title' => 'Şubeye özel kontrol', 'fields' => $branchFields,
        ])->assertOk();
        $branchMetadata = $created->fresh()->metadata;
        $branchMetadata['valid_from'] = now()->toDateString();
        $branchMetadata['version_status'] = 'approved';
        $this->putJson("/api/admin/forms/{$created->id}", ['metadata' => $branchMetadata, 'active' => true])->assertOk();
        $this->getJson("/api/tablet/branches/{$first->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.1.fields', $branchFields);
        $this->getJson("/api/tablet/branches/{$second->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.0.fields', $sourceFields);
    }

    public function test_new_branch_category_is_local_metadata_and_not_a_library_folder(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Kategori şubesi', 'timezone' => 'Europe/Istanbul']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/branches/{$branch->id}/forms", [
                'title' => 'Açılış kontrolü', 'new_category' => 'Açılış',
                'form_mode' => 'optional', 'shifts' => ['2. Vardiya'],
            ])
            ->assertCreated()
            ->assertJsonPath('metadata.category', 'Açılış')
            ->assertJsonPath('metadata.form_mode', 'optional')
            ->assertJsonPath('parent_id', null);

        $this->assertDatabaseCount('form_nodes', 1);
        $this->getJson("/api/admin/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonPath('overrides.1.shifts.0', '2. Vardiya');
    }

    public function test_branch_form_category_moves_are_isolated_and_branch_copy_is_repeat_safe(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $source = Branch::create(['name' => 'Kaynak şube', 'timezone' => 'Europe/Istanbul']);
        $target = Branch::create(['name' => 'Hedef şube', 'timezone' => 'Europe/Istanbul']);
        $fields = [['id' => 'check', 'label' => 'Kontrol sorusu', 'type' => 'checkbox', 'required' => true]];
        $form = FormNode::create([
            'type' => 'form', 'title' => 'Kontrol', 'fields' => $fields,
            'metadata' => ['category' => 'Genel', 'tablet_group' => 'Eski kategori', 'version_status' => 'approved', 'valid_from' => now()->toDateString()], 'active' => true,
        ]);
        $source->forms()->attach($form->id, ['custom_title' => 'Kaynak form', 'custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
        $target->forms()->attach($form->id);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/branches/{$source->id}/forms/{$form->id}/category", ['category' => 'Açılış'])
            ->assertOk()
            ->assertJsonPath('category', 'Açılış');
        $this->getJson("/api/admin/branches/{$source->id}/forms")->assertJsonPath("overrides.{$form->id}.category", 'Açılış');
        $this->getJson("/api/admin/branches/{$target->id}/forms")->assertJsonPath("overrides.{$form->id}.category", 'Genel');

        $this->postJson("/api/admin/branches/{$source->id}/copy-forms", ['target_branch_id' => $target->id])
            ->assertOk()->assertJsonPath('copied', 1)->assertJsonPath('skipped', 0);
        $targetForms = $this->getJson("/api/admin/branches/{$target->id}/forms")->assertOk()->json('overrides');
        $this->assertCount(2, $targetForms);
        $copiedId = collect($targetForms)->keys()->first(fn ($id) => (int) $id !== $form->id);
        $this->assertNotNull($copiedId);
        $this->assertSame('Açılış', $targetForms[$copiedId]['category']);
        $this->assertSame(['1. Vardiya'], $targetForms[$copiedId]['shifts']);
        $this->assertSame($fields, $targetForms[$copiedId]['fields']);

        $this->postJson("/api/admin/branches/{$source->id}/copy-forms", ['target_branch_id' => $target->id])
            ->assertOk()->assertJsonPath('copied', 0)->assertJsonPath('skipped', 1);
        $this->assertDatabaseCount('form_nodes', 2);
        $this->getJson("/api/tablet/branches/{$source->id}/forms")
            ->assertJsonPath('forms.0.category', 'Açılış')
            ->assertJsonPath('forms.0.metadata.category', 'Açılış')
            ->assertJsonPath('forms.0.metadata.tablet_group', 'Eski kategori')
            ->assertJsonPath('forms.0.fields.0.label', 'Kontrol sorusu');
        $this->getJson("/api/tablet/branches/{$target->id}/forms")
            ->assertJsonPath('forms.1.category', 'Açılış')
            ->assertJsonPath('forms.1.metadata.category', 'Açılış');
    }

    public function test_hidden_conditional_required_question_does_not_block_submission(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Koşul testi', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create(['type' => 'form', 'title' => 'Koşul', 'fields' => [
            ['id' => 'issue', 'label' => 'Sorun var mı?', 'type' => 'checkbox', 'required' => true],
            ['id' => 'details', 'label' => 'Sorunu açıklayın', 'type' => 'text', 'required' => true, 'visible_if' => ['field_id' => 'issue', 'equals' => true]],
        ], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);
        $this->actingAs($user, 'sanctum')->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", ['answers' => ['issue' => true]])->assertUnprocessable()->assertJsonValidationErrors('answers.details');
        $this->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", ['answers' => ['issue' => false]])->assertCreated();
    }

    public function test_conditional_question_stays_hidden_when_its_source_is_hidden(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'İç içe koşul testi', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create(['type' => 'form', 'title' => 'İç içe koşul', 'fields' => [
            ['id' => 'issue', 'label' => 'Sorun var mı?', 'type' => 'checkbox', 'required' => true],
            ['id' => 'kind', 'label' => 'Sorun türü', 'type' => 'select', 'options' => ['A', 'B'], 'required' => true, 'visible_if' => ['field_id' => 'issue', 'equals' => true]],
            ['id' => 'details', 'label' => 'Ayrıntı', 'type' => 'text', 'required' => true, 'visible_if' => ['field_id' => 'kind', 'equals' => 'A']],
        ], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", [
                'answers' => ['issue' => false, 'kind' => 'A'],
                'notes' => ['details' => 'Gizli sorudan kalan eski not'],
            ])
            ->assertCreated();

        $this->assertDatabaseHas('daily_submissions', [
            'form_node_id' => $form->id,
            'notes' => json_encode([]),
        ]);
    }

    public function test_conditional_temperature_question_appears_after_any_product_is_selected(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Sıcak servis koşul testi', 'timezone' => 'Europe/Istanbul']);
        $product = Product::create(['name' => 'Somon', 'category' => 'Balık', 'active' => true]);
        $form = FormNode::create(['type' => 'form', 'title' => 'Sıcak servis', 'fields' => [
            ['id' => 'product', 'label' => 'Ölçüm yapılacak ürün', 'type' => 'product', 'required' => true],
            ['id' => 'temperature', 'label' => 'Ölçümü yapınız', 'type' => 'temperature', 'required' => true, 'visible_if' => ['field_id' => 'product', 'equals' => null]],
        ], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", [
                'answers' => ['product' => $product->name, 'temperature' => 63],
            ])
            ->assertCreated();
    }

    public function test_question_notes_are_saved_and_returned_in_reports(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Açıklama şubesi', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create(['type' => 'form', 'title' => 'Kontrol', 'fields' => [
            ['id' => 'ok', 'label' => 'Uygun mu?', 'type' => 'checkbox', 'required' => true],
            ['id' => 'temperature', 'label' => 'Sıcaklık', 'type' => 'temperature', 'required' => true],
        ], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);
        $url = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";
        $this->actingAs($user, 'sanctum')->postJson($url, ['answers' => ['ok' => false, 'temperature' => 5], 'notes' => ['ok' => str_repeat('a', 2001)]])->assertUnprocessable();
        $this->postJson($url, ['shift' => '1. Vardiya', 'answers' => ['ok' => false, 'temperature' => 5], 'notes' => ['ok' => 'Ambalaj hasarlı', 'temperature' => 'Tekrar ölçüldü', 'unknown' => 'saklanmamalı']])->assertCreated();
        $this->assertDatabaseHas('daily_submissions', ['form_node_id' => $form->id, 'notes' => json_encode(['ok' => 'Ambalaj hasarlı', 'temperature' => 'Tekrar ölçüldü'])]);
        $report = '/api/reports?date='.now($branch->timezone)->toDateString().'&branch_id='.$branch->id;
        $this->getJson($report)->assertOk()->assertJsonPath('branches.0.forms.0.submission.answer_rows.0.note', 'Ambalaj hasarlı')->assertJsonPath('branches.0.forms.0.submission.answer_rows.1.note', 'Tekrar ölçüldü');
        $this->assertSame('Ambalaj hasarlı', $this->getJson($report)->json()['branches'][0]['forms'][0]['submissions_by_shift']['1. Vardiya']['notes']['ok']);
        $this->get('/api/reports/pdf?date='.now($branch->timezone)->toDateString().'&branch_id='.$branch->id)->assertOk();
    }

    public function test_required_checkbox_accepts_no_as_a_real_answer(): void
    {
        $user = User::factory()->create(['role' => 'branch_user']);
        $branch = Branch::create(['name' => 'HuQQabaz Garden', 'timezone' => 'Europe/Istanbul']);
        $user->branches()->attach($branch->id);
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Mal kabul kontrolü',
            'fields' => [['id' => 'package_ok', 'label' => 'Ambalaj uygun mu?', 'type' => 'checkbox', 'required' => true]],
            'metadata' => [],
            'active' => true,
        ]);
        $branch->forms()->attach($form->id);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit", ['answers' => ['package_ok' => false]])
            ->assertCreated();

        $this->assertDatabaseHas('daily_submissions', [
            'branch_id' => $branch->id,
            'form_node_id' => $form->id,
            'answers' => json_encode(['package_ok' => false]),
        ]);
    }

    public function test_draft_or_future_forms_stay_hidden_even_when_active(): void
    {
        $user = User::factory()->create(['role' => 'branch_user']);
        $branch = Branch::create(['name' => 'Test Şube', 'timezone' => 'Europe/Istanbul']);
        $user->branches()->attach($branch->id);
        $today = now($branch->timezone)->toDateString();

        $draft = FormNode::create([
            'type' => 'form',
            'title' => 'Aktif işaretli taslak',
            'fields' => [['id' => 'answer', 'label' => 'Yanıt', 'type' => 'text', 'required' => false]],
            'metadata' => ['version_status' => 'draft'],
            'active' => true,
        ]);
        $future = FormNode::create([
            'type' => 'form',
            'title' => 'İleri tarihli form',
            'fields' => [['id' => 'answer', 'label' => 'Yanıt', 'type' => 'text', 'required' => false]],
            'metadata' => ['version_status' => 'approved', 'valid_from' => now($branch->timezone)->addDay()->toDateString()],
            'active' => true,
        ]);
        $branch->forms()->attach([$draft->id, $future->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonCount(0, 'forms');

        $this->postJson("/api/tablet/branches/{$branch->id}/forms/{$draft->id}/submit", ['answers' => ['answer' => 'test']])
            ->assertNotFound();

        $this->getJson("/api/reports?date={$today}&branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonPath('branches.0.forms', []);
    }

    public function test_admin_can_edit_and_deactivate_branch_without_deleting_its_assignments(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['name' => 'Düzenlenecek şube', 'country_code' => 'TR', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Atanmış form',
            'fields' => [],
            'metadata' => [],
            'active' => false,
        ]);
        $branch->forms()->attach($form->id);

        $branchUser = User::factory()->create(['role' => 'branch_user']);
        $branch->users()->attach($branchUser->id);
        $submission = DailySubmission::create([
            'branch_id' => $branch->id,
            'form_node_id' => $form->id,
            'user_id' => $branchUser->id,
            'submission_date' => '2026-12-07',
            'answers' => ['answer' => 'geçmiş'],
            'submitted_at' => '2026-12-07 10:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/branches/{$branch->id}", ['name' => 'Yeni şube adı', 'timezone' => 'Asia/Muscat'])
            ->assertOk()
            ->assertJsonPath('name', 'Yeni şube adı')
            ->assertJsonPath('timezone', 'Asia/Muscat');

        $this->putJson("/api/admin/branches/{$branch->id}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('active', false);

        $this->getJson('/api/admin/branches')
            ->assertOk()
            ->assertJsonPath('0.active', false);
        $this->getJson('/api/branches')->assertOk()->assertJsonMissing(['id' => $branch->id]);
        $this->getJson("/api/tablet/branches/{$branch->id}/forms")->assertNotFound();

        $this->deleteJson("/api/admin/branches/{$branch->id}")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Bu şubede form ataması, kullanıcı veya geçmiş kayıt var. Verileri korumak için şubeyi silmek yerine pasife alın.');

        $this->assertDatabaseHas('branch_forms', ['branch_id' => $branch->id, 'form_node_id' => $form->id]);
        $this->assertDatabaseHas('branch_user', ['branch_id' => $branch->id, 'user_id' => $branchUser->id]);
        $this->assertDatabaseHas('daily_submissions', ['id' => $submission->id]);

        $this->deleteJson("/api/admin/branches/{$branch->id}?confirm_cascade=1")
            ->assertNoContent();

        $this->assertDatabaseMissing('branches', ['id' => $branch->id]);
        $this->assertDatabaseMissing('branch_forms', ['branch_id' => $branch->id, 'form_node_id' => $form->id]);
        $this->assertDatabaseMissing('branch_user', ['branch_id' => $branch->id, 'user_id' => $branchUser->id]);
        $this->assertDatabaseMissing('daily_submissions', ['id' => $submission->id]);
        $this->assertModelExists($form);
        $this->assertModelExists($branchUser);
    }

    public function test_admin_can_remove_a_branch_without_related_records(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['name' => 'Boş şube', 'timezone' => 'Europe/Istanbul']);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/branches/{$branch->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('branches', ['id' => $branch->id]);
    }

    public function test_branch_override_accepts_a_form_with_no_questions_yet(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $branch = Branch::create(['name' => 'Test Şube', 'timezone' => 'Europe/Istanbul']);
        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Yeni form şablonu',
            'fields' => [],
            'metadata' => ['version_status' => 'draft'],
            'active' => false,
        ]);
        $this->actingAs($admin, 'sanctum');
        $this->putJson("/api/admin/branches/{$branch->id}/forms", ['form_ids' => [$form->id]])
            ->assertOk();

        $this->putJson("/api/admin/branches/{$branch->id}/forms/{$form->id}", [
            'title' => 'Şube formu',
            'fields' => [],
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('branch_forms', [
            'branch_id' => $branch->id,
            'form_node_id' => $form->id,
            'custom_fields' => '[]',
        ]);
    }

    public function test_product_catalog_choices_reach_tablet_and_inactive_catalog_products_are_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $branch = Branch::create(['name' => 'Ürün şubesi', 'timezone' => 'Europe/Istanbul']);
        $field = ['id' => 'item', 'label' => 'Ürün seçin', 'type' => 'product', 'required' => true];
        $form = FormNode::create(['type' => 'form', 'title' => 'Mal kabul', 'fields' => [$field], 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/products', ['name' => 'Taze somon', 'category' => 'Balık'])
            ->assertCreated()
            ->assertJsonPath('active', true);

        $product = collect($this->getJson('/api/admin/products')->assertOk()->json())->firstWhere('name', 'Taze somon');
        $this->assertNotNull($product);
        $tabletOptions = $this->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->assertJsonPath('forms.0.fields.0.type', 'product')
            ->json('forms.0.fields.0.options');
        $this->assertContains('Taze somon', $tabletOptions);

        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";
        $this->postJson($endpoint, ['repeat' => true, 'answers' => ['other' => 'yanıt']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('answers.item');
        $this->postJson($endpoint, ['repeat' => true, 'answers' => ['item' => 'Başka ürün']])->assertCreated();
        $this->postJson($endpoint, ['repeat' => true, 'answers' => ['item' => $product['name']]])->assertCreated();

        $this->putJson("/api/admin/products/{$product['id']}", ['active' => false])->assertOk();
        $tabletOptions = $this->getJson("/api/tablet/branches/{$branch->id}/forms")
            ->assertOk()
            ->json('forms.0.fields.0.options');
        $this->assertNotContains('Taze somon', $tabletOptions);
        $this->postJson($endpoint, ['repeat' => true, 'answers' => ['item' => $product['name']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('answers.item');
        $this->postJson($endpoint, ['repeat' => true, 'answers' => ['item' => str_repeat('x', 161)]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('answers.item');
    }

    public function test_open_carry_submission_can_close_with_a_product_that_was_deactivated_after_start(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 10:00:00', 'Europe/Istanbul'));
        try {
            $user = User::factory()->create(['role' => 'branch_user']);
            $branch = Branch::create(['name' => 'Pasif ürün çözündürme', 'timezone' => 'Europe/Istanbul']);
            $user->branches()->attach($branch->id);
            $product = Product::create(['name' => 'Dondurulmuş ürün', 'category' => 'Test', 'active' => true]);
            $fields = [
                ['id' => 'product', 'label' => 'Ürün', 'type' => 'product', 'required' => true],
                ['id' => 'ended_at', 'label' => 'Bitiş', 'type' => 'end', 'required' => true],
            ];
            $form = FormNode::create(['type' => 'form', 'title' => 'Ürün çözündürme', 'fields' => $fields, 'metadata' => [], 'active' => true]);
            $branch->forms()->attach($form->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['1. Vardiya'])]);
            $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";

            $this->actingAs($user, 'sanctum')
                ->postJson($endpoint, ['shift' => '1. Vardiya', 'answers' => ['product' => $product->name]])
                ->assertCreated();
            $submission = DailySubmission::where('form_node_id', $form->id)->firstOrFail();
            $product->update(['active' => false]);

            $this->postJson($endpoint, [
                'shift' => '1. Vardiya',
                'carry_submission_id' => $submission->id,
                'answers' => ['product' => $product->name, 'ended_at' => '2026-12-07 11:00'],
            ])->assertCreated();

            $this->assertSame('2026-12-07 11:00', $submission->fresh()->answers['ended_at']);
        } finally {
            $this->travelBack();
        }
    }

    public function test_overnight_shift_is_open_after_midnight_until_its_exclusive_end(): void
    {
        $user = User::factory()->create(['role' => 'branch_user']);
        $branch = Branch::create([
            'name' => 'Gece vardiyası şubesi',
            'timezone' => 'Europe/Istanbul',
            'shift_schedule' => ['2. Vardiya' => ['start' => '16:00', 'end' => '02:00']],
        ]);
        $user->branches()->attach($branch->id);
        $fields = [['id' => 'answer', 'label' => 'Yanıt', 'type' => 'text', 'required' => true]];
        $form = FormNode::create(['type' => 'form', 'title' => 'Gece kontrolü', 'fields' => $fields, 'metadata' => [], 'active' => true]);
        $branch->forms()->attach($form->id, ['custom_fields' => json_encode($fields), 'shifts' => json_encode(['2. Vardiya'])]);
        $endpoint = "/api/tablet/branches/{$branch->id}/forms/{$form->id}/submit";
        $this->actingAs($user, 'sanctum');

        try {
            $this->travelTo(Carbon::parse('2026-12-08 00:30:00', 'Europe/Istanbul'));
            $this->postJson($endpoint, ['shift' => '2. Vardiya', 'answers' => ['answer' => 'gece']])->assertCreated();

            $this->assertSame('2026-12-07', DailySubmission::firstOrFail()->submission_date->toDateString());
            $this->getJson("/api/tablet/branches/{$branch->id}/forms")
                ->assertOk()
                ->assertJsonPath('date', '2026-12-07')
                ->assertJsonPath('forms.0.completed', true);
            $this->getJson('/api/reports?date=2026-12-07&branch_id='.$branch->id)
                ->assertOk()
                ->assertJsonPath('branches.0.forms.0.submission.shift', '2. Vardiya');

            $this->travelTo(Carbon::parse('2026-12-08 02:00:00', 'Europe/Istanbul'));
            $this->postJson($endpoint, ['shift' => '2. Vardiya', 'repeat' => true, 'answers' => ['answer' => 'sınır']])
                ->assertUnprocessable();

            $this->assertDatabaseCount('daily_submissions', 1);
        } finally {
            $this->travelBack();
        }
    }

    /** @return array{User, Branch, FormNode, array<int, array<string, mixed>>} */
    private function makeAssignedForm(): array
    {
        $user = User::factory()->create(['role' => 'branch_user']);
        $branch = Branch::create(['name' => 'HuQQabaz Ataşehir', 'timezone' => 'Europe/Istanbul']);
        $user->branches()->attach($branch->id);

        $form = FormNode::create([
            'type' => 'form',
            'title' => 'Dolap sıcaklık kontrolü',
            'fields' => [['id' => 'global_only', 'label' => 'Global alan', 'type' => 'text', 'required' => true]],
            'metadata' => ['category' => 'GENEL / GENERAL', 'frequency' => 'Günlük', 'shifts' => ['1. Vardiya']],
            'active' => true,
        ]);
        $customFields = [
            ['id' => 'device_number', 'label' => 'Termometre numarasını giriniz', 'type' => 'text', 'required' => true],
            ['id' => 'temperature', 'label' => 'Ölçülen sıcaklığı giriniz', 'type' => 'temperature', 'unit' => '°C', 'required' => true],
        ];
        $branch->forms()->attach($form->id, ['custom_fields' => json_encode($customFields)]);

        return [$user, $branch, $form, $customFields];
    }
}
