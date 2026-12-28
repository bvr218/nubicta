<?php

namespace App\Services\Purchases;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ContactPerson;
use App\Models\DocumentType;
use App\Models\DianInboxDocument;
use App\Models\DianInboxSync;
use App\Models\PurchaseDocument;
use App\Models\Tax;
use App\Services\Mail\CompanyMailer;
use App\Services\Mail\ImapMailbox;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Bandeja DIAN (Causacion automatica): recibe las facturas electronicas de los proveedores desde el buzon de recepcion
 * (IMAP) o desde un XML/ZIP cargado, y las deja listas para causarlas como factura de compra.
 */
class PurchaseInbox
{
    private const MAX_MESSAGES = 50;

    private const FIRST_SYNC_DAYS = 90;

    public function __construct(private readonly SupplierInvoiceParser $parser, private readonly InvoiceProductMatcher $matcher) {}

    public function sync(): DianInboxSync
    {
        $s = CompanyMailer::settings(CurrentCompany::id());
        if (blank($s['imap_host'] ?? null) || blank($s['imap_username'] ?? null) || blank($s['imap_password'] ?? null)) {
            return $this->log('Fallida', 0, 'Configura el buzón de recepción de facturas en Configuración > Desbloqueo de correos > Buzón de recepción de facturas de proveedores (IMAP).');
        }
        $box = new ImapMailbox($s['imap_host'], (int) ($s['imap_port'] ?? 993), (string) ($s['imap_encryption'] ?? 'ssl'));
        $received = 0;
        $notes = [];
        try {
            $box->connect($s['imap_username'], $s['imap_password']);
            $validity = $box->select(filled($s['imap_folder'] ?? null) ? $s['imap_folder'] : 'INBOX');
            $state = json_decode((string) DB::table('app_settings')->where('company_id', CurrentCompany::id())->where('key', 'imap_state')->value('value'), true) ?: [];
            $last = ($state['validity'] ?? null) === $validity ? (int) ($state['last_uid'] ?? 0) : 0;
            $criteria = $last ? 'UID '.($last + 1).':*' : 'SINCE '.now()->subDays(self::FIRST_SYNC_DAYS)->format('d-M-Y');
            if (str_contains(strtolower($s['imap_host']), 'gmail')) {
                $criteria .= ' X-GM-RAW "has:attachment (filename:zip OR filename:xml)"';
            }
            $uids = array_values(array_filter($box->search($criteria), fn ($uid) => $uid > $last));
            sort($uids);
            foreach (array_slice($uids, 0, self::MAX_MESSAGES) as $uid) {
                $raw = $box->fetch($uid);
                foreach (ImapMailbox::attachments($raw) as $file) {
                    $xmls = $file['name'] && str_ends_with(strtolower($file['name']), '.zip') ? $this->parser->xmlsFromZip($file['content']) : [$file['content']];
                    foreach ($xmls as $xml) {
                        try {
                            $received += $this->ingest($xml, 'correo', ImapMailbox::sender($raw)) ? 1 : 0;
                        } catch (RuntimeException $e) {
                            $notes[] = $file['name'].': '.$e->getMessage();
                        }
                    }
                }
                $last = $uid;
            }
            DB::table('app_settings')->updateOrInsert(['company_id' => CurrentCompany::id(), 'key' => 'imap_state'],
                ['value' => json_encode(['validity' => $validity, 'last_uid' => $last]), 'updated_at' => now()]);
        } catch (Throwable $e) {
            $box->logout();

            return $this->log('Fallida', $received, mb_substr($e->getMessage(), 0, 900));
        }
        $box->logout();

        return $this->log('Exitosa', $received, $notes ? mb_substr(implode(' | ', array_unique($notes)), 0, 900) : null);
    }

