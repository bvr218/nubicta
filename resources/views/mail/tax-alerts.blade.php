@php($fmt = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 0, ',', '.'))
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f3f6f9;font-family:Arial,Helvetica,sans-serif;color:#222">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6f9"><tr><td align="center" style="padding:16px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;background:#fff;border-radius:8px">
<tr><td style="padding:18px 20px;background:#0275b3;color:#fff;border-radius:8px 8px 0 0">
    <div style="font-size:18px;font-weight:bold">Vencimientos tributarios</div>
    <div style="font-size:13px;opacity:.9">{{ $company->business_name }} · NIT {{ $company->nit }}</div>
</td></tr>
@foreach ($items as $it)
@php($d = $it['d'])
<tr><td style="padding:16px 20px;border-bottom:1px solid #e5e9ed">
    <div style="font-size:15px;font-weight:bold">{{ $d->label }}</div>
    <div style="margin-top:4px;font-size:13px">
        Vence el <b>{{ $d->due_date->copy()->locale('es')->translatedFormat('l j \d\e F \d\e Y') }}</b>
        @if ($it['left'] < 0)
            · <span style="color:#c62828;font-weight:bold">venció hace {{ -$it['left'] }} día(s) y no está marcado como presentado</span>
        @elseif ($it['left'] === 0)
            · <span style="color:#c62828;font-weight:bold">vence HOY</span>
        @else
            · faltan <b>{{ $it['left'] }}</b> día(s)
        @endif
        @unless ($d->confirmed)
            <br><span style="color:#a86b00">Fecha sugerida por nubicta: confírmala con el calendario oficial de la DIAN.</span>
        @endunless
    </div>
    @if ($it['check'])
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:10px;font-size:12px;border-collapse:collapse">
            <tr style="background:#f5f6f7"><th align="left" style="padding:6px">Cuadre del periodo</th><th align="right" style="padding:6px">Documentos</th><th align="right" style="padding:6px">Contabilidad</th><th align="right" style="padding:6px">Estado</th></tr>
            @foreach ($it['check']['rows'] as $r)
                <tr><td style="padding:6px;border-top:1px solid #eee">{{ $r['concept'] }}</td>
                    <td align="right" style="padding:6px;border-top:1px solid #eee">{{ $loop->last ? $r['documents'] : $fmt($r['documents']) }}</td>
                    <td align="right" style="padding:6px;border-top:1px solid #eee">{{ $loop->last ? $r['ledger'] : $fmt($r['ledger']) }}</td>
                    <td align="right" style="padding:6px;border-top:1px solid #eee;color:{{ $r['ok'] ? '#008a5c' : '#c62828' }};font-weight:bold">{{ $r['ok'] ? 'Cuadra' : 'Revisar' }}</td></tr>
            @endforeach
        </table>
        @if (count($it['check']['unregistered']))
            <div style="margin-top:6px;font-size:12px;color:#c62828">{{ count($it['check']['unregistered']) }} factura(s) de proveedores están en la DIAN y no en la contabilidad.</div>
        @endif
        @if (! $it['check']['statements'])
            <div style="margin-top:4px;font-size:12px;color:#a86b00">No se ha cargado el extracto bancario de este periodo para conciliar.</div>
        @endif
    @endif
</td></tr>
@endforeach
<tr><td style="padding:18px 20px" align="center">
    <a href="{{ $url }}" style="display:inline-block;background:#0275b3;color:#fff;text-decoration:none;padding:10px 18px;border-radius:6px;font-size:14px;font-weight:bold">Abrir Cumplimiento tributario</a>
    <div style="margin-top:12px;font-size:11px;color:#777">Cuando presentes una declaración, márcala como presentada en nubicta y anota los valores declarados para que el cuadre los compare.</div>
</td></tr>
</table></td></tr></table>
</body></html>
