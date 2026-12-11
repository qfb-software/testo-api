<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'branch_type')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->string('branch_type', 20)->default('domestic')->after('country_code');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('branches', 'branch_type')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->dropColumn('branch_type');
            });
        }
    }
};