    /** Registra una factura recibida; devuelve null si ya estaba o si es un ApplicationResponse u otro XML. */
    public function ingest(string $xml, string $source, ?string $from = null): ?DianInboxDocument
    {
        $root = @simplexml_load_string(trim($xml), 'SimpleXMLElement', LIBXML_NONET);
        if ($root === false || ! in_array($root->getName(), ['AttachedDocument', 'Invoice', 'CreditNote', 'DebitNote'], true)) {
            return null;
        }
        $data = $this->parser->parse($xml);
        if (! in_array($data['document_class'], ['FC', 'DS', 'NC', 'ND', 'NA'], true)) {
            return null;
        }
        if (blank($data['cufe'])) {
            throw new RuntimeException('La factura no tiene CUFE');
        }
        $companyNit = preg_replace('/\D/', '', (string) Company::query()->find(CurrentCompany::id())?->nit);
        if ($companyNit === '') {
            throw new RuntimeException('Configura el NIT de la empresa antes de importar documentos DIAN.');
        }
        if (preg_replace('/\D/', '', $data['customer']['nit']) !== $companyNit) {
            return null;
        }
        if (blank($data['supplier']['nit'])) {
            throw new RuntimeException("El documento {$data['number']} no incluye el NIT del proveedor.");
        }
        if (in_array($data['document_class'], ['NC', 'ND', 'NA'], true) && blank($data['related_cufe'])) {
            throw new RuntimeException("La nota {$data['number']} no incluye el CUFE/CUDE del documento que modifica.");
        }
        if ($existing = DianInboxDocument::query()->where('cufe', $data['cufe'])->first()) {
            $legacyNote = in_array($data['document_class'], ['NC', 'ND', 'NA'], true) && blank($existing->related_cufe);
            if ($existing->document_class !== $data['document_class'] || blank($existing->related_cufe) && filled($data['related_cufe'])) {
                $existing->update([
                    'kind' => $data['kind'], 'document_class' => $data['document_class'],
                    'related_cufe' => $data['related_cufe'] ?: null,
                    ...($legacyNote ? ['status' => 'Pendiente', 'purchase_document_id' => null] : []),
                ]);
            }

            return $source === 'archivo' ? $existing : null;
        }
        $path = 'dian/recibidos/'.CurrentCompany::id().'/'.Str::uuid().'.xml';
        Storage::disk('local')->put($path, $xml);

        $purchase = in_array($data['document_class'], ['FC', 'DS'], true)
            ? $this->existingPurchase((string) $data['supplier']['nit'], (string) $data['number'])
            : null;

        return DianInboxDocument::create([
            'cufe' => $data['cufe'], 'kind' => $data['kind'], 'document_class' => $data['document_class'], 'related_cufe' => $data['related_cufe'] ?: null,
            'number' => $data['number'], 'issue_date' => $data['date'] ?: null,
            'supplier_nit' => $data['supplier']['nit'], 'supplier_name' => $data['supplier']['name'], 'total' => $data['totals']['total'],
            'status' => $purchase ? 'Causada' : 'Pendiente', 'purchase_document_id' => $purchase, 'xml_path' => $path, 'source' => $source, 'received_from' => $from,
        ]);
    }

    /** Factura de compra ya registrada (p. ej. importada de Siigo) con el mismo proveedor y numero. */
    public function existingPurchase(string $supplierNit, string $number): ?int
    {
        $contacts = Contact::query()->where('identification', preg_replace('/\D/', '', $supplierNit))->pluck('id');
        if ($contacts->isEmpty() || $number === '') {
            return null;
        }
        preg_match('/^(.*?)(\d+)$/', $number, $m);

        return PurchaseDocument::query()->whereIn('contact_id', $contacts)->whereIn('type', ['FC', 'DS'])
            ->where('status', '!=', 'annulled')
            ->where(fn ($q) => $q->whereRaw("CONCAT(COALESCE(supplier_prefix, ''), supplier_number) = ?", [$number])
                ->when($m, fn ($w) => $w->orWhere(fn ($x) => $x->where('supplier_number', ltrim($m[2], '0') ?: '0')->whereIn('supplier_prefix', [$m[1], ''])->orWhereNull('supplier_prefix')->where('supplier_number', $m[2]))))
            ->value('id');
    }

