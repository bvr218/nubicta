<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f3f6f9;font-family:Arial,Helvetica,sans-serif;color:#222">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f6f9"><tr><td align="center" style="padding:16px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border-radius:8px">
<tr><td style="padding:18px 20px;background:#0275b3;color:#fff;border-radius:8px 8px 0 0">
    <div style="font-size:18px;font-weight:bold">Solicitud de permiso</div>
    <div style="font-size:13px;opacity:.9">{{ config('app.name') }}</div>
</td></tr>
<tr><td style="padding:20px">
    <p style="margin:0 0 12px;font-size:15px;line-height:1.5">
        <b>{{ $requesterName }}</b> necesita el permiso para
        <b>{{ $actionLabel }}</b> en <b>{{ $moduleLabel }}</b> y te pide que se lo actives.
    </p>
    <p style="margin:0 0 12px;font-size:13px;color:#555">Lo intentó desde: {{ $screenUrl ?? 'la API' }}</p>
    <p style="margin:0 0 4px;font-size:13px;color:#555">
        Solo tú (administrador) puedes activarlo. Abre el perfil del usuario, marca el permiso y guarda.
    </p>
</td></tr>
@if ($roleEditUrl)
<tr><td style="padding:0 20px 22px" align="center">
    <a href="{{ $roleEditUrl }}" style="display:inline-block;background:#0275b3;color:#fff;text-decoration:none;padding:11px 20px;border-radius:6px;font-size:14px;font-weight:bold">Activar permiso</a>
</td></tr>
@endif
<tr><td style="padding:14px 20px;border-top:1px solid #e5e9ed;font-size:11px;color:#777">
    Recibes este correo porque eres administrador de la empresa en {{ config('app.name') }}.
</td></tr>
</table></td></tr></table>
</body></html>
