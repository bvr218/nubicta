<?php

namespace App\Services\Purchases;

use App\Models\Contact;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/** Lee la factura electronica UBL 2.1 de un proveedor (XML suelto, AttachedDocument o ZIP con ambos). */
class SupplierInvoiceParser
{
    private const NS = [
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
    ];

    /** @return list<string> contenido de cada XML del ZIP */
    public function xmlsFromZip(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($tmp, $binary);
        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException('No fue posible abrir el ZIP');
        }
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_ends_with(strtolower((string) $zip->getNameIndex($i)), '.xml')) {
                $out[] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();
        @unlink($tmp);

        return $out;
    }

    public function parse(string $content): array
    {
        $doc = $this->load($content);
        if ($doc->getName() === 'AttachedDocument') {
            $inner = (string) ($this->x($doc, '//cac:Attachment/cac:ExternalReference/cbc:Description')[0] ?? '');
            if ($inner === '') {
                throw new RuntimeException('El AttachedDocument no trae la factura embebida');
            }
            $doc = $this->load($inner);
        }
        if (! in_array($doc->getName(), ['Invoice', 'CreditNote', 'DebitNote'], true)) {
            throw new RuntimeException('El XML no es una factura electrónica UBL 2.1');
        }

        $v = fn (string $path) => trim((string) ($this->x($doc, $path)[0] ?? ''));
        $sp = '/*/cac:AccountingSupplierParty/cac:Party';
        $company = $this->x($doc, "$sp/cac:PartyTaxScheme/cbc:CompanyID")[0] ?? null;
        $nit = trim((string) $company);
        $lineTag = ['Invoice' => 'InvoiceLine', 'CreditNote' => 'CreditNoteLine', 'DebitNote' => 'DebitNoteLine'][$doc->getName()];
        $qtyTag = ['Invoice' => 'InvoicedQuantity', 'CreditNote' => 'CreditedQuantity', 'DebitNote' => 'DebitedQuantity'][$doc->getName()];
        $typeCode = match ($doc->getName()) {
            'Invoice' => $v('/*/cbc:InvoiceTypeCode'),
            'CreditNote' => $v('/*/cbc:CreditNoteTypeCode'),
            'DebitNote' => $v('/*/cbc:DebitNoteTypeCode'),
        };
        $documentClass = self::documentClass($doc->getName(), $typeCode);
        $rounding = $v('/*/cac:LegalMonetaryTotal/cbc:PayableRoundingAmount | /*/cac:RequestedMonetaryTotal/cbc:PayableRoundingAmount');
        if ($rounding !== '' && (! is_numeric($rounding) || ! is_finite((float) $rounding) || abs((float) $rounding - round((float) $rounding, 2)) > 0.0000001)) {
            throw new RuntimeException('El ajuste por redondeo del XML debe ser un valor válido con máximo dos decimales.');
        }

        $lines = [];
        foreach ($this->x($doc, "/*/cac:$lineTag") as $line) {
            $line->registerXPathNamespace('cbc', self::NS['cbc']);
            $line->registerXPathNamespace('cac', self::NS['cac']);
            $lv = fn (string $p) => trim((string) ($line->xpath($p)[0] ?? ''));
            $baseQuantity = $lv('cac:Price/cbc:BaseQuantity');
            if ($baseQuantity !== '' && (! is_numeric($baseQuantity) || (float) $baseQuantity <= 0)) {
                throw new RuntimeException('La cantidad base del precio debe ser mayor que cero.');
            }
            // Todos los impuestos del ítem: el primero es el principal (el que se descuenta, p. ej. IVA); los demás
            // (p. ej. INC 4 % de telefonía sobre parte del valor) no se descuentan y van al gasto o costo.
            $subtotals = array_map(function ($sub) {
                $sub->registerXPathNamespace('cbc', self::NS['cbc']);
                $sub->registerXPathNamespace('cac', self::NS['cac']);
                $sv = fn (string $p) => trim((string) ($sub->xpath($p)[0] ?? ''));

                return [
                    'scheme' => $sv('cac:TaxCategory/cac:TaxScheme/cbc:ID'), 'name' => $sv('cac:TaxCategory/cac:TaxScheme/cbc:Name'),
                    'percent' => (float) $sv('cac:TaxCategory/cbc:Percent'), 'base' => (float) $sv('cbc:TaxableAmount'), 'amount' => (float) $sv('cbc:TaxAmount'),
                ];
            }, $line->xpath('cac:TaxTotal/cac:TaxSubtotal') ?: []);
            $lines[] = [
                'code' => $lv('cac:Item/cac:StandardItemIdentification/cbc:ID') ?: $lv('cac:Item/cac:SellersItemIdentification/cbc:ID'),
                'description' => $lv('cac:Item/cbc:Description'),
                'quantity' => (float) $lv("cbc:$qtyTag"),
                'price' => self::unitPrice((float) $lv('cac:Price/cbc:PriceAmount'), $baseQuantity, (float) $lv("cbc:$qtyTag"), $lv('cbc:LineExtensionAmount'), $line),
                'subtotal' => (float) $lv('cbc:LineExtensionAmount'),
                'tax_percent' => (float) $lv('cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:Percent'),
                'tax' => count($subtotals) > 1 ? $subtotals[0]['amount'] : (float) $lv('cac:TaxTotal/cbc:TaxAmount'),
                // 01 IVA, 04 INC (impoconsumo)...: el comprador no descuenta el INC, lo lleva al costo o gasto.
                'tax_scheme' => $lv('cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cac:TaxScheme/cbc:ID'),
                'extra_taxes' => array_values(array_filter(array_slice($subtotals, 1), fn ($t) => $t['amount'] != 0.0)),
                'has_discount' => (bool) $line->xpath('cac:AllowanceCharge[cbc:ChargeIndicator="false" or cbc:ChargeIndicator="0"] | cac:Price/cac:AllowanceCharge[cbc:ChargeIndicator="false" or cbc:ChargeIndicator="0"]'),
            ];
        }

        // Retenciones que el emisor informa en el documento (ReteRenta 06, ReteIVA 05, ReteICA 07).
        $withholdings = [];
        foreach ($this->x($doc, '/*/cac:WithholdingTaxTotal/cac:TaxSubtotal') as $sub) {
            $sub->registerXPathNamespace('cbc', self::NS['cbc']);
            $sub->registerXPathNamespace('cac', self::NS['cac']);
            $sv = fn (string $p) => trim((string) ($sub->xpath($p)[0] ?? ''));
            $withholdings[] = [
                'scheme' => $sv('cac:TaxCategory/cac:TaxScheme/cbc:ID'),
                'name' => $sv('cac:TaxCategory/cac:TaxScheme/cbc:Name'),
                'percent' => (float) $sv('cac:TaxCategory/cbc:Percent'),
                'base' => (float) $sv('cbc:TaxableAmount'),
                'amount' => (float) $sv('cbc:TaxAmount'),
            ];
        }

        // Cargos del documento (p. ej. propina en un documento equivalente POS); suman al total pero no a la base.
        $charges = [];
        foreach ($this->x($doc, '/*/cac:AllowanceCharge') as $ac) {
            $ac->registerXPathNamespace('cbc', self::NS['cbc']);
            if (strtolower(trim((string) ($ac->xpath('cbc:ChargeIndicator')[0] ?? ''))) !== 'true') {
                continue;
            }
            $charges[] = [
                'reason' => trim((string) ($ac->xpath('cbc:AllowanceChargeReason')[0] ?? '')),
                'amount' => (float) ($ac->xpath('cbc:Amount')[0] ?? 0),
            ];
        }

        $contact = $nit !== '' ? Contact::query()->where('identification', $nit)->first(['id', 'name', 'identification']) : null;

        return [
            'kind' => $typeCode === '20' && $doc->getName() === 'Invoice' ? 'Documento equivalente POS' : [
                'FC' => 'Factura electrónica', 'DS' => 'Documento soporte', 'NC' => 'Nota crédito',
                'NA' => 'Nota ajuste documento soporte', 'ND' => 'Nota débito',
            ][$documentClass] ?? ['Invoice' => 'Factura electrónica', 'CreditNote' => 'Nota crédito', 'DebitNote' => 'Nota débito'][$doc->getName()],
            'document_class' => $documentClass,
            'type_code' => $typeCode,
            'related_cufe' => $v('/*/cac:BillingReference/*/cbc:UUID'),
            'number' => $v('/*/cbc:ID'),
            'cufe' => $v('/*/cbc:UUID'),
            'date' => $v('/*/cbc:IssueDate'),
            'due_date' => $v('/*/cbc:DueDate') ?: $v('/*/cac:PaymentMeans/cbc:PaymentDueDate'),
            'payment_means' => $v('/*/cac:PaymentMeans/cbc:ID') ?: '1',
            'currency' => $v('/*/cbc:DocumentCurrencyCode') ?: 'COP',
            'supplier' => [
                'nit' => $nit,
                'dv' => $company ? (string) ($company['schemeID'] ?? '') : '',
                'id_type' => $company ? (string) ($company['schemeName'] ?? '31') : '31',
                'person_type' => $v("$sp/../cbc:AdditionalAccountID") === '2' ? 'natural' : 'juridica',
                'name' => $v("$sp/cac:PartyTaxScheme/cbc:RegistrationName") ?: $v("$sp/cac:PartyName/cbc:Name"),
                'email' => $v("$sp/cac:Contact/cbc:ElectronicMail"),
                'phone' => $v("$sp/cac:Contact/cbc:Telephone"),
                'address' => $v("$sp/cac:PhysicalLocation/cac:Address/cac:AddressLine/cbc:Line"),
                'municipality_code' => $v("$sp/cac:PhysicalLocation/cac:Address/cbc:ID"),
                'vat' => $v("$sp/cac:PartyTaxScheme/cac:TaxScheme/cbc:ID") === '01',
                'contact_id' => $contact?->id,
                'exists' => (bool) $contact,
            ],
            'customer' => $this->party($doc, '/*/cac:AccountingCustomerParty/cac:Party'),
            'lines' => $lines,
            'withholdings' => $withholdings,
            'charges' => $charges,
            'totals' => [
                'subtotal' => (float) $v('/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount'),
                'tax' => (float) $v('/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount') - (float) $v('/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'),
                'discount' => (float) $v('/*/cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount'),
                'charges' => (float) $v('/*/cac:LegalMonetaryTotal/cbc:ChargeTotalAmount'),
                'rounding' => $rounding !== '' ? round((float) $rounding, 2) : 0.0,
                'total' => (float) $v('/*/cac:LegalMonetaryTotal/cbc:PayableAmount'),
            ],
        ];
    }

    /**
     * Precio por unidad. La norma dice que PriceAmount es el precio de BaseQuantity unidades, pero muchos emisores
     * (este sistema incluido) informan el precio unitario y repiten en BaseQuantity la cantidad del renglón.
     * Se toma la lectura que mejor reconstruye el valor del renglón (LineExtensionAmount más descuentos menos cargos).
     */
    private static function unitPrice(float $amount, string $baseQuantity, float $quantity, string $lineAmount, \SimpleXMLElement $line): float
    {
        $base = $baseQuantity !== '' ? (float) $baseQuantity : 1.0;
        if ($base == 1.0 || $quantity == 0.0 || ! is_numeric($lineAmount)) {
            return $amount / $base;
        }
        $gross = (float) $lineAmount;
        foreach ($line->xpath('cac:AllowanceCharge') ?: [] as $ac) {
            $ac->registerXPathNamespace('cbc', self::NS['cbc']);
            $charge = in_array(strtolower(trim((string) ($ac->xpath('cbc:ChargeIndicator')[0] ?? ''))), ['true', '1'], true);
            $gross += ($charge ? -1 : 1) * (float) ($ac->xpath('cbc:Amount')[0] ?? 0);
        }

        return abs($amount * $quantity - $gross) < abs($amount / $base * $quantity - $gross) ? $amount : $amount / $base;
    }

    public static function documentClass(string $root, string $typeCode): ?string
    {
        return match ([$root, $typeCode]) {
            ['Invoice', '01'] => 'FC',
            ['Invoice', '05'] => 'DS',
            // Documento equivalente electrónico POS (tiquete de máquina registradora): soporta la compra como una factura.
            ['Invoice', '20'] => 'FC',
            ['CreditNote', '91'] => 'NC',
            ['CreditNote', '95'] => 'NA',
            ['DebitNote', '92'] => 'ND',
            default => null,
        };
    }

    private function load(string $content): SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string(trim($content), SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            throw new RuntimeException('El archivo no es un XML válido');
        }
        foreach (self::NS as $p => $ns) {
            $doc->registerXPathNamespace($p, $ns);
        }

        return $doc;
    }

    /** Datos del adquiriente con la misma forma que los del proveedor (sin contact_id). */
    private function party(SimpleXMLElement $doc, string $p): array
    {
        $v = fn (string $path) => trim((string) ($this->x($doc, $path)[0] ?? ''));
        $company = $this->x($doc, "$p/cac:PartyTaxScheme/cbc:CompanyID")[0] ?? $this->x($doc, "$p/cac:PartyLegalEntity/cbc:CompanyID")[0] ?? null;

        return [
            'nit' => trim((string) $company),
            'dv' => $company ? (string) ($company['schemeID'] ?? '') : '',
            'id_type' => $company ? (string) ($company['schemeName'] ?? '31') : '31',
            'person_type' => $v("$p/../cbc:AdditionalAccountID") === '2' ? 'natural' : 'juridica',
            'name' => $v("$p/cac:PartyTaxScheme/cbc:RegistrationName") ?: ($v("$p/cac:PartyLegalEntity/cbc:RegistrationName") ?: $v("$p/cac:PartyName/cbc:Name")),
            'email' => $v("$p/cac:Contact/cbc:ElectronicMail"),
            'phone' => $v("$p/cac:Contact/cbc:Telephone"),
            'address' => $v("$p/cac:PhysicalLocation/cac:Address/cac:AddressLine/cbc:Line") ?: $v("$p/cac:PartyTaxScheme/cac:RegistrationAddress/cac:AddressLine/cbc:Line"),
            'municipality_code' => $v("$p/cac:PhysicalLocation/cac:Address/cbc:ID") ?: $v("$p/cac:PartyTaxScheme/cac:RegistrationAddress/cbc:ID"),
            'vat' => $v("$p/cac:PartyTaxScheme/cac:TaxScheme/cbc:ID") === '01',
        ];
    }

    private function x(SimpleXMLElement $doc, string $path): array
    {
        return $doc->xpath($path) ?: [];
    }
}