    public function parse(DianInboxDocument $doc): array
    {
        return $this->parser->parse((string) Storage::disk('local')->get($doc->xml_path));
    }

    /** Datos iniciales del formulario de factura de compra; crea el proveedor si aun no existe. */
    public function initial(DianInboxDocument $doc): array
    {
        $data = $this->parse($doc);
        $s = $data['supplier'];
        $contact = Contact::query()->where('identification', $s['nit'])->first();
        if (! $contact) {
            $contact = Contact::create([
                'is_supplier' => true, 'person_type' => $s['person_type'], 'identification_type' => $s['id_type'] ?: '31',
                'identification' => $s['nit'], 'dv' => $s['dv'] !== '' ? substr($s['dv'], 0, 1) : null,
                'first_name' => $s['person_type'] === 'natural' ? $s['name'] : null,
                'business_name' => $s['person_type'] === 'juridica' ? $s['name'] : null,
                'email' => $s['email'] ?: null, 'phone' => $s['phone'] ?: null, 'address' => $s['address'] ?: null,
                'municipality_code' => strlen($s['municipality_code']) === 5 ? $s['municipality_code'] : null,
                'department_code' => strlen($s['municipality_code']) === 5 ? substr($s['municipality_code'], 0, 2) : null,
                'vat_responsible' => $s['vat'],
            ]);
        } elseif (! $contact->is_supplier) {
            $contact->update(['is_supplier' => true]);
        }

        $taxes = Tax::query()->where('active', true)->where('fixed_value', false)->whereIn('type', ['IVA', 'Impoconsumo'])->get(['id', 'type', 'percentage']);
        $matches = $this->matcher->suggestions($doc, $data);
        $taxWarnings = [];
        $items = collect($data['lines'])->map(function ($l, $i) use ($taxes, $matches, &$taxWarnings) {
            [$price, $discount] = $this->linePrice($l);
            $taxType = match ($l['tax_scheme']) {
                Tax::TYPES['IVA'] => 'IVA',
                Tax::TYPES['Impoconsumo'] => 'Impoconsumo',
                default => null,
            };
            $tax = $l['tax_percent'] > 0 && $taxType
                ? $taxes->first(fn ($t) => $t->type === $taxType && abs((float) $t->percentage - $l['tax_percent']) < 0.01)
                : null;
            if (($l['tax_percent'] > 0 || $l['tax'] > 0) && ! $tax) {
                $code = $l['tax_scheme'] ?: 'no indicado';
                $taxWarnings[] = 'Ítem '.($i + 1).": no se encontró un impuesto activo para el código DIAN {$code} y tarifa {$l['tax_percent']} %. Selecciónalo manualmente.";
            }

            return [
                'type' => 'Producto', 'item_id' => $matches[$i]['product_id'] ?? null, 'label' => $matches[$i]['label'] ?? '',
                'description' => $l['description'], 'quantity' => $l['quantity'], 'price' => $price, 'discount' => $discount,
                'tax_id' => $tax?->id,
                'withholding_id' => null,
            ];
        })->all();
        // Impuestos adicionales de un ítem que el comprador no descuenta (INC de telefonía, etc.): renglón aparte sin
        // impuesto, para que el total cuadre con la factura; la cuenta la elige quien causa (la misma del gasto).
        $expanded = [];
        foreach ($items as $i => $item) {
            $expanded[] = $item;
            foreach ($data['lines'][$i]['extra_taxes'] ?? [] as $extra) {
                $label = in_array($extra['scheme'], [Tax::TYPES['Impoconsumo'], '04'], true) ? 'Impuesto al consumo' : ($extra['name'] ?: 'Impuesto '.$extra['scheme']);
                $percent = rtrim(rtrim(number_format((float) $extra['percent'], 2, '.', ''), '0'), '.');
                $expanded[] = [
                    'type' => 'Cuenta contable', 'item_id' => null, 'label' => '',
                    'description' => "{$label} {$percent} % no descontable - {$data['lines'][$i]['description']}",
                    'quantity' => 1, 'price' => round((float) $extra['amount'], 2), 'discount' => 0, 'tax_id' => null, 'withholding_id' => null,
                ];
                $taxWarnings[] = 'Ítem '.count($expanded).": {$label} {$percent} % (\$".number_format((float) $extra['amount'], 0, ',', '.')
                    .') del ítem '.($i + 1).' va como renglón aparte sin IVA: elige la misma cuenta del gasto o costo del ítem '.($i + 1).'.';
            }
        }
        $items = $expanded;
        $this->checkTotal($data, $items, $taxes, $taxWarnings);
        if ($data['totals']['rounding'] != 0.0) {
            $items[] = [
                'type' => 'Cuenta contable', 'item_id' => null, 'label' => '', 'description' => 'Ajuste por redondeo',
                'quantity' => 1, 'price' => $data['totals']['rounding'], 'discount' => 0,
                'tax_id' => null, 'withholding_id' => null, 'tax_code' => $data['totals']['rounding'] < 0 ? 'ZZ' : null, 'is_rounding' => true,
            ];
        }
        preg_match('/^([A-Za-z]*)(.*)$/', $data['number'], $m);
        $isNote = in_array($doc->document_class, ['NC', 'ND', 'NA'], true);
        $credit = $data['payment_means'] === '2';
        $relatedPurchase = null;
        if ($isNote) {
            if (! $this->canCause($doc)) {
                throw new RuntimeException('Primero debes causar la factura o documento soporte que modifica esta nota.');
            }
            $relatedInbox = DianInboxDocument::query()->where('cufe', $doc->related_cufe)->firstOrFail();
            $relatedPurchase = PurchaseDocument::query()->findOrFail($relatedInbox->purchase_document_id);
        }
        $purchaseType = $doc->document_class;

        return [
            'inbox_id' => $doc->id, 'date' => $data['date'] ?: now()->toDateString(),
            'document_type' => $this->documentType($contact->id, $purchaseType),
            'contact_id' => $contact->id, 'contact_label' => "{$contact->identification} - {$contact->name}",
            'related_id' => $relatedPurchase?->id,
            'related_label' => $relatedPurchase ? "{$relatedPurchase->name} - {$contact->name}" : null,
            'person_id' => ContactPerson::query()->where('contact_id', $contact->id)->orderBy('id')->value('id'),
            'supplier_prefix' => $m[1] ?? '', 'supplier_number' => $m[2] ?? $data['number'],
            'items' => $items, 'import_tax_warnings' => $taxWarnings,
            'credit' => $credit, 'due_date' => $credit ? ($data['due_date'] ?: $data['date']) : null, 'payments' => [],
            'observations' => "{$data['kind']} {$data['number']} - CUFE/CUDE {$data['cufe']}",
        ];
    }

