<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\FormNode;
use Illuminate\Database\Seeder;

class TestoBranchAssignmentsSeeder extends Seeder
{
    private const BRANCHES = [
        ['name' => 'HUQQA MERKEZ MUTFAK', 'country_code' => 'TR', 'timezone' => 'Europe/Istanbul'],
        ['name' => 'HUQQA KURUÇEŞME', 'country_code' => 'TR', 'timezone' => 'Europe/Istanbul'],
        ['name' => 'THE MARKET SALON', 'country_code' => 'TR', 'timezone' => 'Europe/Istanbul'],
        ['name' => 'SQR', 'country_code' => 'TR', 'timezone' => 'Europe/Istanbul'],
        ['name' => 'THE MARKET MUSCAT', 'country_code' => 'OM', 'timezone' => 'Asia/Muscat'],
        ['name' => 'HUQQA UMMAN', 'country_code' => 'OM', 'timezone' => 'Asia/Muscat'],
        ['name' => 'MUSCAT HUQQA', 'country_code' => 'OM', 'timezone' => 'Asia/Muscat'],
        ['name' => 'HUQQA RIYADH', 'country_code' => 'SA', 'timezone' => 'Asia/Riyadh'],
        ['name' => 'HUQQABAZ QATAR', 'country_code' => 'QA', 'timezone' => 'Asia/Qatar'],
    ];

    public function run(): void
    {
        $branches = collect(self::BRANCHES)->mapWithKeys(function (array $data): array {
            $branch = Branch::firstOrCreate(['name' => $data['name']], $data);
            return [$branch->name => $branch];
        });

        $domesticRestaurants = ['HUQQA KURUÇEŞME', 'THE MARKET SALON', 'SQR'];
        $assignments = $branches->mapWithKeys(fn (Branch $branch) => [$branch->name => []])->all();
        $forms = FormNode::where('type', 'form')->orderBy('id')->get();

        foreach ($forms as $form) {
            $metadata = $form->metadata ?? [];
            $status = $metadata['version_status'] ?? null;
            $manual = $metadata['manual'] ?? '';
            if ($status === 'archived' || ($status !== 'approved' && $manual !== 'KURUÇEŞME')) continue;

            $scope = mb_strtoupper((string) ($metadata['area_scope'] ?? ''), 'UTF-8');
            if ($scope === '') continue;
            $targets = [];

            if (str_contains($scope, 'HUQQA MERKEZ MUTFAK ÖZEL ALANI')) $targets[] = 'HUQQA MERKEZ MUTFAK';
            if (str_contains($scope, 'HUQQA KURUÇEŞME ÖZEL ALANI')) $targets[] = 'HUQQA KURUÇEŞME';
            if (str_contains($scope, 'THE MARKET SALON')) $targets[] = 'THE MARKET SALON';

            if (str_contains($scope, 'SQR VE KURUÇEŞME ORTAK ALANI')) {
                $targets = [...$targets, 'SQR', 'HUQQA KURUÇEŞME'];
                if (str_contains($scope, 'YURT ICI RESTORANLAR ORTAK BOLGE')) $targets = [...$targets, ...$domesticRestaurants];
            } elseif (str_contains($scope, 'YURT ICI RESTORANLAR ORTAK BOLGE')) {
                $targets = [...$targets, ...$domesticRestaurants];
            }

            if (str_contains($scope, 'THE MARKET MUSCAT SPECIAL AREA')) $targets[] = 'THE MARKET MUSCAT';
            if (str_contains($scope, 'HUQQA UMMAN SPECIAL AREA')) $targets[] = 'HUQQA UMMAN';
            if (str_contains($scope, 'MUSCAT HUQQA SPECIAL AREA')) $targets[] = 'MUSCAT HUQQA';
            if (str_contains($scope, 'HUQQA RIYADH SPECIAL AREA')) $targets[] = 'HUQQA RIYADH';
            if (str_contains($scope, 'HUQQABAZ QATAR') || str_contains($scope, 'QATAR SPECIAL AREA')) $targets[] = 'HUQQABAZ QATAR';

            foreach (array_unique($targets) as $target) {
                if ($branches->has($target)) $assignments[$target][] = $form->id;
            }
        }

        foreach ($assignments as $name => $formIds) {
            $sync = collect($formIds)->values()->mapWithKeys(fn (int $id, int $position) => [$id => ['position' => $position]])->all();
            $branches[$name]->forms()->syncWithoutDetaching($sync);
        }
    }
}
