<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const UNIQUE_INDEX = 'daily_submissions_branch_form_date_shift_unique';
    private const SUPPORTING_INDEX = 'daily_submissions_branch_form_date_shift_index';

    public function up(): void
    {
        // Keep an index beginning with branch_id for the foreign key before
        // dropping the unique index that currently serves that purpose.
        if (! Schema::hasIndex('daily_submissions', self::SUPPORTING_INDEX)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->index(
                ['branch_id', 'form_node_id', 'submission_date', 'shift'], self::SUPPORTING_INDEX
            ));
        }

        if (Schema::hasIndex('daily_submissions', self::UNIQUE_INDEX)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->dropUnique(self::UNIQUE_INDEX));
        }
    }

    public function down(): void
    {
        $duplicate = DB::table('daily_submissions')
            ->select('branch_id', 'form_node_id', 'submission_date', 'shift')
            ->groupBy('branch_id', 'form_node_id', 'submission_date', 'shift')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate) {
            throw new RuntimeException('Repeated submissions exist; remove duplicates before restoring the unique shift index.');
        }

        if (! Schema::hasIndex('daily_submissions', self::UNIQUE_INDEX)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->unique(
                ['branch_id', 'form_node_id', 'submission_date', 'shift'], self::UNIQUE_INDEX
            ));
        }

        if (Schema::hasIndex('daily_submissions', self::SUPPORTING_INDEX)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->dropIndex(self::SUPPORTING_INDEX));
        }
    }
};