    /** Avisa si lo que se va a causar no suma lo mismo que la factura (base + impuestos + redondeo; cargos como la propina no se importan). */
    private function checkTotal(array $data, array $items, $taxes, array &$warnings): void
    {
        $total = $data['totals']['total'] ?? null;
        if ($total === null || (float) $total <= 0) {
            return;
        }
        $sum = 0.0;
        foreach ($items as $i => $item) {
            $base = (float) $item['price'] * (float) $item['quantity'] - (float) $item['discount'];
            $rate = $item['tax_id'] ? (float) ($taxes->firstWhere('id', $item['tax_id'])?->percentage ?? 0) : 0.0;
            $sum += $base + round($base * $rate / 100, 2);
        }
        $sum += (float) ($data['totals']['rounding'] ?? 0);
        if (abs($sum - (float) $total) > 1.0) {
            $fmt = fn (float $v) => '$'.number_format($v, 0, ',', '.');
            $warnings[] = "El total que armó nubicta ({$fmt($sum)}) no coincide con el de la factura ({$fmt((float) $total)}). Revisa impuestos y renglones antes de guardar.";
        }
    }

    public function validateRoundingAccount(mixed $accountId): void
    {
        $account = filter_var($accountId, FILTER_VALIDATE_INT)
            ? Account::query()->whereKey((int) $accountId)->where('active', true)->where('transactional', true)->first()
            : null;
        if (! $account) {
            throw ValidationException::withMessages(['items' => 'Selecciona una cuenta contable activa y de movimiento para el ajuste por redondeo.']);
        }
    }

