<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('branch_form_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'normalized_name']);
        });

        $forms = DB::table('branch_forms')
            ->join('form_nodes', 'form_nodes.id', '=', 'branch_forms.form_node_id')
            ->leftJoin('form_nodes as parent_nodes', 'parent_nodes.id', '=', 'form_nodes.parent_id')
            ->select('branch_forms.branch_id', 'branch_forms.category', 'form_nodes.metadata', 'parent_nodes.title as parent_title')
            ->get();
        $now = now();
        $categories = [];

        foreach ($forms as $form) {
            $metadata = json_decode((string) $form->metadata, true) ?: [];
            $name = $form->category !== null
                ? (trim((string) $form->category) ?: 'Kategorisiz formlar')
                : trim((string) ($metadata['category'] ?? $metadata['tablet_group'] ?? $form->parent_title ?? 'Genel'));

            if ($name === '') {
                $name = 'Kategorisiz formlar';
            }

            $normalizedName = mb_strtolower($name);
            $key = $form->branch_id.':'.$normalizedName;
            $categories[$key] ??= [
                'branch_id' => $form->branch_id,
                'name' => $name,
                'normalized_name' => $normalizedName,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk(array_values($categories), 500) as $chunk) {
            DB::table('branch_form_categories')->insertOrIgnore($chunk);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branch_form_categories');
    }
};
