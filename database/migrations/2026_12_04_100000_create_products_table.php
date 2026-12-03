<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160)->unique();
            $table->string('category', 120)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        $names = [
            'BALIK SOMON FILETO', 'DANA GUNGORMEZ', 'DANA SOSIS OZEL', 'EBİ KARİDES',
            'FÜME YILAN BALIĞI', 'KALAMAR', 'KAVRAM YAĞI', 'KRAL YENGEÇ', 'KUZU BUT',
            'KUZU ETLERİ', 'KUZU GERDAN', 'KUZU KUYRUK YAĞI', 'LAHMACUN', 'MEZGİT',
            'MT YM HASMUR PISI KG', 'MT YM ANTEP KATMER', 'MT YM BURGER KOFTESI',
            'MT YM PATATES ROSTI KG', 'MT YM PEYNIRLI GOZLEME ADET', 'MT YM RISOTTO KUPLERI PANE',
            'MT YM SIGARA BOREGI PORS', 'MT YM SOS BURGER', 'MT YM SOSLU CITIR PILICLER',
            'MY TM BALIK LEVREK PORS', 'NOAR', 'TOBİKO HAVYAR', 'TUNA BALIĞI',
        ];
        $now = now();
        DB::table('products')->insert(array_map(fn (string $name): array => [
            'name' => $name,
            'category' => null,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $names));
    }

    public function down(): void { Schema::dropIfExists('products'); }
};
