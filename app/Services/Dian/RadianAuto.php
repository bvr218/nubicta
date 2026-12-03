<?php

namespace App\Services\Dian;

use App\Models\DianInboxDocument;
use App\Models\RadianEvent;
use App\Services\Purchases\PurchaseInbox;
use App\Services\Sales\CollectionAutomation;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Acuses RADIAN automáticos para las facturas de proveedores A CRÉDITO que llegan a la Bandeja DIAN:
 * 030 (acuse de recibo de la factura) y, si se configura, 032 (recibo del bien o servicio). Son el soporte que pide el
 * art. 616-1 del E.T. para costos e IVA descontable en compras a crédito. La aceptación (033) o el reclamo (031) siguen
 * siendo manuales. Apagado por defecto: envía documentos a la DIAN.
 */
class RadianAuto
{
    /** @return array{sent:int, skipped:int, errors:list<string>} */
    public function run(?Carbon $today = null): array
    {
        $s = CollectionAutomation::settings('cumplimiento');
        $result = ['sent' => 0, 'skipped' => 0, 'errors' => []];
        if (! ($s['radian_auto'] ?? false)) {
            return $result;
        }
        $receiver = ['first_name' => trim((string) ($s['radian_first_name'] ?? '')), 'last_name' => trim((string) ($s['radian_last_name'] ?? '')),
            'id_type' => (string) ($s['radian_id_type'] ?? '13'), 'id_number' => trim((string) ($s['radian_id_number'] ?? '')),
            'job' => trim((string) ($s['radian_job'] ?? '')), 'department' => trim((string) ($s['radian_department'] ?? '')), 'remember' => false];
        if ($receiver['first_name'] === '' || $receiver['last_name'] === '' || $receiver['id_number'] === '') {
            $result['errors'][] = 'Faltan los datos de la persona que recibe las facturas (Configuración > Cumplimiento tributario).';

            return $result;
        }
        $since = ($today ?? now())->copy()->subDays((int) ($s['radian_days'] ?? 30))->toDateString();
        $done = RadianEvent::query()->pluck('cufe')->flip();
        $docs = DianInboxDocument::query()->where('document_class', 'FC')->where('issue_date', '>=', $since)->orderBy('issue_date')->get();
        $inbox = app(PurchaseInbox::class);
        foreach ($docs as $doc) {
            if (isset($done[$doc->cufe])) {
                continue;
            }
            try {
                $d = $inbox->parse($doc);
            } catch (Throwable $e) {
                $result['errors'][] = "{$doc->number}: no se pudo leer el XML ({$e->getMessage()})";

                continue;
            }
            if (($d['payment_means'] ?? '1') !== '2') {
                $result['skipped']++;

                continue;
            }
            $event = RadianEvent::create([
                'registered_at' => now()->toDateString(), 'cufe' => $doc->cufe,
                'supplier_nit' => $d['supplier']['nit'] ?? $doc->supplier_nit, 'supplier_dv' => $d['supplier']['dv'] ?? null,
                'supplier_name' => $d['supplier']['name'] ?? $doc->supplier_name, 'document_number' => $d['number'] ?? $doc->number,
                'payment_means' => '2', 'invoice_date' => $d['date'] ?? $doc->issue_date,
                'purchase_document_id' => $doc->purchase_document_id ?: null,
                'reception_status' => 'Pendiente', 'goods_status' => 'Pendiente', 'acceptance_status' => 'Pendiente',
                'receiver' => $receiver, 'events' => [], 'finished' => false, 'message' => 'Registrado automáticamente desde la Bandeja DIAN.',
            ]);
            foreach (($s['radian_goods'] ?? true) ? ['030' => 'reception_status', '032' => 'goods_status'] : ['030' => 'reception_status'] as $code => $column) {
                if (! $this->send($event, $code, $column)) {
                    $result['errors'][] = "{$event->document_number} ({$event->supplier_name}): evento $code rechazado: {$event->message}";

                    break;
                }
                $result['sent']++;
            }
        }

        return $result;
    }

    private function send(RadianEvent $event, string $code, string $column): bool
    {
        try {
            $r = DianService::forCurrent()->sendRadianEvent($event, $code);
        } catch (Throwable $e) {
            $event->update(['message' => $e->getMessage()]);

            return false;
        }
        $event->update([
            $column => $r['valid'] ? 'Validado' : 'Rechazado',
            'events' => [...($event->events ?? []), ['code' => $code, 'number' => $r['number'], 'cude' => $r['cude'], 'valid' => $r['valid'], 'message' => $r['message'], 'path' => $r['path'], 'at' => now()->toIso8601String()]],
            'message' => $r['valid'] ? $event->message : $r['message'],
        ]);

        return (bool) $r['valid'];
    }
}
