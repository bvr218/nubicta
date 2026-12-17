@php($m = fn ($v) => \App\Mail\TaxReserveWeeklyMail::money((float) $v))
<!DOCTYPE html>
<html lang="es">
<body style="margin:0;background:#f5f6f7;font-family:Arial,Helvetica,sans-serif;color:#1f2933">
<div style="max-width:560px;margin:0 auto;padding:16px">
    <div style="background:#0275b3;color:#fff;padding:14px 18px;border-radius:6px 6px 0 0;font-size:15px;font-weight:bold">Reserva de impuestos · {{ $company->business_name }}</div>
    <div style="background:#fff;padding:18px;border-radius:0 0 6px 6px">
        @if ($s['urgent'])
            <div style="background:#fdecea;color:#c62828;border:1px solid #c62828;border-radius:4px;padding:8px 10px;font-weight:bold;font-size:13px;margin-bottom:12px">URGENTE: hay un vencimiento cercano o vencido y falta plata en la reserva.</div>
        @endif
        @if ($s['missing'] > 0)
            <div style="font-size:14px;color:#52606d">Esta semana separa</div>
            <div style="font-size:30px;font-weight:bold;color:{{ $s['urgent'] ? '#c62828' : '#0275b3' }}">{{ $m($s['missing']) }}</div>
        @else
            <div style="font-size:22px;font-weight:bold;color:#008a5c">Vas al día: la reserva cubre lo que se debe a la DIAN.</div>
        @endif
        <table style="width:100%;border-collapse:collapse;margin-top:14px;font-size:13px">
            @foreach ($s['obligations'] as $o)
                <tr><td style="padding:6px 0;border-bottom:1px solid #eee">{{ $o['label'] }} por pagar @if ($o['due_date'])<br><span style="color:#7b8794;font-size:12px">{{ $o['due_label'] }} · @if ($o['days_left'] < 0)<b style="color:#c62828">venció el {{ \Illuminate\Support\Carbon::parse($o['due_date'])->format('d/m/Y') }} (hace {{ -$o['days_left'] }} días)</b>@else vence {{ \Illuminate\Support\Carbon::parse($o['due_date'])->format('d/m/Y') }} ({{ $o['days_left'] }} días)@endif</span>@endif</td>
                    <td style="padding:6px 0;border-bottom:1px solid #eee;text-align:right">{{ $m($o['owed']) }}</td></tr>
            @endforeach
            <tr><td style="padding:6px 0;font-weight:bold">Total a tener</td><td style="padding:6px 0;text-align:right;font-weight:bold">{{ $m($s['total']) }}</td></tr>
            <tr><td style="padding:6px 0">En la reserva</td><td style="padding:6px 0;text-align:right">{{ $m($s['reserve']) }}</td></tr>
            <tr><td style="padding:6px 0;font-weight:bold">Falta</td><td style="padding:6px 0;text-align:right;font-weight:bold">{{ $m($s['missing']) }}</td></tr>
        </table>
        @if ($s['vat_projection'] !== null)
            <p style="font-size:12.5px;color:#52606d">IVA del periodo estimado al cierre, al ritmo actual: <b>{{ $m($s['vat_projection']) }}</b>.</p>
        @endif
        @if (! $s['reserve_accounts'])
            <p style="font-size:12.5px;color:#7a4f00">Aún no hay cuenta de reserva marcada en nubicta.</p>
        @endif
        <p style="font-size:12px;color:#7b8794">Bancos contabilizados hasta {{ $s['last_bank_date'] ? \Illuminate\Support\Carbon::parse($s['last_bank_date'])->format('d/m/Y') : '—' }}. Cuando transfieras a la reserva, regístralo con «Ya separé».</p>
        <p style="margin-top:14px"><a href="{{ $url }}" style="background:#0275b3;color:#fff;text-decoration:none;padding:9px 14px;border-radius:4px;font-size:13px">Ver la reserva en nubicta</a></p>
    </div>
</div>
</body>
</html>
