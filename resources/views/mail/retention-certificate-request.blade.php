@php($fmt = fn ($v) => '$'.number_format((float) $v, 0, ',', '.'))
@php($name = $company?->business_name ?: trim("{$company?->first_name} {$company?->last_name}"))
@php($nit = trim($company?->nit.($company?->dv !== null && $company?->dv !== '' ? '-'.$company->dv : '')))
@php($text = strtr($body, ['{cliente}' => $row['name'], '{anio}' => (string) $year, '{empresa}' => $name, '{nit}' => $nit]))
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f3f6f9;font-family:Arial,Helvetica,sans-serif;color:#222">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6f9"><tr><td align="center" style="padding:16px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;background:#fff;border-radius:8px">
<tr><td style="padding:18px 20px;background:#0275b3;color:#fff;border-radius:8px 8px 0 0">
    <div style="font-size:18px;font-weight:bold">Solicitud de certificado de retención {{ $year }}</div>
    <div style="font-size:13px;opacity:.9">{{ $name }} · NIT {{ $nit }}</div>
</td></tr>
<tr><td style="padding:18px 20px;font-size:14px;line-height:1.5">
    {!! nl2br(e($text)) !!}
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:14px;font-size:13px;border-collapse:collapse">
        <tr style="background:#f5f6f7"><th align="left" style="padding:7px">Concepto</th><th align="right" style="padding:7px">Base</th><th align="right" style="padding:7px">Valor retenido</th></tr>
        @foreach (\App\Services\Accounting\ReceivedWithholdings::LABELS as $k => $label)
            @if ($row[$k] >= 1)
                <tr><td style="padding:7px;border-top:1px solid #eee">{{ $label }}</td>
                    <td align="right" style="padding:7px;border-top:1px solid #eee">{{ $row['base_'.$k] >= 1 ? $fmt($row['base_'.$k]) : '—' }}</td>
                    <td align="right" style="padding:7px;border-top:1px solid #eee">{{ $fmt($row[$k]) }}</td></tr>
            @endif
        @endforeach
        <tr><td style="padding:7px;border-top:2px solid #ccc;font-weight:bold">Total retenido</td><td style="border-top:2px solid #ccc"></td>
            <td align="right" style="padding:7px;border-top:2px solid #ccc;font-weight:bold">{{ $fmt($row['total']) }}</td></tr>
    </table>
    <p style="margin-top:14px;font-size:12px;color:#666">Valores según nuestros registros contables del año {{ $year }}. Si encuentra alguna diferencia, por favor indíquenosla al responder este correo.</p>
</td></tr>
</table></td></tr></table>
</body></html>
