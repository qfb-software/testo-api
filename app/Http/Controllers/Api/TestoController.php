<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DailySubmission;
use App\Models\FormNode;
use App\Models\MeasurementMethod;
use App\Models\Product;
use App\Models\TrainingDocument;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TestoController extends Controller
{
    private function branchDateTime(?Carbon $dateTime, Branch $branch): ?string
    {
        return $dateTime?->copy()->setTimezone($branch->timezone)->toIso8601String();
    }

    public function login(Request $request)
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $user = User::where('email', $credentials['email'])->first();
        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'E-posta veya şifre hatalı.'], 422);
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['user' => $user->only('id', 'name', 'email', 'role')]);
    }

    public function mobileLogin(Request $request)
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'device_name' => ['required', 'string', 'max:120']]);
        $user = User::where('email', $credentials['email'])->first();
        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'E-posta veya şifre hatalı.'], 422);
        }

        return response()->json(['token' => $user->createToken($credentials['device_name'], ['tablet'], now()->addDays(30))->plainTextToken, 'user' => $user->only('id', 'name', 'email', 'role')]);
    }

    public function branches(Request $request)
    {
        $user = $request->user();
        $branches = $user->isAdmin() ? Branch::where('active', true) : $user->branches()->where('active', true);

        return $branches->orderBy('name')->get(['branches.id', 'name', 'country_code', 'branch_type', 'timezone', 'active', 'shift_schedule']);
    }

    public function adminBranches(Request $request)
    {
        $query = Branch::query();
        if (! $request->user()->isAdmin()) {
            $query->whereIn('id', $request->user()->branches()->select('branches.id'));
        }

        return $query->orderBy('name')->get(['id', 'name', 'country_code', 'branch_type', 'timezone', 'active', 'shift_schedule']);
    }

    public function createBranch(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'country_code' => ['nullable', 'string', 'size:2'], 'branch_type' => ['required', Rule::in(['domestic', 'international'])], 'timezone' => ['required', 'timezone']]);

        return Branch::create($data);
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'branch_type' => ['sometimes', Rule::in(['domestic', 'international'])],
            'timezone' => ['sometimes', 'required', 'timezone'],
            'active' => ['sometimes', 'boolean'],
            'shift_schedule' => ['nullable', 'array'],
            'shift_schedule.*.start' => ['required', 'date_format:H:i'],
            'shift_schedule.*.end' => ['required', 'date_format:H:i', 'different:shift_schedule.*.start'],
        ]);
        $branch->update($data);

        return $branch->refresh()->only(['id', 'name', 'country_code', 'branch_type', 'timezone', 'active', 'shift_schedule']);
    }

    public function deleteBranch(Request $request, Branch $branch)
    {
        $deleted = DB::transaction(function () use ($request, $branch): bool {
            $lockedBranch = Branch::whereKey($branch->id)->lockForUpdate()->firstOrFail();
            if (! $request->boolean('confirm_cascade')) {
                $hasRelatedRecords = $lockedBranch->forms()->exists()
                    || $lockedBranch->users()->exists()
                    || $lockedBranch->submissions()->exists()
                    || DB::table('missing_form_reminders')->where('branch_id', $lockedBranch->id)->exists();

                if ($hasRelatedRecords) {
                    return false;
                }
            }

            $lockedBranch->delete();

            return true;
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'Bu şubede form ataması, kullanıcı veya geçmiş kayıt var. Verileri korumak için şubeyi silmek yerine pasife alın.',
            ], 409);
        }

        return response()->noContent();
    }

    public function nodes(Request $request)
    {
        $nodes = FormNode::orderBy('parent_id')->orderBy('position')->get();
        if ($request->user()->isBranchAdmin()) {
            $assignedIds = DB::table('branch_forms')->whereIn('branch_id', $request->user()->branches()->select('branches.id'))
                ->pluck('form_node_id')->map(fn ($id): int => (int) $id)->all();
            $nodes = $nodes->filter(fn (FormNode $node): bool => empty($node->metadata['branch_scoped']) || in_array($node->id, $assignedIds, true))->values();
        }

        return $nodes;
    }

    public function products()
    {
        return Product::orderBy('category')->orderBy('name')->get();
    }

    public function createProduct(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160', 'unique:products,name'], 'category' => ['nullable', 'string', 'max:120'], 'active' => ['sometimes', 'boolean']]);

        return Product::create($data)->refresh();
    }

    public function updateProduct(Request $request, Product $product)
    {
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:160', Rule::unique('products', 'name')->ignore($product->id)], 'category' => ['sometimes', 'nullable', 'string', 'max:120'], 'active' => ['sometimes', 'boolean']]);
        $product->update($data);

        return $product->refresh();
    }

    public function deleteProduct(Product $product)
    {
        $product->delete();

        return response()->noContent();
    }

    public function measurementMethods()
    {
        return MeasurementMethod::orderBy('name')->get();
    }

    public function createMeasurementMethod(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160', 'unique:measurement_methods,name'], 'active' => ['sometimes', 'boolean']]);

        return MeasurementMethod::create($data)->refresh();
    }

    public function updateMeasurementMethod(Request $request, MeasurementMethod $measurementMethod)
    {
        $data = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:160', Rule::unique('measurement_methods', 'name')->ignore($measurementMethod->id)], 'active' => ['sometimes', 'boolean']]);
        $measurementMethod->update($data);

        return $measurementMethod->refresh();
    }

    public function createNode(Request $request)
    {
        $data = $request->validate([
            'parent_id' => ['nullable', 'exists:form_nodes,id'],
            'type' => ['required', Rule::in(['folder', 'form'])],
            'title' => ['required', 'string', 'max:160'],
            'fields' => ['nullable', 'array'],
            'metadata' => ['nullable', 'array'],
            'position' => ['integer', 'min:0'],
        ]);
        if (! empty($data['parent_id']) && FormNode::whereKey($data['parent_id'])->value('type') !== 'folder') {
            return response()->json(['message' => 'İçerik yalnızca bir klasörün altına eklenebilir.'], 422);
        }
        if (($data['type'] ?? null) === 'form') {
            $data['fields'] = $this->validateFields($data['fields'] ?? []);
        } else {
            $data['fields'] = null;
        }
        if ($data['type'] === 'form') {
            $data['metadata'] = $this->validateFormMetadata($data['metadata'] ?? []);
        }

        return FormNode::create($data);
    }

    public function deleteNode(FormNode $node)
    {
        if ($node->type === 'folder') {
            DB::transaction(function () use ($node) {
                $node->children()->update(['parent_id' => $node->parent_id]);
                $node->delete();
            });

            return response()->noContent();
        }
        DB::transaction(function () use ($node) {
            // Preserve historical submissions while removing the form. Reports
            // keep their answers and show the deleted form title as a fallback.
            DailySubmission::where('form_node_id', $node->id)->update(['form_node_id' => null]);
            DB::table('branch_forms')->where('form_node_id', $node->id)->delete();
            $node->delete();
        });

        return response()->noContent();
    }

    public function updateFormMode(Request $request, FormNode $node)
    {
        abort_unless($node->type === 'form', 404);
        abort_if(($node->metadata['version_status'] ?? null) === 'archived', 409, 'Arşivlenmiş form değiştirilemez.');
        $data = $request->validate(['form_mode' => ['required', Rule::in(['required', 'optional'])]]);
        $metadata = $node->metadata ?? [];
        $metadata['form_mode'] = $data['form_mode'];
        $node->update(['metadata' => $metadata]);

        return response()->json(['form_mode' => $metadata['form_mode']]);
    }

    public function updateNode(Request $request, FormNode $node)
    {
        $data = $request->validate(['title' => ['sometimes', 'required', 'string', 'max:160'], 'parent_id' => ['sometimes', 'nullable', 'exists:form_nodes,id'], 'fields' => ['sometimes', 'array'], 'metadata' => ['sometimes', 'array'], 'active' => ['sometimes', 'boolean']]);
        if ($node->type === 'form' && ($data['metadata']['version_status'] ?? null) === 'approved' && ($node->metadata['version_status'] ?? null) !== 'approved') {
            $effectiveMetadata = $data['metadata'];
            $isBranchScoped = ! empty($node->metadata['branch_scoped']);
            $fields = $node->fields ?? [];
            if ($isBranchScoped) {
                $override = DB::table('branch_forms')->where('form_node_id', $node->id)->whereNotNull('custom_fields')->value('custom_fields');
                $fields = is_string($override) ? (json_decode($override, true) ?: []) : $fields;
            }
            $metadataIncomplete = empty($effectiveMetadata['valid_from'])
                || empty($fields)
                || (! $isBranchScoped && (empty($effectiveMetadata['category']) || empty($effectiveMetadata['frequency'])));
            if ($metadataIncomplete) {
                return response()->json(['message' => 'Yayın öncesinde başlangıç tarihi, kategori, sıklık ve en az bir doğrulanmış alan tanımlayın.'], 422);
            }
        }
        if (array_key_exists('parent_id', $data)) {
            if ($data['parent_id'] && FormNode::whereKey($data['parent_id'])->value('type') !== 'folder') {
                return response()->json(['message' => 'İçerik yalnızca bir klasörün altına taşınabilir.'], 422);
            }
            $parentId = $data['parent_id'];
            while ($parentId) {
                if ((int) $parentId === $node->id) {
                    return response()->json(['message' => 'Bir klasör kendi alt öğesine taşınamaz.'], 422);
                }
                $parentId = FormNode::whereKey($parentId)->value('parent_id');
            }
        }
        if ($node->type === 'form' && array_key_exists('fields', $data)) {
            $data['fields'] = $this->validateFields($data['fields']);
        }
        if ($node->type === 'form' && array_key_exists('metadata', $data)) {
            $data['metadata'] = $this->validateFormMetadata($data['metadata']);
        }
        $node->update($data);

        return $node->refresh();
    }

    public function copyFolder(FormNode $node)
    {
        abort_unless($node->type === 'folder', 422, 'Bir klasör seçin.');
        $copy = DB::transaction(function () use ($node) {
            $duplicate = function (FormNode $source, ?int $parentId, bool $root = false) use (&$duplicate): FormNode {
                $metadata = $source->metadata ?? [];
                if ($source->type === 'form') {
                    $metadata['version_status'] = 'draft';
                } else {
                    unset($metadata['version_status']);
                }
                $created = FormNode::create([
                    'parent_id' => $parentId, 'type' => $source->type,
                    'title' => $root ? mb_substr($source->title.' (Kopya)', 0, 160) : $source->title,
                    'fields' => $source->fields, 'metadata' => $metadata,
                    'position' => $source->position, 'active' => false,
                ]);
                foreach ($source->children as $child) {
                    $duplicate($child, $created->id);
                }

                return $created;
            };

            return $duplicate($node, $node->parent_id, true);
        });

        return response()->json($copy, 201);
    }

    public function createDraftVersion(FormNode $node)
    {
        $sourceFolder = $node->type === 'folder' ? $node : $node->parent;
        abort_unless($sourceFolder && $sourceFolder->type === 'folder', 422, 'Bir el kitabı sürümü seçin.');
        $versionName = $sourceFolder->title;
        $baseTitle = $versionName.' · Taslak';
        $title = $baseTitle;
        $copy = 2;
        while (FormNode::where('parent_id', $sourceFolder->parent_id)->where('type', 'folder')->where('title', $title)->exists()) {
            $title = $baseTitle.' '.$copy++;
        }

        $draft = DB::transaction(function () use ($sourceFolder, $title): FormNode {
            $folder = FormNode::create(['parent_id' => $sourceFolder->parent_id, 'type' => 'folder', 'title' => $title, 'position' => ((int) FormNode::where('parent_id', $sourceFolder->parent_id)->max('position')) + 1]);
            foreach ($sourceFolder->children()->where('type', 'form')->get() as $form) {
                $metadata = $form->metadata ?? [];
                $metadata['version'] = $title;
                $metadata['version_status'] = 'draft';
                $metadata['valid_from'] = null;
                FormNode::create(['parent_id' => $folder->id, 'type' => 'form', 'title' => $form->title, 'fields' => $form->fields ?? [], 'metadata' => $metadata, 'position' => $form->position, 'active' => false]);
            }

            return $folder->load('children');
        });

        return response()->json($draft, 201);
    }

    public function reorderNodes(Request $request)
    {
        $data = $request->validate(['items' => ['required', 'array'], 'items.*.id' => ['required', 'integer', 'exists:form_nodes,id'], 'items.*.parent_id' => ['nullable', 'integer'], 'items.*.position' => ['required', 'integer', 'min:0']]);
        DB::transaction(function () use ($data): void {
            foreach ($data['items'] as $item) {
                FormNode::whereKey($item['id'])->update(['parent_id' => $item['parent_id'], 'position' => $item['position']]);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function assignForms(Request $request, Branch $branch)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $data = $request->validate(['form_ids' => ['present', 'array'], 'form_ids.*' => ['integer', 'exists:form_nodes,id']]);
        $forms = FormNode::whereIn('id', $data['form_ids'])->where('type', 'form')->pluck('id')->all();
        if (count($forms) !== count($data['form_ids']) || count($forms) !== count(array_unique($data['form_ids']))) {
            return response()->json(['message' => 'Yalnızca farklı form öğeleri şubeye atanabilir.'], 422);
        }
        $branchScopedIds = FormNode::whereIn('id', $forms)->get(['id', 'metadata'])
            ->filter(fn (FormNode $form): bool => ! empty($form->metadata['branch_scoped']))
            ->pluck('id');
        $alreadyAssignedBranchScopedIds = $branch->forms()->whereIn('form_nodes.id', $branchScopedIds)->pluck('form_nodes.id');
        if ($branchScopedIds->diff($alreadyAssignedBranchScopedIds)->isNotEmpty()) {
            return response()->json(['message' => 'Başka bir şubeye özel formlar atanamaz.'], 422);
        }
        $sync = collect($forms)->values()->mapWithKeys(fn ($id, $position) => [$id => ['position' => $position]])->all();
        DB::transaction(function () use ($branch, $sync): void {
            $branch->forms()->sync($sync);
            $assignedForms = $branch->forms()->with('parent')->where('form_nodes.type', 'form')->get();
            foreach ($assignedForms as $form) {
                $category = $this->effectiveCategory($form);
                $categoryExists = DB::table('branch_form_categories')
                    ->where('branch_id', $branch->id)
                    ->where('normalized_name', mb_strtolower($category))
                    ->exists();
                if (! $categoryExists) {
                    $this->ensureBranchCategory($branch, $category);
                }
            }
        });

        return response()->json(['ok' => true]);
    }

    public function branchAssignments(Request $request, Branch $branch)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $forms = $branch->forms()->where('form_nodes.type', 'form')->orderBy('branch_forms.position')->get();

        return response()->json([
            'form_ids' => $forms->pluck('id'),
            'folder_translations' => $branch->translations['EN']['folders'] ?? [],
            'categories' => DB::table('branch_form_categories')->where('branch_id', $branch->id)->orderBy('name')->get(['id', 'name', 'active']),
            'overrides' => $forms->mapWithKeys(fn (FormNode $form) => [$form->id => [
                'title' => $form->pivot->custom_title ?: $form->title,
                'fields' => $form->pivot->custom_fields ? json_decode($form->pivot->custom_fields, true) : $form->fields,
                'translations' => $form->pivot->translations ? json_decode($form->pivot->translations, true) : [],
                'position' => $form->pivot->position,
                'shifts' => $form->pivot->shifts ? json_decode($form->pivot->shifts, true) : ($form->metadata['shifts'] ?? []),
                'category' => $this->effectiveCategory($form),
            ]]),
        ]);
    }

    public function updateBranchFolderTranslation(Request $request, Branch $branch)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($branch->branch_type === 'international', 422);
        $data = $request->validate([
            'folder_id' => ['required', 'integer', Rule::exists('form_nodes', 'id')->where('type', 'folder')],
            'translation' => ['present', 'string', 'max:160'],
        ]);
        $translations = $branch->translations ?? [];
        $translations['EN']['folders'][(string) $data['folder_id']] = trim($data['translation']);
        $branch->update(['translations' => $translations]);

        return response()->json(['ok' => true]);
    }

    public function translateBranchFolder(Request $request, Branch $branch, FormNode $folder)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($branch->branch_type === 'international', 422);
        abort_unless($folder->type === 'folder', 404);
        try {
            $response = Http::timeout(10)->get('https://api.mymemory.translated.net/get', [
                'q' => $folder->title,
                'langpair' => 'tr|en',
                'mt' => 1,
            ]);
        } catch (ConnectionException $exception) {
            report($exception);

            return response()->json(['message' => 'Ücretsiz çeviri servisine bağlanılamadı. Biraz sonra tekrar deneyin.'], 502);
        }

        if ($response->failed() || (int) $response->json('responseStatus') !== 200) {
            $quotaFinished = (bool) $response->json('quotaFinished', false);

            return response()->json(['message' => $quotaFinished
                ? 'Ücretsiz çeviri servisinin günlük kotası doldu. Yarın tekrar deneyin.'
                : 'Ücretsiz çeviri servisi klasör adını çeviremedi. Biraz sonra tekrar deneyin.'], 502);
        }

        $translation = html_entity_decode((string) $response->json('responseData.translatedText', ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($translation) === '') {
            return response()->json(['message' => 'Çeviri servisi boş yanıt verdi.'], 502);
        }

        $translations = $branch->translations ?? [];
        $translations['EN']['folders'][(string) $folder->id] = $translation;
        $branch->update(['translations' => $translations]);

        return response()->json(['id' => $folder->id, 'translation' => $translation]);
    }

    public function copyBranchForms(Request $request, Branch $branch)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $data = $request->validate(['target_branch_id' => ['required', 'integer', 'exists:branches,id']]);
        $target = Branch::findOrFail($data['target_branch_id']);
        $this->authorizeBranchManagement($request->user(), $target);
        if ($target->id === $branch->id) {
            return response()->json(['message' => 'Hedef olarak farklı bir şube seçin.'], 422);
        }

        $result = DB::transaction(function () use ($branch, $target): array {
            $sourceForms = $branch->forms()->where('form_nodes.type', 'form')->orderBy('branch_forms.position')->get();
            if ($sourceForms->isEmpty()) {
                abort(422, 'Kaynak şubede kopyalanacak form bulunamadı.');
            }

            $targetForms = $target->forms()->where('form_nodes.type', 'form')->get();
            $existingCopies = $targetForms->mapWithKeys(function (FormNode $form): array {
                $metadata = $form->metadata ?? [];

                return isset($metadata['copied_from_branch_id'], $metadata['copied_from_form_node_id'])
                    ? [$metadata['copied_from_branch_id'].':'.$metadata['copied_from_form_node_id'] => true]
                    : [];
            });
            $nextPosition = (int) $target->forms()->max('branch_forms.position') + 1;
            $copied = 0;
            $skipped = 0;

            foreach ($sourceForms as $sourceForm) {
                $copyKey = $branch->id.':'.$sourceForm->id;
                if ($existingCopies->has($copyKey)) {
                    $skipped++;

                    continue;
                }

                $category = $this->effectiveCategory($sourceForm);
                $this->ensureBranchCategory($target, $category);
                $fields = $this->assignedFields($sourceForm);
                $metadata = $sourceForm->metadata ?? [];
                $metadata['branch_scoped'] = true;
                $metadata['category'] = $category;
                $metadata['copied_from_branch_id'] = $branch->id;
                $metadata['copied_from_form_node_id'] = $sourceForm->id;
                unset($metadata['shifts']);

                $copy = FormNode::create([
                    'parent_id' => null,
                    'type' => 'form',
                    'title' => $sourceForm->pivot->custom_title ?: $sourceForm->title,
                    'fields' => $fields,
                    'metadata' => $metadata,
                    'position' => $nextPosition,
                    'active' => $sourceForm->active,
                ]);

                $target->forms()->attach($copy->id, [
                    'position' => $nextPosition++,
                    'custom_title' => $copy->title,
                    'custom_fields' => json_encode($fields, JSON_UNESCAPED_UNICODE),
                    'shifts' => json_encode($this->assignedShifts($sourceForm)),
                    'category' => $category,
                ]);
                $copied++;
            }

            return compact('copied', 'skipped');
        });

        return response()->json($result);
    }

    public function copyBranchForm(Request $request, Branch $branch, FormNode $form)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $data = $request->validate(['target_branch_id' => ['required', 'integer', 'exists:branches,id']]);
        abort_unless($form->type === 'form', 404);
        $sourceForm = $branch->forms()->whereKey($form->id)->firstOrFail();
        $target = Branch::findOrFail($data['target_branch_id']);
        $this->authorizeBranchManagement($request->user(), $target);

        $copy = DB::transaction(function () use ($branch, $sourceForm, $target): FormNode {
            $category = $this->effectiveCategory($sourceForm);
            $this->ensureBranchCategory($target, $category);
            $fields = $this->assignedFields($sourceForm);
            $metadata = $sourceForm->metadata ?? [];
            $metadata['branch_scoped'] = true;
            $metadata['category'] = $category;
            $metadata['copied_from_branch_id'] = $branch->id;
            $metadata['copied_from_form_node_id'] = $sourceForm->id;
            unset($metadata['shifts']);
            $position = (int) $target->forms()->max('branch_forms.position') + 1;

            $copy = FormNode::create([
                'parent_id' => null,
                'type' => 'form',
                'title' => $sourceForm->pivot->custom_title ?: $sourceForm->title,
                'fields' => $fields,
                'metadata' => $metadata,
                'position' => $position,
                'active' => $sourceForm->active,
            ]);
            $target->forms()->attach($copy->id, [
                'position' => $position,
                'custom_title' => $copy->title,
                'custom_fields' => json_encode($fields, JSON_UNESCAPED_UNICODE),
                'shifts' => json_encode($this->assignedShifts($sourceForm)),
                'category' => $category,
            ]);

            return $copy;
        });

        return response()->json($copy, 201);
    }

    public function createBranchForm(Request $request, Branch $branch)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'source_form_id' => ['nullable', 'integer', 'exists:form_nodes,id'],
            'parent_id' => ['nullable', 'integer', 'exists:form_nodes,id'],
            'new_category' => ['nullable', 'string', 'max:160'],
            'form_mode' => ['required', Rule::in(['required', 'optional'])],
            'shifts' => ['required', 'array', 'min:1', 'max:2'],
            'shifts.*' => ['required', 'distinct', Rule::in(['1. Vardiya', '2. Vardiya'])],
        ]);

        $sourceForm = ! empty($data['source_form_id']) ? FormNode::findOrFail($data['source_form_id']) : null;
        if ($sourceForm && $sourceForm->type !== 'form') {
            return response()->json(['message' => 'Başlangıç şablonu olarak bir form seçin.'], 422);
        }
        if ($sourceForm && ! empty($sourceForm->metadata['branch_scoped']) && ! $branch->forms()->whereKey($sourceForm->id)->exists()) {
            abort(404);
        }
        if (! $sourceForm && empty(trim($data['title'] ?? ''))) {
            return response()->json(['message' => 'Yeni forma bir ad verin.'], 422);
        }
        if ($sourceForm && (! empty($data['parent_id']) || ! empty(trim($data['new_category'] ?? '')))) {
            return response()->json(['message' => 'Şablon seçildiğinde kategori ve sorular şablondan alınır.'], 422);
        }

        if (! empty($data['parent_id']) && ! empty(trim($data['new_category'] ?? ''))) {
            return response()->json(['message' => 'Mevcut klasörü seçin veya yeni kategori adı girin; ikisini birlikte kullanmayın.'], 422);
        }
        if (! empty($data['parent_id']) && FormNode::whereKey($data['parent_id'])->value('type') !== 'folder') {
            return response()->json(['message' => 'Form yalnızca bir klasörün içine eklenebilir.'], 422);
        }

        $form = DB::transaction(function () use ($branch, $data, $sourceForm) {
            $parentId = $sourceForm?->parent_id ?? ($data['parent_id'] ?? null);
            $newCategory = trim($data['new_category'] ?? '');
            $metadata = $sourceForm?->metadata ?? [];
            if (! $sourceForm && $newCategory !== '') {
                // Categories are branch-local labels; don't pollute the shared form library tree.
                $metadata['category'] = $newCategory;
            }
            $metadata['form_mode'] = $data['form_mode'];
            $metadata['version_status'] = 'draft';
            $metadata['branch_scoped'] = true;
            $categoryFolder = $parentId ? FormNode::find($parentId) : null;
            $metadata['category'] = $metadata['category'] ?? $categoryFolder?->title ?? 'Genel';
            $this->ensureBranchCategory($branch, $newCategory !== '' ? $newCategory : $metadata['category']);
            $metadata['frequency'] = $metadata['frequency'] ?? 'Günlük';
            unset($metadata['shifts']);
            $fields = $sourceForm?->fields ?? [];
            $title = trim($data['title'] ?? '') ?: ($sourceForm?->title ?? '');
            $form = FormNode::create([
                'parent_id' => $parentId,
                'type' => 'form',
                'title' => $title,
                'fields' => $fields,
                'metadata' => $metadata,
                'position' => (int) FormNode::where('parent_id', $parentId)->max('position') + 1,
                'active' => true,
            ]);

            $branch->forms()->attach($form->id, [
                'position' => (int) $branch->forms()->max('branch_forms.position') + 1,
                'custom_title' => $form->title,
                'custom_fields' => json_encode($fields, JSON_UNESCAPED_UNICODE),
                'shifts' => json_encode($data['shifts']),
                'category' => $metadata['category'],
            ]);

            return $form;
        });

        return response()->json($form, 201);
    }

    public function updateAssignedShifts(Request $request, Branch $branch, FormNode $form)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($form->type === 'form' && $branch->forms()->whereKey($form->id)->exists(), 404);
        $data = $request->validate(['shifts' => ['required', 'array', 'min:1', 'max:2'], 'shifts.*' => ['distinct', Rule::in(['1. Vardiya', '2. Vardiya'])]]);
        $branch->forms()->updateExistingPivot($form->id, ['shifts' => json_encode($data['shifts'])]);

        return response()->json(['shifts' => $data['shifts']]);
    }

    public function updateAssignedCategory(Request $request, Branch $branch, FormNode $form)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($form->type === 'form' && $branch->forms()->whereKey($form->id)->exists(), 404);
        $data = $request->validate(['category' => ['required', 'string', 'max:160']]);
        $category = trim($data['category']);
        abort_if($category === '', 422, 'Kategori adı boş bırakılamaz.');
        $this->ensureBranchCategory($branch, $category);
        $branch->forms()->updateExistingPivot($form->id, ['category' => $category]);

        return response()->json(['category' => $category]);
    }

    public function updateBranchCategory(Request $request, Branch $branch, int $category)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $categoryQuery = DB::table('branch_form_categories')->where('branch_id', $branch->id)->where('id', $category);
        abort_unless($categoryQuery->exists(), 404);
        $categoryQuery->update([
            'active' => $data['active'],
            'updated_at' => now(),
        ]);

        return response()->json(['ok' => true, 'active' => $data['active']]);
    }

    public function deleteBranchCategory(Request $request, Branch $branch, int $category)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        DB::transaction(function () use ($branch, $category): void {
            $categoryRow = DB::table('branch_form_categories')->where('branch_id', $branch->id)->where('id', $category)->lockForUpdate()->first();
            abort_unless($categoryRow !== null, 404);
            abort_if(! $categoryRow->active, 422, 'Pasif kategoriyi silmeden önce aktifleştirin.');
            $forms = $branch->forms()->with('parent')->where('form_nodes.type', 'form')->get();
            $affectedIds = $forms->filter(fn (FormNode $form): bool => mb_strtolower($this->effectiveCategory($form)) === $categoryRow->normalized_name)->pluck('id');

            if ($affectedIds->isNotEmpty()) {
                DB::table('branch_forms')->where('branch_id', $branch->id)->whereIn('form_node_id', $affectedIds)->update(['category' => '']);
            }

            DB::table('branch_form_categories')->where('id', $categoryRow->id)->delete();
        });

        return response()->json(['ok' => true]);
    }

    private function assignedShifts(FormNode $form): array
    {
        return $form->pivot?->shifts !== null ? (json_decode($form->pivot->shifts, true) ?: []) : ($form->metadata['shifts'] ?? []);
    }

    public function updateBranchForm(Request $request, Branch $branch, FormNode $form)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($form->type === 'form' && $branch->forms()->whereKey($form->id)->exists(), 404);
        $data = $request->validate(['title' => ['required', 'string', 'max:160'], 'fields' => ['present', 'array'], 'translations' => ['sometimes', 'nullable', 'array']]);
        $data['fields'] = $this->validateFields($data['fields']);
        $pivotData = ['custom_title' => $data['title'], 'custom_fields' => json_encode($data['fields'], JSON_UNESCAPED_UNICODE)];
        if (array_key_exists('translations', $data)) {
            $pivotData['translations'] = json_encode($data['translations'], JSON_UNESCAPED_UNICODE);
        }
        $branch->forms()->updateExistingPivot($form->id, $pivotData);

        return response()->json(['ok' => true]);
    }

    public function translateBranchForm(Request $request, Branch $branch, FormNode $form)
    {
        $this->authorizeBranchManagement($request->user(), $branch);
        abort_unless($form->type === 'form' && $branch->forms()->whereKey($form->id)->exists(), 404);
        abort_unless($branch->branch_type === 'international', 422);
        $pivot = DB::table('branch_forms')->where('branch_id', $branch->id)->where('form_node_id', $form->id)->first();
        $fields = $pivot?->custom_fields ? json_decode($pivot->custom_fields, true) : ($form->fields ?? []);
        $title = $pivot?->custom_title ?: $form->title;
        $textPaths = [['title']];
        $texts = [$title];
        foreach ($fields as $index => $field) {
            foreach (['label', 'help_text', 'corrective_action'] as $key) {
                if (! empty($field[$key])) {
                    $textPaths[] = ['fields', $index, $key];
                    $texts[] = $field[$key];
                }
            }
            if (($field['type'] ?? null) === 'select') {
                foreach (($field['options'] ?? []) as $optionIndex => $option) {
                    if (is_string($option) && $option !== '') {
                        $textPaths[] = ['fields', $index, 'options', $optionIndex];
                        $texts[] = $option;
                    }
                }
            }
            foreach (['measurement_methods'] as $key) {
                foreach (($field[$key] ?? []) as $optionIndex => $option) {
                    if (is_string($option) && $option !== '') {
                        $textPaths[] = ['fields', $index, $key, $optionIndex];
                        $texts[] = $option;
                    }
                }
            }
        }

        $requests = [];
        $translationGroups = [];
        foreach ($texts as $textIndex => $text) {
            $translationGroups[$textIndex] = [];
            foreach ($this->splitMyMemoryText($text) as $piece) {
                $translationGroups[$textIndex][] = count($requests);
                $requests[] = $piece;
            }
        }

        $translatedPieces = [];
        foreach (array_chunk($requests, 5, true) as $requestBatch) {
            $responses = Http::pool(fn (Pool $pool) => collect($requestBatch)->map(fn (string $piece, int $index) => $pool->as((string) $index)->timeout(10)->get('https://api.mymemory.translated.net/get', [
                'q' => $piece,
                'langpair' => 'tr|en',
                'mt' => 1,
            ]))->all());

            foreach ($requestBatch as $index => $piece) {
                $response = $responses[(string) $index] ?? null;
                if ($response instanceof \Throwable) {
                    report($response);

                    return response()->json(['message' => 'Ücretsiz çeviri servisine bağlanılamadı. Biraz sonra tekrar deneyin.'], 502);
                }
                if (! $response || $response->failed() || (int) $response->json('responseStatus') !== 200) {
                    $quotaFinished = (bool) ($response?->json('quotaFinished') ?? false);

                    return response()->json(['message' => $quotaFinished
                        ? 'Ücretsiz çeviri servisinin günlük kotası doldu. Yarın tekrar deneyin.'
                        : 'Ücretsiz çeviri servisi bu metni çeviremedi. Hedef dili kontrol edin.'], 502);
                }
                $translatedPieces[$index] = html_entity_decode((string) $response->json('responseData.translatedText', ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        $translated = [];
        foreach ($translationGroups as $textIndex => $indices) {
            $translated[$textIndex] = implode(' ', array_map(fn (int $index) => $translatedPieces[$index] ?? '', $indices));
        }

        $result = ['title' => $title, 'fields' => $fields];
        foreach ($textPaths as $index => $path) {
            $value = $translated[$index] ?? null;
            if ($value === null) {
                continue;
            }
            if ($path[0] === 'title') {
                $result['title'] = $value;
            } else {
                if (count($path) === 3) {
                    $result['fields'][$path[1]][$path[2]] = $value;
                } else {
                    $result['fields'][$path[1]][$path[2]][$path[3]] = $value;
                }
            }
        }
        $translations = json_decode($pivot->translations ?? '[]', true) ?: [];
        $translations['EN'] = ['title' => $result['title'], 'fields' => $result['fields']];
        DB::table('branch_forms')->where('branch_id', $branch->id)->where('form_node_id', $form->id)->update(['translations' => json_encode($translations, JSON_UNESCAPED_UNICODE)]);

        return response()->json($translations['EN']);
    }

    /** @return array<int, string> */
    private function splitMyMemoryText(string $text): array
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pieces = [];
        $current = '';
        foreach ($words as $word) {
            if (strlen($word) > 450) {
                return [$text];
            }
            $candidate = $current === '' ? $word : $current.' '.$word;
            if (strlen($candidate) > 450) {
                $pieces[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces ?: [$text];
    }

    public function tabletForms(Request $request, Branch $branch)
    {
        abort_unless($branch->active, 404);
        abort_unless($this->canAccessBranch($request->user(), $branch), 403);
        $today = $branch->businessDate();
        $inactiveCategories = DB::table('branch_form_categories')->where('branch_id', $branch->id)->where('active', false)
            ->pluck('normalized_name')->map(fn (string $name): string => mb_strtolower($name))->all();
        $forms = $branch->forms()->with('parent')->where('type', 'form')->where('form_nodes.active', true)->orderBy('branch_forms.position')->get()
            ->filter(fn (FormNode $form) => $this->isPublishedForDate($form, $today)
                && ! in_array(mb_strtolower($this->effectiveCategory($form)), $inactiveCategories, true));
        $folderTranslations = $branch->translations['EN']['folders'] ?? [];
        $translatedFolderIdsByTitle = FormNode::query()
            ->where('type', 'folder')
            ->whereIn('id', array_keys($folderTranslations))
            ->get(['id', 'title'])
            ->mapWithKeys(fn (FormNode $folder) => [mb_strtolower(trim($folder->title)) => $folder->id]);
        $submitted = DailySubmission::with('user:id,name')->where('branch_id', $branch->id)->whereDate('submission_date', $today)->orderBy('submitted_at')->orderBy('id')->get(['id', 'form_node_id', 'user_id', 'shift', 'answers', 'notes', 'submitted_at', 'submission_date'])->groupBy('form_node_id');
        $products = Product::where('active', true)->orderBy('category')->orderBy('name')->pluck('name')->values()->all();

        $measurementMethods = MeasurementMethod::where('active', true)->pluck('name', 'id');

        return response()->json(['branch' => $branch->only('id', 'name', 'timezone', 'branch_type'), 'date' => $today, 'forms' => $forms->map(function (FormNode $form) use ($branch, $submitted, $products, $measurementMethods, $folderTranslations, $translatedFolderIdsByTitle) {
            $entries = $submitted->get($form->id) ?? collect();
            $fields = collect($this->assignedFields($form))->map(function ($field) use ($products, $measurementMethods) {
                if (($field['type'] ?? null) === 'product') {
                    $field['options'] = $products;
                }
                $methods = collect($field['measurement_method_ids'] ?? [])->map(fn ($id) => $measurementMethods[$id] ?? null)->filter()->values()->all();
                if ($methods) {
                    $field['measurement_methods'] = $methods;
                }

                return $field;
            })->values();
            $shifts = $this->assignedShifts($form);
            $endFieldIds = $fields->filter(fn (array $field) => ($field['type'] ?? null) === 'end')->pluck('id');
            // Keep every unfinished thawing record visible after midnight.
            if ($endFieldIds->isNotEmpty()) {
                $openCarryEntries = DailySubmission::with('user:id,name')
                    ->where('branch_id', $branch->id)
                    ->where('form_node_id', $form->id)
                    ->whereIn('shift', ['1. Vardiya', '2. Vardiya'])
                    ->get(['id', 'form_node_id', 'user_id', 'shift', 'answers', 'notes', 'submitted_at', 'submission_date'])
                    ->filter(fn (DailySubmission $entry) => $endFieldIds->contains(function ($fieldId) use ($entry): bool {
                        $value = $entry->answers[$fieldId] ?? null;

                        return $value === null || trim((string) $value) === '';
                    }));
                foreach ($openCarryEntries as $carryEntry) {
                    if (! $entries->contains(fn (DailySubmission $entry) => $entry->id === $carryEntry->id)) {
                        $entries->push($carryEntry);
                    }
                }
            }
            $carryStarted = $endFieldIds->isNotEmpty() && $entries->contains(fn (DailySubmission $entry) => in_array($entry->shift, ['1. Vardiya', '2. Vardiya'], true));
            if ($carryStarted) {
                $shifts = array_values(array_unique([...$shifts, '1. Vardiya', '2. Vardiya']));
            }
            $hasOpenCarry = $entries->contains(fn (DailySubmission $entry) => $endFieldIds->isNotEmpty() && $endFieldIds->contains(function ($fieldId) use ($entry): bool {
                $value = $entry->answers[$fieldId] ?? null;

                return $value === null || trim((string) $value) === '';
            }));
            $carryCompleted = $carryStarted && ! $hasOpenCarry && $entries->contains(function (DailySubmission $entry) use ($endFieldIds): bool {
                if (! in_array($entry->shift, ['1. Vardiya', '2. Vardiya'], true)) {
                    return false;
                }

                return $endFieldIds->every(function ($fieldId) use ($entry): bool {
                    $value = $entry->answers[$fieldId] ?? null;

                    return $value !== null && trim((string) $value) !== '';
                });
            });
            $completedShifts = $entries->pluck('shift')->filter()->unique()->values()->all();
            if ($carryCompleted) {
                $completedShifts = array_values(array_unique([...$completedShifts, '1. Vardiya', '2. Vardiya']));
            }

            // The branch assignment owns the effective tablet category. Older
            // forms can still carry a stale tablet_group in their metadata.
            $category = $this->effectiveCategory($form);
            $translations = $form->pivot->translations ? json_decode($form->pivot->translations, true) : [];
            $translation = $branch->branch_type === 'international' ? ($translations['EN'] ?? null) : null;
            $folderTranslation = $branch->branch_type === 'international' && $form->parent
                ? ($folderTranslations[(string) $form->parent->id] ?? null)
                : null;
            $categoryFolderId = $category === $form->parent?->title
                ? $form->parent?->id
                : $translatedFolderIdsByTitle->get(mb_strtolower(trim($category)));
            $categoryTranslation = $branch->branch_type === 'international' && $categoryFolderId !== null
                ? ($folderTranslations[(string) $categoryFolderId] ?? null)
                : null;

            return $form->only('id', 'parent_id', 'position') + [
                'title' => $form->pivot->custom_title ?: $form->title,
                'category' => $category,
                'fields' => $fields,
                'translations' => is_array($translation) ? ['EN' => $translation] : [],
                'folder_translation' => $folderTranslation,
                'category_translation' => $categoryTranslation,
                'metadata' => array_merge($form->metadata ?? [], [
                    'shifts' => $shifts,
                    'category' => $category,
                ]),
                'folder' => $form->parent?->title,
                'completed' => $entries->isNotEmpty(),
                'completed_shifts' => $completedShifts,
                'submissions' => $entries->map(fn (DailySubmission $entry) => [
                    'id' => $entry->id,
                    'shift' => $entry->shift ?: 'Belirtilmemiş',
                    'user' => $entry->user?->name,
                    'answers' => $entry->answers ?? [],
                    'notes' => $entry->notes ?? [],
                    'submitted_at' => $this->branchDateTime($entry->submitted_at, $branch),
                ])->values(),
                // Keep latest per shift for clients that still use the legacy map.
                'submissions_by_shift' => $entries->sortBy('submitted_at')->mapWithKeys(fn (DailySubmission $entry) => [$entry->shift ?: 'Belirtilmemiş' => ['answers' => $entry->answers ?? [], 'notes' => $entry->notes ?? [], 'submitted_at' => $this->branchDateTime($entry->submitted_at, $branch)]]),
                'submission_count_by_shift' => $entries->groupBy(fn (DailySubmission $entry) => $entry->shift ?: 'Belirtilmemiş')->map->count(),
            ];
        })]);
    }

    public function submit(Request $request, Branch $branch, FormNode $form)
    {
        abort_unless($branch->active, 404);
        abort_unless($this->canAccessBranch($request->user(), $branch), 403);
        $today = $branch->businessDate();
        abort_unless($form->type === 'form' && $form->active && $this->isPublishedForDate($form, $today), 404);
        $assignment = $branch->forms()->whereKey($form->id)->first();
        abort_unless($assignment !== null, 404);
        abort_unless($this->isCategoryActive($branch, $this->effectiveCategory($assignment)), 404);
        $data = $request->validate(['answers' => ['required', 'array'], 'shift' => ['nullable', 'string', 'max:80'], 'repeat' => ['sometimes', 'boolean'], 'carry_submission_id' => ['nullable', 'integer'], 'notes' => ['sometimes', 'array'], 'notes.*' => ['nullable', 'string', 'max:2000'], 'measurement_methods' => ['sometimes', 'array'], 'measurement_methods.*' => ['nullable', 'string', 'max:160']]);
        $shift = $data['shift'] ?? '';
        $allowRepeat = (bool) ($data['repeat'] ?? false);
        $isOptional = ($assignment->metadata['form_mode'] ?? 'required') === 'optional';
        $allowedShifts = $this->assignedShifts($assignment);
        $fields = $this->assignedFields($assignment);
        $endFields = collect($fields)->filter(fn ($field) => ($field['type'] ?? null) === 'end')->pluck('id')->all();
        $carrySubmissionId = $data['carry_submission_id'] ?? null;
        $carrySource = $carrySubmissionId && $endFields
            ? DailySubmission::where('id', $carrySubmissionId)->where('branch_id', $branch->id)->where('form_node_id', $form->id)->first()
            : null;
        $hasOpenPreviousShift = $carrySource !== null && collect($endFields)->contains(function ($fieldId) use ($carrySource) {
            $value = $carrySource->answers[$fieldId] ?? null;

            return $value === null || trim((string) $value) === '';
        });
        if ($carrySubmissionId && ! $hasOpenPreviousShift) {
            return response()->json(['message' => 'Devam edilecek açık çözündürme kaydı bulunamadı.'], 422);
        }
        // A tablet may still have yesterday's selected shift when an open
        // carry record is continued today. Attribute its completion to the
        // shift that is actually active now, rather than rejecting it because
        // the stale client selection is outside its hours.
        if ($hasOpenPreviousShift && ! empty($branch->shift_schedule)) {
            $now = now($branch->timezone);
            $activeShift = collect($branch->shift_schedule)->filter(function (array $hours) use ($now): bool {
                $clock = $now->format('H:i');

                return $hours['start'] < $hours['end']
                    ? ($clock >= $hours['start'] && $clock < $hours['end'])
                    : ($clock >= $hours['start'] || $clock < $hours['end']);
            })->keys()->first();
            if ($activeShift === null) {
                return response()->json(['message' => 'Şu anda açık bir vardiya olmadığı için çözündürme kaydı kapatılamadı.'], 422);
            }
            $shift = (string) $activeShift;
        }
        if ($allowedShifts && ! in_array($shift, $allowedShifts, true) && ! $hasOpenPreviousShift) {
            return response()->json(['message' => 'Bu form için geçerli bir vardiya seçin.'], 422);
        }
        if ($shift && isset(($branch->shift_schedule ?? [])[$shift])) {
            $hours = $branch->shift_schedule[$shift];
            $clock = now($branch->timezone)->format('H:i');
            $open = $hours['start'] < $hours['end'] ? ($clock >= $hours['start'] && $clock < $hours['end']) : ($clock >= $hours['start'] || $clock < $hours['end']);
            if (! $open) {
                $next = now($branch->timezone)->setTimeFromTimeString($hours['start']);
                if ($next->lessThanOrEqualTo(now($branch->timezone))) {
                    $next->addDay();
                }

                return response()->json(['message' => $shift.' henüz açık değil. Başlamasına '.$next->diffForHumans(now($branch->timezone), true).' kaldı.'], 422);
            }
        }

        $measurementMethods = MeasurementMethod::where('active', true)->pluck('name', 'id');
        $productFieldIds = collect($fields)
            ->filter(fn (array $field): bool => ($field['type'] ?? null) === 'product')
            ->pluck('id')
            ->all();
        $submittedProductNames = collect(array_intersect_key($data['answers'] ?? [], array_flip($productFieldIds)))
            ->filter(fn ($name): bool => is_string($name))
            ->reject(fn (string $name, $fieldId): bool => $name === ($carrySource?->answers[(string) $fieldId] ?? null))
            ->unique()
            ->values();
        $inactiveProductNames = $submittedProductNames->isEmpty()
            ? []
            : Product::where('active', false)->whereIn('name', $submittedProductNames)->pluck('name')->all();
        $rules = [];
        foreach ($fields as $field) {
            if (! isset($field['id'], $field['type'])) {
                continue;
            }
            if (! $this->fieldIsVisible($field, $fields, $data['answers'] ?? [])) {
                continue;
            }
            $rules['answers.'.$field['id']] = [
                $field['type'] === 'end'
                    ? 'sometimes'
                    : ($field['type'] === 'checkbox'
                    ? (! empty($field['required']) ? 'present' : 'sometimes')
                    : (! empty($field['required']) ? 'required' : 'nullable')),
                ...match ($field['type']) {
                    'number', 'temperature' => ['numeric'],
                    'date' => ['date_format:Y-m-d'],
                    'date_time' => ['date_format:Y-m-d H:i'],
                    'end' => ['nullable', 'date_format:Y-m-d H:i'],
                    'checkbox' => ['boolean'],
                    'select' => [Rule::in($field['options'] ?? [])],
                    'product' => [
                        'string',
                        'max:160',
                        Rule::notIn($inactiveProductNames),
                    ],
                    default => ['string', 'max:5000'],
                },
            ];
            $allowedMeasurementMethods = collect($field['measurement_method_ids'] ?? [])
                ->filter(fn ($id) => isset($measurementMethods[$id]))
                ->map(fn ($id) => $measurementMethods[$id])
                ->values()->all();
            if ($allowedMeasurementMethods) {
                $rules['measurement_methods.'.$field['id']] = ['required', Rule::in($allowedMeasurementMethods)];
            }
        }
        $validated = validator($data, $rules)->validate();
        $visibleIds = collect($fields)->filter(fn ($field) => $this->fieldIsVisible($field, $fields, $data['answers'] ?? []))->pluck('id')->all();
        $notes = array_filter(array_intersect_key($data['notes'] ?? [], array_flip($visibleIds)), fn ($value) => is_string($value) && trim($value) !== '');
        try {
            $submission = DB::transaction(function () use ($branch, $form, $request, $today, $shift, $isOptional, $allowRepeat, $carrySubmissionId, $validated, $notes, $data, $endFields) {
                // Serialize submissions per branch so required-form duplicate
                // protection remains reliable now that optional forms can repeat.
                Branch::whereKey($branch->id)->lockForUpdate()->firstOrFail();
                if ($carrySubmissionId) {
                    $carry = DailySubmission::whereKey($carrySubmissionId)
                        ->where('branch_id', $branch->id)
                        ->where('form_node_id', $form->id)
                        ->lockForUpdate()->first();
                    if (! $carry) {
                        return null;
                    }
                    $stillOpen = collect($endFields)->contains(function ($fieldId) use ($carry): bool {
                        $value = $carry->answers[$fieldId] ?? null;

                        return $value === null || trim((string) $value) === '';
                    });
                    if (! $stillOpen) {
                        return false;
                    }
                    $mergedAnswers = array_merge($carry->answers ?? [], $validated['answers']);
                    if (isset($data['measurement_methods'])) {
                        $mergedAnswers['__measurement_methods'] = array_merge($carry->answers['__measurement_methods'] ?? [], $data['measurement_methods']);
                    }
                    $carry->update([
                        'user_id' => $request->user()->id,
                        'submission_date' => $today,
                        'shift' => $shift,
                        'answers' => $mergedAnswers,
                        'notes' => array_merge($carry->notes ?? [], $notes),
                        'submitted_at' => now(),
                    ]);

                    return $carry->fresh();
                }
                if (! $isOptional && ! $allowRepeat && DailySubmission::where('branch_id', $branch->id)
                    ->where('form_node_id', $form->id)
                    ->whereDate('submission_date', $today)
                    ->where('shift', $shift)
                    ->exists()) {
                    return null;
                }

                return DailySubmission::create([
                    'branch_id' => $branch->id,
                    'form_node_id' => $form->id,
                    'user_id' => $request->user()->id,
                    'submission_date' => $today,
                    'shift' => $shift,
                    'answers' => array_merge($validated['answers'], isset($validated['measurement_methods']) ? ['__measurement_methods' => $validated['measurement_methods']] : []),
                    'notes' => $notes,
                    'submitted_at' => now(),
                ]);
            });
            if ($submission === false) {
                return response()->json(['message' => 'Bu çözündürme kaydı başka bir işlemde kapatılmış. Listeyi yenileyin.'], 409);
            }
            if (! $submission) {
                return response()->json(['message' => 'Bu zorunlu form bu vardiyada bugün zaten gönderilmiş.'], 409);
            }
        } catch (QueryException) {
            return response()->json(['message' => 'Bu form bugün zaten gönderilmiş.'], 409);
        }

        return response()->json(['ok' => true, 'submitted_at' => $this->branchDateTime($submission->submitted_at, $branch)], 201);
    }

    public function reports(Request $request)
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'branch_id' => ['nullable', 'exists:branches,id'], 'shift' => ['nullable', 'in:1. Vardiya,2. Vardiya']]);
        $query = Branch::with(['forms' => fn ($q) => $q->where('type', 'form')->where('form_nodes.active', true)->orderBy('branch_forms.position')])->where('active', true)->orderBy('name');
        if (! $request->user()->isAdmin()) {
            $query->whereIn('id', $request->user()->branches()->select('branches.id'));
        }
        if (! empty($data['branch_id'])) {
            $query->whereKey($data['branch_id']);
        }
        $branches = $query->get();
        $branches->each(fn (Branch $branch) => $branch->setRelation(
            'forms',
            $branch->forms->filter(fn (FormNode $form) => $this->isPublishedForDate($form, $data['date']))->values(),
        ));
        $rows = $branches->map(function (Branch $branch) use ($data) {
            $submitted = DailySubmission::with(['user:id,name'])->where('branch_id', $branch->id)->whereDate('submission_date', $data['date'])->get()->groupBy('form_node_id');

            return ['branch' => $branch->name, 'branch_id' => $branch->id, 'forms' => $branch->forms->map(function (FormNode $form) use ($submitted, $branch) {
                $entries = $submitted->get($form->id, collect())->sortBy('submitted_at')->values();
                $entry = $entries->last();
                $answers = $entry?->answers ?? [];
                $notes = $entry?->notes ?? [];
                $answerRows = collect($this->assignedFields($form))->map(function (array $field) use ($answers, $notes): array {
                    $id = $field['id'] ?? '';

                    return [
                        'id' => $id,
                        'label' => $field['label'] ?? $id,
                        'unit' => $field['unit'] ?? null,
                        'warning_min' => $field['warning_min'] ?? null,
                        'warning_max' => $field['warning_max'] ?? null,
                        'alarm_min' => $field['alarm_min'] ?? null,
                        'alarm_max' => $field['alarm_max'] ?? null,
                        'corrective_action' => $field['corrective_action'] ?? null,
                        'rules' => $field['rules'] ?? [],
                        'value' => array_key_exists($id, $answers) ? $answers[$id] : null,
                        'measurement_method' => $answers['__measurement_methods'][$id] ?? null,
                        'note' => $notes[$id] ?? null,
                    ];
                })->values();

                $historyByShift = $entries->groupBy(fn ($record) => $record->shift ?: 'Belirtilmemiş')->map(fn ($records) => $records->sortBy('submitted_at')->map(function ($record) use ($form, $branch) {
                    $recordAnswers = $record->answers ?? [];
                    $recordNotes = $record->notes ?? [];
                    $rows = collect($this->assignedFields($form))->map(function (array $field) use ($recordAnswers, $recordNotes): array {
                        $id = $field['id'] ?? '';

                        return [
                            'id' => $id, 'label' => $field['label'] ?? $id, 'unit' => $field['unit'] ?? null,
                            'warning_min' => $field['warning_min'] ?? null, 'warning_max' => $field['warning_max'] ?? null,
                            'alarm_min' => $field['alarm_min'] ?? null, 'alarm_max' => $field['alarm_max'] ?? null,
                            'corrective_action' => $field['corrective_action'] ?? null, 'rules' => $field['rules'] ?? [],
                            'value' => array_key_exists($id, $recordAnswers) ? $recordAnswers[$id] : null,
                            'measurement_method' => $recordAnswers['__measurement_methods'][$id] ?? null,
                            'note' => $recordNotes[$id] ?? null,
                        ];
                    })->values();

                    return ['id' => $record->id, 'user' => $record->user?->name, 'submitted_at' => $this->branchDateTime($record->submitted_at, $branch), 'answers' => $recordAnswers, 'notes' => $recordNotes, 'answer_rows' => $rows];
                })->values());

                $shifts = $form->pivot ? $this->assignedShifts($form) : ($form->metadata['shifts'] ?? []);
                $endFieldIds = collect($this->assignedFields($form))->filter(fn (array $field) => ($field['type'] ?? null) === 'end')->pluck('id');
                $firstShiftEntry = $entries->where('shift', '1. Vardiya')->sortByDesc('submitted_at')->first();
                $isCarriedToSecondShift = $endFieldIds->isNotEmpty()
                    && $firstShiftEntry !== null
                    && $endFieldIds->every(function ($id) use ($firstShiftEntry) {
                        $value = $firstShiftEntry->answers[$id] ?? null;

                        return $value === null || trim((string) $value) === '';
                    });
                if ($isCarriedToSecondShift && ! in_array('2. Vardiya', $shifts, true)) {
                    $shifts[] = '2. Vardiya';
                }

                return ['id' => $form->id, 'title' => $form->pivot?->custom_title ?: $form->title, 'form_mode' => $form->metadata['form_mode'] ?? 'required', 'shifts' => $shifts, 'submission_history_by_shift' => $historyByShift, 'submissions_by_shift' => $entries->mapWithKeys(fn ($record) => [$record->shift ?: 'Belirtilmemiş' => ['user' => $record->user?->name, 'submitted_at' => $this->branchDateTime($record->submitted_at, $branch), 'answers' => $record->answers, 'notes' => $record->notes ?? []]]), 'submission' => $entry ? ['answers' => $answers, 'answer_rows' => $answerRows, 'submitted_at' => $this->branchDateTime($entry->submitted_at, $branch), 'shift' => $entry->shift, 'user' => $entry->user?->name] : null];
            })];
        });

        return response()->json(['date' => $data['date'], 'branches' => $rows]);
    }

    public function reportPdf(Request $request)
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'branch_id' => ['nullable', 'exists:branches,id'], 'shift' => ['nullable', 'in:1. Vardiya,2. Vardiya']]);
        $payload = $this->reports($request)->getData(true);
        $shift = $data['shift'] ?? null;
        if ($shift !== null) {
            $payload['branches'] = collect($payload['branches'])->map(function (array $branch) use ($shift): array {
                $branch['forms'] = collect($branch['forms'])->filter(function (array $form) use ($shift): bool {
                    $assignedShifts = $form['shifts'] ?? [];

                    return $assignedShifts === [] || in_array($shift, $assignedShifts, true);
                })->map(function (array $form) use ($shift): array {
                    $submission = $form['submissions_by_shift'][$shift] ?? null;
                    $form['submission_history'] = $form['submission_history_by_shift'][$shift] ?? [];
                    if ($submission !== null) {
                        $form['submission'] = $submission;
                        $form['submission']['shift'] = $shift;
                        $rows = collect($form['submission_history'])->last()['answer_rows'] ?? [];
                        $form['submission']['answer_rows'] = collect($rows)->map(function (array $answer) use ($submission): array {
                            $id = $answer['id'];
                            $answer['value'] = $submission['answers'][$id] ?? null;
                            $answer['note'] = $submission['notes'][$id] ?? null;
                            $answer['measurement_method'] = $submission['answers']['__measurement_methods'][$id] ?? null;

                            return $answer;
                        })->values()->all();
                    } else {
                        $form['submission'] = null;
                    }

                    return $form;
                })->filter(fn (array $form): bool => ($form['form_mode'] ?? 'required') !== 'optional' || $form['submission'] !== null)->values()->all();

                return $branch;
            })->all();
        }
        $payload['shift'] = $shift;

        return Pdf::loadView('reports.daily', $payload)->setPaper('a4', 'landscape')->download('testo-gunluk-rapor-'.$data['date'].'.pdf');
    }

    public function documents()
    {
        return TrainingDocument::latest()->get(['id', 'title', 'original_name', 'mime_type', 'created_at']);
    }

    public function uploadDocument(Request $request)
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:160'], 'file' => ['required', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:25600']]);
        $file = $data['file'];
        $path = $file->store('training-library', 'local');

        return TrainingDocument::create(['uploaded_by' => $request->user()->id, 'title' => $data['title'], 'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(), 'file_path' => $path]);
    }

    public function downloadDocument(TrainingDocument $document)
    {
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download($document->file_path, $document->original_name, ['Content-Type' => $document->mime_type]);
    }

    public function createUser(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12'],
            'role' => ['required', Rule::in(['admin', 'branch_admin', 'branch_user'])],
            'branch_ids' => ['array', 'required_if:role,branch_admin', 'min:'.($request->input('role') === 'branch_admin' ? '1' : '0')],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
            'notify_missing_forms' => ['boolean'],
        ]);
        $branchIds = $data['branch_ids'] ?? [];
        unset($data['branch_ids']);
        $user = User::create($data);
        $user->branches()->syncWithPivotValues($branchIds, ['notify_missing_forms' => $data['notify_missing_forms'] ?? false]);

        return response()->json(['user' => $user->only('id', 'name', 'email', 'role')], 201);
    }

    public function users()
    {
        return User::with('branches:id,name')->orderBy('name')->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'active' => $user->is_active,
            'notify_missing_forms' => (bool) $user->notify_missing_forms,
            'branches' => $user->branches->pluck('name'),
            'branch_ids' => $user->branches->pluck('id'),
        ]);
    }

    public function updateUser(Request $request, User $user)
    {
        abort_if($user->role === 'super_admin' && $request->user()->id !== $user->id, 403, 'Süper yönetici hesabı düzenlenemez.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:12'],
            'role' => ['required', Rule::in(['admin', 'branch_admin', 'branch_user', 'super_admin'])],
            'active' => ['required', 'boolean'], 'branch_ids' => ['required', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'], 'notify_missing_forms' => ['required', 'boolean'],
        ]);
        if ($data['role'] === 'branch_admin' && $data['branch_ids'] === []) {
            throw ValidationException::withMessages(['branch_ids' => 'Şube yöneticisine en az bir şube atayın.']);
        }
        abort_if($data['role'] === 'super_admin' && $user->role !== 'super_admin', 403);
        abort_if($user->id === $request->user()->id && (! $data['active'] || $data['role'] !== $user->role), 422, 'Kendi hesabınızın rolünü veya aktif durumunu değiştiremezsiniz.');
        if ($user->role === 'super_admin') {
            $data['role'] = 'super_admin';
        }
        DB::transaction(function () use ($user, $data) {
            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->role = $data['role'];
            $user->is_active = $data['active'];
            $user->notify_missing_forms = $data['notify_missing_forms'];
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->save();
            $user->branches()->syncWithPivotValues($data['branch_ids'], ['notify_missing_forms' => $data['notify_missing_forms']]);
            if (! $data['active'] || ! empty($data['password'])) {
                $user->tokens()->delete();
            }
        });

        return response()->json(['ok' => true]);
    }

    public function deleteUser(Request $request, User $user)
    {
        abort_if($user->id === $request->user()->id || $user->role === 'super_admin', 422, 'Bu hesap silinemez.');
        if (DailySubmission::where('user_id', $user->id)->exists() || TrainingDocument::where('uploaded_by', $user->id)->exists()) {
            return response()->json(['message' => 'Bu kullanıcının geçmiş kayıtları var. Kayıtları korumak için hesabı pasife alın.'], 409);
        }
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->branches()->detach();
            $user->delete();
        });

        return response()->noContent();
    }

    private function validateFields(array $fields): array
    {
        validator(['fields' => $fields], ['fields' => ['array', 'max:80'], 'fields.*.id' => ['required', 'alpha_dash', 'distinct'], 'fields.*.label' => ['required', 'string', 'max:500'], 'fields.*.type' => ['required', Rule::in(['text', 'number', 'temperature', 'date', 'date_time', 'end', 'checkbox', 'select', 'product'])], 'fields.*.required' => ['boolean'], 'fields.*.visible_if' => ['nullable', 'array'], 'fields.*.visible_if.field_id' => ['required_with:fields.*.visible_if', 'string', 'max:160'], 'fields.*.visible_if.equals' => ['present_with:fields.*.visible_if'], 'fields.*.help_text' => ['nullable', 'string', 'max:2000'], 'fields.*.unit' => ['nullable', 'string', 'max:24'], 'fields.*.options' => ['array', 'max:50'], 'fields.*.options.*' => ['string', 'max:160'], 'fields.*.measurement_method_ids' => ['sometimes', 'array', 'max:20'], 'fields.*.measurement_method_ids.*' => ['integer', 'distinct', 'exists:measurement_methods,id'], 'fields.*.min_entries' => ['nullable', 'integer', 'min:1', 'max:100'], 'fields.*.rules' => ['nullable', 'array', 'max:20'], 'fields.*.rules.*.name' => ['nullable', 'string', 'max:120'], 'fields.*.rules.*.operator' => ['required', Rule::in(['gt', 'gte', 'lt', 'lte', 'eq', 'neq', 'contains', 'not_contains', 'is_empty', 'not_empty'])], 'fields.*.rules.*.value' => ['nullable'], 'fields.*.rules.*.severity' => ['nullable', Rule::in(['info', 'warning', 'critical'])], 'fields.*.rules.*.action' => ['nullable', 'string', 'max:1000'], 'fields.*.corrective_action' => ['nullable', 'string', 'max:1000'], 'fields.*.warning_min' => ['nullable', 'numeric'], 'fields.*.warning_max' => ['nullable', 'numeric'], 'fields.*.alarm_min' => ['nullable', 'numeric'], 'fields.*.alarm_max' => ['nullable', 'numeric']])->validate();
        foreach ($fields as $field) {
            if (isset($field['warning_min'], $field['warning_max']) && $field['warning_min'] > $field['warning_max']) {
                throw ValidationException::withMessages(['fields' => 'Alt sınır üst sınırdan büyük olamaz.']);
            }
            if (($field['type'] ?? null) === 'select' && count(array_filter($field['options'] ?? [], fn ($option) => trim($option) !== '')) < 2) {
                abort(422, 'Seçim sorusu için en az iki seçenek tanımlayın.');
            }
        }

        return $fields;
    }

    /** Conditional fields stay hidden when their own source question is hidden. */
    private function fieldIsVisible(array $field, array $fields, array $answers, array $visiting = []): bool
    {
        $condition = $field['visible_if'] ?? null;
        if (! is_array($condition) || empty($condition['field_id'])) {
            return true;
        }

        $sourceId = (string) $condition['field_id'];
        $fieldId = (string) ($field['id'] ?? '');
        if ($fieldId === '' || in_array($fieldId, $visiting, true) || ! array_key_exists($sourceId, $answers)) {
            return false;
        }
        $source = collect($fields)->first(fn ($candidate) => (string) ($candidate['id'] ?? '') === $sourceId);
        if (! is_array($source)) {
            return false;
        }

        $sourceAnswer = $answers[$sourceId];
        $matches = ($source['type'] ?? null) === 'product' && ($condition['equals'] ?? null) === null
            ? $sourceAnswer !== null && trim((string) $sourceAnswer) !== ''
            : $sourceAnswer === ($condition['equals'] ?? null);

        return $this->fieldIsVisible($source, $fields, $answers, [...$visiting, $fieldId]) && $matches;
    }

    /** @return array<int, array<string, mixed>> */
    private function assignedFields(FormNode $form): array
    {
        $customFields = $form->pivot?->custom_fields;
        if (is_string($customFields)) {
            $customFields = json_decode($customFields, true);
        }

        return is_array($customFields) ? $customFields : ($form->fields ?? []);
    }

    private function validateFormMetadata(array $metadata): array
    {
        validator(['metadata' => $metadata], [
            'metadata' => ['array'],
            'metadata.manual' => ['nullable', 'string', 'max:160'],
            'metadata.form_mode' => ['nullable', Rule::in(['required', 'optional'])],
            'metadata.category' => ['nullable', 'string', 'max:100'],
            'metadata.description' => ['nullable', 'string', 'max:2000'],
            'metadata.area_scope' => ['nullable', 'string', 'max:160'],
            'metadata.frequency' => ['nullable', 'string', 'max:80'],
            'metadata.shifts' => ['nullable', 'array', 'max:10'],
            'metadata.shifts.*' => ['string', 'max:80'],
            'metadata.version' => ['nullable', 'string', 'max:80'],
            'metadata.version_status' => ['nullable', Rule::in(['draft', 'approved', 'archived'])],
            'metadata.valid_from' => ['nullable', 'date_format:Y-m-d'],
            'metadata.source_outline' => ['nullable', 'array', 'max:200'],
            'metadata.source_outline.*' => ['string', 'max:500'],
            'metadata.source_verified' => ['nullable', 'boolean'],
            'metadata.branch_scoped' => ['nullable', 'boolean'],
        ])->validate();

        return $metadata;
    }

    private function isPublishedForDate(FormNode $form, string $date): bool
    {
        $metadata = $form->metadata ?? [];
        $status = $metadata['version_status'] ?? null;
        if ($status !== null && $status !== 'approved') {
            return false;
        }

        $validFrom = $metadata['valid_from'] ?? null;

        return empty($validFrom) || $validFrom <= $date;
    }

    private function canAccessBranch(User $user, Branch $branch): bool
    {
        return $user->isAdmin() || $user->branches()->whereKey($branch->id)->exists();
    }

    private function authorizeBranchManagement(User $user, Branch $branch): void
    {
        abort_unless($this->canAccessBranch($user, $branch), 404);
    }

    private function effectiveCategory(FormNode $form): string
    {
        if ($form->pivot?->category !== null) {
            return trim($form->pivot->category) === '' ? 'Kategorisiz formlar' : trim($form->pivot->category);
        }

        return trim((string) ($form->metadata['category'] ?? $form->metadata['tablet_group'] ?? $form->parent?->title ?? 'Genel')) ?: 'Kategorisiz formlar';
    }

    private function ensureBranchCategory(Branch $branch, string $name): void
    {
        $name = trim($name);
        abort_if($name === '', 422, 'Kategori adı boş bırakılamaz.');
        $normalizedName = mb_strtolower($name);
        $record = DB::table('branch_form_categories')->where('branch_id', $branch->id)->where('normalized_name', $normalizedName)->first();

        if ($record !== null) {
            abort_unless((bool) $record->active, 422, 'Bu kategori pasif. Önce kategoriyi aktifleştirin.');

            return;
        }

        DB::table('branch_form_categories')->insertOrIgnore([
            'branch_id' => $branch->id,
            'name' => $name,
            'normalized_name' => $normalizedName,
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function isCategoryActive(Branch $branch, string $name): bool
    {
        return (bool) (DB::table('branch_form_categories')
            ->where('branch_id', $branch->id)
            ->where('normalized_name', mb_strtolower($name))
            ->value('active') ?? true);
    }
}
