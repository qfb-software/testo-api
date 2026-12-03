<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('branch_forms', fn (Blueprint $table) => $table->json('shifts')->nullable()); }
    public function down(): void { Schema::table('branch_forms', fn (Blueprint $table) => $table->dropColumn('shifts')); }
};
