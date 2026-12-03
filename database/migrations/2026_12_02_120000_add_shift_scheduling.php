<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const OLD_UNIQUE = 'daily_submissions_branch_id_form_node_id_submission_date_unique';
    private const SHIFT_UNIQUE = 'daily_submissions_branch_form_date_shift_unique';

    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'shift_schedule')) {
            Schema::table('branches', fn (Blueprint $table) => $table->json('shift_schedule')->nullable());
        }
        if (! Schema::hasColumn('daily_submissions', 'shift')) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->string('shift')->default(''));
        }

        // MySQL may use the old unique index to support the branch foreign key.
        // Create its replacement first, then remove the old restriction.
        if (! Schema::hasIndex('daily_submissions', self::SHIFT_UNIQUE)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->unique(
                ['branch_id', 'form_node_id', 'submission_date', 'shift'], self::SHIFT_UNIQUE
            ));
        }
        if (Schema::hasIndex('daily_submissions', self::OLD_UNIQUE)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->dropUnique(self::OLD_UNIQUE));
        }
    }

    public function down(): void
    {
        // Creating the old constraint first protects the foreign key and fails
        // safely if multiple shifts already contain answers for the same form.
        if (! Schema::hasIndex('daily_submissions', self::OLD_UNIQUE)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->unique(
                ['branch_id', 'form_node_id', 'submission_date'], self::OLD_UNIQUE
            ));
        }
        if (Schema::hasIndex('daily_submissions', self::SHIFT_UNIQUE)) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->dropUnique(self::SHIFT_UNIQUE));
        }
        if (Schema::hasColumn('daily_submissions', 'shift')) {
            Schema::table('daily_submissions', fn (Blueprint $table) => $table->dropColumn('shift'));
        }
        if (Schema::hasColumn('branches', 'shift_schedule')) {
            Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('shift_schedule'));
        }
    }
};
