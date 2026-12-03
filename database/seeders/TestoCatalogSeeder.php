<?php

namespace Database\Seeders;

use App\Models\FormNode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class TestoCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = json_decode(file_get_contents(__DIR__.'/data/testo_catalog.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($catalog as $manualPosition => $manual) {
            $manualNode = FormNode::firstOrCreate(
                ['parent_id' => null, 'type' => 'folder', 'title' => $manual['name']],
                ['position' => $manualPosition, 'active' => true],
            );
            $versionNode = FormNode::firstOrCreate(
                ['parent_id' => $manualNode->id, 'type' => 'folder', 'title' => $manual['version']],
                ['position' => 0, 'active' => true],
            );

            foreach ($manual['forms'] as $position => $form) {
                $metadata = [
                    'manual' => $manual['name'],
                    'version' => $manual['version'],
                    'version_status' => $manual['status'],
                    'valid_from' => $manual['valid_from'],
                    'category' => $form['category'],
                    'description' => $form['description'],
                    'area_scope' => $form['scope'],
                    'frequency' => $form['frequency'],
                    'shifts' => $form['shifts'],
                    'source_outline' => $form['source_outline'],
                    'source_verified' => true,
                    'source_catalog_revision' => 5,
                    'tablet_group' => preg_match('/(ayda bir|aylik|yillik|her ay|her yil)/', Str::ascii(mb_strtolower($form['frequency'], 'UTF-8'))) === 1
                        ? 'Aylıktan yıllığa'
                        : null,
                ];
                $fields = $this->buildVerifiedFields($form['source_outline']);
                $formNode = FormNode::firstOrNew(
                    ['parent_id' => $versionNode->id, 'type' => 'form', 'title' => $form['title']],
                );
                if (! $formNode->exists) {
                    $formNode->fill(['fields' => $fields, 'metadata' => $metadata, 'position' => $position, 'active' => $manual['status'] === 'approved'])->save();
                } elseif (($formNode->metadata['source_catalog_revision'] ?? 0) < 5) {
                    $formNode->update(['fields' => $fields, 'metadata' => $metadata, 'position' => $position]);
                } else {
                    $currentMetadata = $formNode->metadata ?? [];
                    $formNode->update(['metadata' => [...$currentMetadata, 'tablet_group' => $metadata['tablet_group'], 'source_verified' => true]]);
                }
                $scope = mb_strtoupper((string) $form['scope'], 'UTF-8');
                if (str_contains($scope, 'HUQQA MERKEZ MUTFAK ÖZEL ALANI')) {
                    $branch = \App\Models\Branch::where('name', 'HUQQA MERKEZ MUTFAK')->first();
                    if ($branch && $branch->forms()->whereKey($formNode->id)->exists()) {
                        $branch->forms()->updateExistingPivot($formNode->id, ['custom_fields' => json_encode($fields, JSON_UNESCAPED_UNICODE)]);
                    }
                }
            }
        }

        $archive = json_decode(file_get_contents(__DIR__.'/data/testo_archive.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($archive['versions'] as $position => $entry) {
            $manual = FormNode::firstOrCreate(
                ['parent_id' => null, 'type' => 'folder', 'title' => $entry['manual']],
                ['position' => 20 + $position, 'active' => false],
            );
            $validity = $entry['valid_from'] ? ' · '.$entry['valid_from'].'–'.$entry['valid_to'] : '';
            $title = $entry['version'].' · Arşiv'.$validity;
            $version = FormNode::firstOrCreate(
                ['parent_id' => $manual->id, 'type' => 'folder', 'title' => $title],
                ['metadata' => ['manual' => $entry['manual'], 'version' => $entry['version'], 'version_status' => 'archived', 'valid_from' => $entry['valid_from'], 'valid_to' => $entry['valid_to'], 'validity_source' => $entry['validity_source']], 'position' => $position, 'active' => false],
            );

            if ($entry['manual'] === 'HUQQA & THE MARKET TÜRKÇE EL KİTABI' && $entry['version'] === 'S1 v.160') {
                foreach ($archive['s1_v160_forms'] as $formPosition => $formTitle) {
                    FormNode::firstOrCreate(
                        ['parent_id' => $version->id, 'type' => 'form', 'title' => $formTitle, 'position' => $formPosition],
                        ['fields' => [], 'metadata' => ['manual' => $entry['manual'], 'version' => $entry['version'], 'version_status' => 'archived', 'valid_from' => $entry['valid_from'], 'valid_to' => $entry['valid_to'], 'category' => '', 'description' => '', 'area_scope' => '', 'frequency' => '', 'shifts' => [], 'source_outline' => [], 'source_verified' => false], 'active' => false],
                    );
                }
            }
        }
    }

    /** @param array<int, string> $outline
     * @return array<int, array<string, mixed>>
     */
    private function buildVerifiedFields(array $outline): array
    {
        $fields = [];
        $idCounts = [];
        $seenPrompts = [];
        $ignore = ['GİRİŞ NOKTALARI', 'SIRALI KONTROL LİSTESİ', 'DETAYLAR', 'ÖNLEM', 'KONTROL LİSTESİ'];
        $booleanQuestions = array_map(Str::ascii(...), ['AMBALAJ UYGUNMUDUR', 'ÜRÜN İÇERİSİNDE YABANCI MADDE VAR MI', 'PİŞİRME', 'SOĞUTMA', 'TEKRAR ISITMA', 'ŞAHİT NUMUNE', 'SEVK SICAKLIĞI', 'FİZİKSEL KONTROLDE TEHLİKE VAR MI', 'TEDBİRİ NE ZAMAN UYGULAMAK İSTİYORSUNUZ']);
        for ($index = 0; $index < count($outline); $index++) {
            $label = trim($outline[$index]);
            $normalized = Str::ascii(mb_strtoupper($label, 'UTF-8'));
            if ($label === '' || in_array($normalized, $ignore, true)) {
                continue;
            }

            if (in_array($normalized, ['EVET', 'HAYIR', 'KABUL', 'SARTLI KABUL', 'RED', 'SIMDI UYGULA', '"1"', '"2"', '"3"', '"4"'], true)) {
                continue;
            }

            if (mb_strlen($label, 'UTF-8') < 4 && $normalized !== 'TAT') {
                continue;
            }

            $isCabinet = preg_match('/\(\s*[+-]?\d+\s*°\s*C\s*\)\s*\(DOLAP\s*\d+\s*\)/u', $label) === 1;
            $isWarehouseCheck = in_array($normalized, ['PALETLER', 'HAVALANDIRMA', 'RAFLAR', 'URUNLER'], true);
            $hasCabinetPrompts = collect($outline)->contains(fn (string $item): bool => preg_match('/\(\s*[+-]?\d+\s*°\s*C\s*\)\s*\(DOLAP\s*\d+\s*\)/u', $item) === 1);
            $isOilAction = str_contains($normalized, 'TEDBIRI NE ZAMAN UYGULAMAK ISTIYORSUNUZ');
            $isQuestion = $isCabinet
                || $isOilAction
                || $isWarehouseCheck
                || in_array($normalized, $booleanQuestions, true)
                || in_array($normalized, ['TAT', 'KOKU', 'GORUNUM', 'KRITER NO'], true)
                || preg_match('/(GIRINIZ|YAZINIZ|OLCUNUZ|OLCUM|SICAKLI|DEGERINI|ORANINI|MIKTAR|ADINI|ADI$|URUN KIME GELDI|SURESINI|NUMARASINI|SKT|KABUL ED|\bMI\b|\bMU\b)/u', $normalized) === 1;
            if (! $isQuestion || str_contains($normalized, 'FORMU') || str_contains($normalized, 'KONTROL LISTESI')) {
                continue;
            }
            if ($hasCabinetPrompts && str_contains($normalized, 'DOLAP SICAKLIGINI OLCUNUZ')) {
                continue;
            }
            if ($isWarehouseCheck) {
                $label = match ($normalized) {
                    'PALETLER' => 'PALETLER temiz ve sağlam mı?',
                    'HAVALANDIRMA' => 'DEPO havalandırması çalışır durumda mı?',
                    'RAFLAR' => 'DEPO rafları temiz ve düzenli mi?',
                    'URUNLER' => 'DEPO ürünleri uygun şekilde yerleştirilmiş mi?',
                };
                $normalized = Str::ascii(mb_strtoupper($label, 'UTF-8'));
            }
            if ($isOilAction) {
                $label = 'Tedbir şimdi uygulansın mı?';
                $normalized = Str::ascii(mb_strtoupper($label, 'UTF-8'));
            }
            if (isset($seenPrompts[$normalized])) {
                continue;
            }
            $seenPrompts[$normalized] = true;

            $type = 'text';
            $options = [];
            $unit = null;
            $next = Str::ascii(mb_strtoupper(trim($outline[$index + 1] ?? ''), 'UTF-8'));

            if (str_contains($normalized, 'SKT') || str_contains($normalized, 'SON KULLANMA TARIH')) {
                $type = 'date';
            } elseif ($normalized === 'SEVK SICAKLIGI') {
                $type = 'checkbox';
                $label = 'Sevk sıcaklığı uygun mu?';
            } elseif (str_contains($normalized, 'TERMOMETRENIN FOTOGRAFINI CEKINIZ')) {
                $type = 'text';
                $label = 'Sıcaklığın düştüğüne dair termometre fotoğrafı / kayıt bağlantısı';
            } elseif ($isCabinet || str_contains($normalized, 'SICAKLI') || str_contains($normalized, 'DERECESINI') || str_contains($normalized, 'OLCTUGU DEGER')) {
                $type = 'temperature';
                $unit = '°C';
            } elseif (str_contains($normalized, 'NEM ORAN')) {
                $type = 'number';
                $unit = '%';
            } elseif (str_contains($normalized, 'KALIBRASYONU') && str_contains($normalized, 'NUMARASINI')) {
                $type = 'text';
            } elseif ($normalized === 'KRITER NO') {
                $type = 'select';
                $options = ['1', '2', '3', '4'];
            } elseif (in_array($normalized, ['TAT', 'KOKU', 'GORUNUM'], true)) {
                $type = 'select';
                $options = ['Uygun', 'Uygun değil'];
            } elseif (str_contains($normalized, 'MIKTAR') || str_contains($normalized, 'TPM DEGER') || str_contains($normalized, 'PISIRME SURESI') || str_contains($normalized, 'NUMARASINI')) {
                $type = 'number';
            } elseif (in_array($normalized, $booleanQuestions, true)) {
                $type = 'checkbox';
            } elseif ($next === 'KABUL') {
                $type = 'select';
                $options = ['KABUL', 'ŞARTLI KABUL', 'RED'];
            } elseif ($next === '"1"') {
                $type = 'select';
                $options = ['1', '2', '3', '4'];
            }

            $baseId = Str::slug(Str::ascii(mb_strtolower($label, 'UTF-8')), '_');
            $baseId = $baseId !== '' ? $baseId : 'soru_'.($index + 1);
            $idCounts[$baseId] = ($idCounts[$baseId] ?? 0) + 1;
            $id = $idCounts[$baseId] === 1 ? $baseId : $baseId.'_'.$idCounts[$baseId];

            $field = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => true];
            if ($isWarehouseCheck) {
                $field['type'] = 'checkbox';
            }
            if ($isOilAction) {
                $field['label'] = 'Tedbir şimdi uygulansın mı?';
                $field['type'] = 'checkbox';
                $field['help_text'] = 'Kaynak formda “Şimdi uygula” seçeneği yer alır. Uygulama sonrası alınan tedbiri kayıt altına alın.';
            }
            if ($normalized === 'KRITER NO') {
                $field['required'] = true;
            }
            if (str_contains($normalized, 'TPM DEGER')) {
                $field['unit'] = '%TPM';
                $field['help_text'] = 'Kaynak eşikleri: >24 %TPM uyarı, >22 %TPM kritik. Kritik değerde yağı değiştirin.';
            }
            if ($isCabinet) {
                $field['help_text'] = 'Dolap üzerindeki hedef sıcaklık aralığını kontrol edip ölçülen değeri girin. Kaynak formda >6 °C veya <0 °C için önlem belirtilmiştir.';
            }
            if (str_contains($normalized, 'KURU GIDA DEPOSUNUN SICAKLIGINI')) {
                $field['help_text'] = 'Kaynak eşikleri: >20 °C uyarı, >18 °C kritik. Kritik durumda sıcaklığın düştüğünü doğrulayın.';
            }
            if (str_contains($normalized, 'KALIBRASYONU') && str_contains($normalized, 'OLCTUGU DEGER')) {
                $field['help_text'] = 'Kaynak formda ΔT >2 °C için yöneticiyi bilgilendirme ve termometreyi yenileme önlemi belirtilmiştir.';
            }
            if ($isWarehouseCheck || in_array($normalized, $booleanQuestions, true)) {
                $field['help_text'] = 'Hayır yanıtında uygunsuzluğu giderin ve kontrolü yeniden yapın.';
            }
            if (str_contains($normalized, 'MUTFAK') && str_contains($normalized, 'TEMIZ MI')) {
                $field['help_text'] = 'Hayır ise temizliğini yaptırınız.';
            }
            if ($unit !== null) {
                $field['unit'] = $unit;
            }
            if ($options !== []) {
                $field['options'] = $options;
            }
            $fields[] = $field;
        }

        return $fields;
    }
}
