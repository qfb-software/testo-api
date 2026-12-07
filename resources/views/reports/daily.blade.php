<!doctype html>
<html lang="tr">
<meta charset="utf-8">
<style>
body{font-family:DejaVu Sans,sans-serif;color:#26352f;font-size:10px;line-height:1.45}h1{font-size:22px;margin:0 0 5px;color:#263d30}h2{font-size:16px;margin:22px 0 4px;color:#42695d}.muted{color:#718078}.summary{margin:13px 0 17px;padding:10px 12px;background:#f1f5f1;border:1px solid #dce7de;border-radius:7px}.summary b{color:#365e50}.branch-meta{margin-bottom:8px;color:#718078}.form{margin:0 0 14px;border:1px solid #dce4df;border-radius:7px;overflow:hidden}.form-head{width:100%;border-collapse:collapse}.form-head td{padding:8px 10px;border-bottom:1px solid #e5ebe6;vertical-align:top}.form-title{font-size:12px;font-weight:bold;color:#2d4537}.tag{display:inline-block;margin-right:4px;padding:3px 6px;border-radius:9px;background:#edf3ef;color:#557260;font-size:9px}.ok{color:#287251}.missing{color:#a25236}.risk{color:#a43f31;font-weight:bold}.warning{color:#a36c25;font-weight:bold}.answer-table{width:100%;border-collapse:collapse}.answer-table th,.answer-table td{padding:6px 8px;border-bottom:1px solid #e7ece8;text-align:left;vertical-align:top}.answer-table th{background:#f7f9f7;color:#718078;font-size:9px}.answer-table tr:last-child td{border-bottom:0}.answer-label{font-weight:bold;color:#40564a}.empty{color:#967f73;font-style:italic}.note{margin-top:3px;color:#60756a}.missing-form{padding:8px 10px;margin:5px 0;border:1px solid #f0e2dc;background:#fff9f7;border-radius:5px}.missing-form b{color:#63463c}.missing-form span{float:right;color:#a15b48}.section-title{font-size:12px;color:#536c5b;margin:12px 0 6px}.footer{margin-top:20px;padding-top:8px;border-top:1px solid #dce4df;color:#829087;font-size:8px}
</style>
<body>
<h1>Q Testo · Şube raporu</h1>
<div class="muted">Rapor tarihi: {{ $date }}@if(!empty($shift)) · {{ $shift }}@endif</div>
@php
    $formList = collect($branches)->flatMap(fn ($branch) => $branch['forms']);
    $submitted = $formList->filter(fn ($form) => !empty($form['submission']));
    $required = $formList->filter(fn ($form) => ($form['form_mode'] ?? 'required') !== 'optional');
    $missing = $required->filter(fn ($form) => empty($form['submission']));
    $riskCount = $submitted->sum(fn ($form) => collect($form['submission']['answer_rows'] ?? [])->filter(function ($answer) {
        $value = $answer['value'] ?? null;
        if ($value === null || $value === '') return false;
        foreach (($answer['rules'] ?? []) as $rule) {
            $actual = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
            $expected = (string) ($rule['value'] ?? '');
            $match = match ($rule['operator'] ?? '') {
                'gt' => is_numeric($actual) && is_numeric($expected) && (float)$actual > (float)$expected,
                'gte' => is_numeric($actual) && is_numeric($expected) && (float)$actual >= (float)$expected,
                'lt' => is_numeric($actual) && is_numeric($expected) && (float)$actual < (float)$expected,
                'lte' => is_numeric($actual) && is_numeric($expected) && (float)$actual <= (float)$expected,
                'eq' => $actual === $expected,
                'neq' => $actual !== $expected,
                'contains' => stripos($actual, $expected) !== false,
                'not_contains' => stripos($actual, $expected) === false,
                'is_empty' => trim($actual) === '',
                'not_empty' => trim($actual) !== '',
                default => false,
            };
            if ($match && in_array($rule['severity'] ?? '', ['warning', 'critical'], true)) return true;
        }
        if (!is_numeric($value)) return false;
        return (($answer['alarm_min'] ?? null) !== null && $value < $answer['alarm_min'])
            || (($answer['alarm_max'] ?? null) !== null && $value > $answer['alarm_max'])
            || (($answer['warning_min'] ?? null) !== null && $value < $answer['warning_min'])
            || (($answer['warning_max'] ?? null) !== null && $value > $answer['warning_max']);
    })->count());
@endphp
<div class="summary"><b>Genel durum:</b> {{ $submitted->count() }} tamamlandı · {{ $missing->count() }} eksik zorunlu form · {{ $riskCount }} riskli cevap · Zorunlu tamamlanma {{ $required->count() ? round($submitted->filter(fn ($form) => ($form['form_mode'] ?? 'required') !== 'optional')->count() / $required->count() * 100) : 0 }}%</div>
@foreach($branches as $branch)
    @php
        $branchForms = collect($branch['forms']);
        $branchRequired = $branchForms->filter(fn ($form) => ($form['form_mode'] ?? 'required') !== 'optional');
        $branchDone = $branchRequired->filter(fn ($form) => !empty($form['submission']))->count();
    @endphp
    <h2>{{ $branch['branch'] }}</h2>
    <div class="branch-meta">{{ $branchDone }} / {{ $branchRequired->count() }} zorunlu form tamamlandı · {{ $branchRequired->count() ? round($branchDone / $branchRequired->count() * 100) : 0 }}% · {{ $branchForms->filter(fn ($form) => ($form['form_mode'] ?? 'required') === 'optional')->count() }} serbest form</div>
    @foreach($branchForms->filter(fn ($form) => !empty($form['submission'])) as $form)
        @php $submission = $form['submission']; $answers = collect($submission['answer_rows'] ?? []); @endphp
        <div class="form">
            <table class="form-head"><tr><td><div class="form-title">{{ $form['title'] }}</div><span class="tag">{{ ($form['form_mode'] ?? 'required') === 'optional' ? 'Serbest' : 'Zorunlu' }}</span><span class="tag">{{ $submission['shift'] ?? ($shift ?? 'Vardiya belirtilmedi') }}</span></td><td><span class="ok"><b>Tamamlandı</b></span><br>Gönderen: {{ $submission['user'] ?? 'Bilinmiyor' }}<br>Gönderim: {{ $submission['submitted_at'] ?? 'Saat bilgisi yok' }}<br>Cevaplanan: {{ $answers->filter(fn ($answer) => ($answer['value'] ?? null) !== null && ($answer['value'] ?? '') !== '')->count() }} / {{ $answers->count() }}</td></tr></table>
            <table class="answer-table"><thead><tr><th style="width:28%">Soru</th><th style="width:24%">Cevap</th><th style="width:18%">Değerlendirme</th><th>Açıklama / ölçüm şekli</th></tr></thead><tbody>
            @foreach($answers as $answer)
                @php
                    $value = $answer['value'] ?? null;
                    $display = $value === null || $value === '' ? 'Cevap yok' : (is_bool($value) ? ($value ? 'Evet' : 'Hayır') : (is_array($value) ? implode(', ', $value) : (string)$value));
                    $matched = collect($answer['rules'] ?? [])->first(function ($rule) use ($value) {
                        if ($value === null || $value === '') return false;
                        $actual = is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE);
                        $expected = (string)($rule['value'] ?? '');
                        $match = match ($rule['operator'] ?? '') {
                            'gt' => is_numeric($actual) && is_numeric($expected) && (float)$actual > (float)$expected,
                            'gte' => is_numeric($actual) && is_numeric($expected) && (float)$actual >= (float)$expected,
                            'lt' => is_numeric($actual) && is_numeric($expected) && (float)$actual < (float)$expected,
                            'lte' => is_numeric($actual) && is_numeric($expected) && (float)$actual <= (float)$expected,
                            'eq' => $actual === $expected,
                            'neq' => $actual !== $expected,
                            'contains' => stripos($actual, $expected) !== false,
                            'not_contains' => stripos($actual, $expected) === false,
                            'is_empty' => trim($actual) === '',
                            'not_empty' => trim($actual) !== '',
                            default => false,
                        };
                        return $match && in_array($rule['severity'] ?? '', ['warning', 'critical'], true);
                    });
                    $critical = ($matched['severity'] ?? '') === 'critical' || (is_numeric($value) && ((($answer['alarm_min'] ?? null) !== null && $value < $answer['alarm_min']) || (($answer['alarm_max'] ?? null) !== null && $value > $answer['alarm_max'])));
                    $warning = !$critical && (($matched['severity'] ?? '') === 'warning' || (is_numeric($value) && ((($answer['warning_min'] ?? null) !== null && $value < $answer['warning_min']) || (($answer['warning_max'] ?? null) !== null && $value > $answer['warning_max']))));
                @endphp
                <tr><td class="answer-label">{{ $answer['label'] }}</td><td>{{ $display }}{{ !empty($answer['unit']) ? ' '.$answer['unit'] : '' }}</td><td>@if($critical)<span class="risk">{{ $matched['name'] ?? 'Kritik' }}@elseif($warning)<span class="warning">{{ $matched['name'] ?? 'Uyarı' }}@elseif($matched)<span>{{ $matched['name'] }}@else—@endif</span>@if(($critical || $warning) && (!empty($matched['action']) || !empty($answer['corrective_action'])))<br>{{ $matched['action'] ?? $answer['corrective_action'] }}@endif</td><td>@if(!empty($answer['measurement_method']))<div>Ölçüm şekli: {{ $answer['measurement_method'] }}</div>@endif @if(!empty($answer['note']))<div class="note">Açıklama: {{ $answer['note'] }}</div>@endif @if(empty($answer['measurement_method']) && empty($answer['note']))—@endif</td></tr>
            @endforeach
            </tbody></table>
            @if(count($form['submission_history'] ?? []) > 1)
                <div class="section-title">Önceki gönderimler ({{ count($form['submission_history']) - 1 }})</div>
                @foreach(collect($form['submission_history'])->slice(0, -1)->reverse() as $previous)
                    @php $previousAnswers = collect($previous['answer_rows'] ?? []); @endphp
                    <div class="branch-meta">{{ $previous['user'] ?? 'Kullanıcı bilgisi yok' }} · {{ $previous['submitted_at'] ?? 'Gönderim saati yok' }} · {{ $previousAnswers->filter(fn ($answer) => ($answer['value'] ?? null) !== null && ($answer['value'] ?? '') !== '')->count() }} / {{ $previousAnswers->count() }} cevap</div>
                    <table class="answer-table"><thead><tr><th style="width:28%">Soru</th><th style="width:24%">Cevap</th><th>Açıklama / ölçüm şekli</th></tr></thead><tbody>
                    @foreach($previousAnswers as $answer)
                        @php $value = $answer['value'] ?? null; $display = $value === null || $value === '' ? 'Cevap yok' : (is_bool($value) ? ($value ? 'Evet' : 'Hayır') : (is_array($value) ? implode(', ', $value) : (string)$value)); @endphp
                        <tr><td class="answer-label">{{ $answer['label'] }}</td><td>{{ $display }}{{ !empty($answer['unit']) ? ' '.$answer['unit'] : '' }}</td><td>@if(!empty($answer['measurement_method']))Ölçüm şekli: {{ $answer['measurement_method'] }}@endif @if(!empty($answer['note']))<div class="note">Açıklama: {{ $answer['note'] }}</div>@endif @if(empty($answer['measurement_method']) && empty($answer['note']))—@endif</td></tr>
                    @endforeach
                    </tbody></table>
                @endforeach
            @endif
        </div>
    @endforeach
    <div class="section-title">Eksik zorunlu formlar</div>
    @forelse($branchForms->filter(fn ($form) => ($form['form_mode'] ?? 'required') !== 'optional' && empty($form['submission'])) as $form)
        <div class="missing-form"><b>{{ $form['title'] }}</b><span>Henüz gönderilmedi</span></div>
    @empty
        <div class="muted">Eksik zorunlu form yok.</div>
    @endforelse
    @if($branchForms->contains(fn ($form) => ($form['form_mode'] ?? 'required') === 'optional'))
        <div class="section-title">Serbest formlar</div>
        @foreach($branchForms->filter(fn ($form) => ($form['form_mode'] ?? 'required') === 'optional') as $form)
            <div class="missing-form"><b>{{ $form['title'] }}</b><span>{{ !empty($form['submission']) ? 'Tamamlandı' : 'Başlatılmadı' }}</span></div>
        @endforeach
    @endif
@endforeach
<div class="footer">Oluşturulma zamanı: {{ now()->format('d.m.Y H:i') }} · Q Testo</div>
</body>
</html>
