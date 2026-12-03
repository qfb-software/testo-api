<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('missing_form_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('reminder_date');
            $table->timestamps();
            $table->unique(['branch_id', 'reminder_date']);
        });
    }

    public function down(): void { Schema::dropIfExists('missing_form_reminders'); }
};
