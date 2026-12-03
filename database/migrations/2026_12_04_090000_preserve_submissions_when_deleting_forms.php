<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('daily_submissions', 'form_node_id')) {
            Schema::table('daily_submissions', function (Blueprint $table): void {
                $table->dropForeign(['form_node_id']);
            });

            Schema::table('daily_submissions', function (Blueprint $table): void {
                $table->foreignId('form_node_id')->nullable()->change();
                $table->foreign('form_node_id')->references('id')->on('form_nodes')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('daily_submissions', 'form_node_id')) {
            if (DB::table('daily_submissions')->whereNull('form_node_id')->exists()) {
                throw new RuntimeException('Deleted form history exists; submissions cannot be attached to a deleted form again.');
            }

            Schema::table('daily_submissions', function (Blueprint $table): void {
                $table->dropForeign(['form_node_id']);
            });

            Schema::table('daily_submissions', function (Blueprint $table): void {
                $table->foreignId('form_node_id')->change();
                $table->foreign('form_node_id')->references('id')->on('form_nodes')->cascadeOnDelete();
            });
        }
    }
};