    /** Tipo de comprobante usado la ultima vez con el proveedor; si es nuevo, el primero o el fallback. */
    private function documentType(int $contactId, string $kind): int|string
    {
        $fallbackCode = $kind === 'NC' ? 'C1' : '1';
        $active = DocumentType::query()->where('type', $kind)->where('active', true)
            ->when($kind === 'NC', fn ($query) => $query->where('code', $fallbackCode))
            ->orderBy('code')->pluck('id');
        $last = PurchaseDocument::query()->where('contact_id', $contactId)->where('type', $kind)->whereIn('document_type_id', $active)
            ->latest('id')->value('document_type_id');

        return $last ?? $active->first() ?? "{$kind}-{$fallbackCode}";
    }

    public function canCause(DianInboxDocument $doc): bool
    {
        if ($doc->status !== 'Pendiente') {
            return false;
        }
        if (in_array($doc->document_class, ['FC', 'DS'], true)) {
            return true;
        }
        if (! in_array($doc->document_class, ['NC', 'ND', 'NA'], true) || blank($doc->related_cufe)) {
            return false;
        }
        $base = DianInboxDocument::query()->where('cufe', $doc->related_cufe)->first();
        if (! $base || $base->status !== 'Causada' || ! in_array($base->document_class, ['FC', 'DS'], true)) {
            return false;
        }

        return PurchaseDocument::query()->whereKey($base->purchase_document_id)
            ->whereIn('type', ['FC', 'DS'])->where('status', '!=', 'annulled')->exists();
    }

    public static function formPath(DianInboxDocument $doc): ?string
    {
        return match ($doc->document_class) {
            'FC' => '/compras/facturas/crear',
            'DS' => '/compras/documentos-soporte/crear',
            'NC' => '/compras/notas-credito/crear',
            'ND' => '/compras/notas-debito/crear',
            'NA' => '/compras/notas-ajuste/crear',
            default => null,
        };
    }

    /** Prepara el precio sin impuestos y el descuento para que el subtotal cuadre con el XML. */
    private function linePrice(array $l): array
    {
        $qty = (float) $l['quantity'];
        if ($qty <= 0) {
            return [$l['price'], 0];
        }
        $gross = round($qty * $l['price'], 2);
        if (! $l['has_discount'] && $l['tax'] > 0 && abs(round($gross - $l['subtotal'] - $l['tax'], 2)) <= 0.01) {
            return [round($l['subtotal'] / $qty, 6), 0];
        }
        if ($l['price'] <= 0 || $l['subtotal'] > $gross + 0.01) {
            return [round($l['subtotal'] / $qty, 6), 0];
        }

        return [$l['price'], $gross - $l['subtotal'] > 0.01 ? round($gross - $l['subtotal'], 2) : 0];
    }

    private function log(string $status, int $received, ?string $observations): DianInboxSync
    {
        return DianInboxSync::create(['user_id' => Auth::id(), 'status' => $status, 'received' => $received, 'observations' => $observations]);
    }
}
