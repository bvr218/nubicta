<?php

namespace Tests\Feature;

use App\Services\Purchases\SupplierInvoiceParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierInvoiceParserTest extends TestCase
{
    use RefreshDatabase;

    private function xml(string $typeCode = '01'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2" xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
  <cbc:ID>POS100</cbc:ID>
  <cbc:UUID schemeName="CUDE-SHA384">abc123</cbc:UUID>
  <cbc:IssueDate>2026-09-27</cbc:IssueDate>
  <cbc:InvoiceTypeCode>{$typeCode}</cbc:InvoiceTypeCode>
  <cac:AccountingSupplierParty>
    <cbc:AdditionalAccountID>2</cbc:AdditionalAccountID>
    <cac:Party>
      <cac:PartyTaxScheme><cbc:RegistrationName>RESTAURANTE EJEMPLO</cbc:RegistrationName><cbc:CompanyID schemeID="7" schemeName="13">1000000001</cbc:CompanyID><cac:TaxScheme><cbc:ID>04</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>
    </cac:Party>
  </cac:AccountingSupplierParty>
  <cac:AccountingCustomerParty>
    <cbc:AdditionalAccountID>1</cbc:AdditionalAccountID>
    <cac:Party>
      <cac:PhysicalLocation><cac:Address><cbc:ID>73001</cbc:ID><cac:AddressLine><cbc:Line>CL 1 2 3</cbc:Line></cac:AddressLine></cac:Address></cac:PhysicalLocation>
      <cac:PartyTaxScheme><cbc:RegistrationName>CLIENTE EJEMPLO SAS</cbc:RegistrationName><cbc:CompanyID schemeID="5" schemeName="31">900000001</cbc:CompanyID><cac:TaxScheme><cbc:ID>01</cbc:ID></cac:TaxScheme></cac:PartyTaxScheme>
      <cac:Contact><cbc:Telephone>6080000000</cbc:Telephone><cbc:ElectronicMail>compras@cliente.example</cbc:ElectronicMail></cac:Contact>
    </cac:Party>
  </cac:AccountingCustomerParty>
  <cac:AllowanceCharge><cbc:ChargeIndicator>true</cbc:ChargeIndicator><cbc:AllowanceChargeReason>Propina</cbc:AllowanceChargeReason><cbc:Amount currencyID="COP">8000.00</cbc:Amount></cac:AllowanceCharge>
  <cac:AllowanceCharge><cbc:ChargeIndicator>false</cbc:ChargeIndicator><cbc:AllowanceChargeReason>Descuento</cbc:AllowanceChargeReason><cbc:Amount currencyID="COP">0.00</cbc:Amount></cac:AllowanceCharge>
  <cac:WithholdingTaxTotal>
    <cbc:TaxAmount currencyID="COP">2000.00</cbc:TaxAmount>
    <cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">80000.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">2000.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>2.50</cbc:Percent><cac:TaxScheme><cbc:ID>06</cbc:ID><cbc:Name>ReteRenta</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal>
  </cac:WithholdingTaxTotal>
  <cac:LegalMonetaryTotal>
    <cbc:LineExtensionAmount currencyID="COP">80000.00</cbc:LineExtensionAmount>
    <cbc:TaxExclusiveAmount currencyID="COP">80000.00</cbc:TaxExclusiveAmount>
    <cbc:TaxInclusiveAmount currencyID="COP">86400.00</cbc:TaxInclusiveAmount>
    <cbc:AllowanceTotalAmount currencyID="COP">0.00</cbc:AllowanceTotalAmount>
    <cbc:ChargeTotalAmount currencyID="COP">8000.00</cbc:ChargeTotalAmount>
    <cbc:PayableAmount currencyID="COP">94400.00</cbc:PayableAmount>
  </cac:LegalMonetaryTotal>
  <cac:InvoiceLine>
    <cbc:ID>1</cbc:ID>
    <cbc:InvoicedQuantity unitCode="94">2</cbc:InvoicedQuantity>
    <cbc:LineExtensionAmount currencyID="COP">80000.00</cbc:LineExtensionAmount>
    <cac:TaxTotal><cbc:TaxAmount currencyID="COP">6400.00</cbc:TaxAmount><cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">80000.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">6400.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>8.00</cbc:Percent><cac:TaxScheme><cbc:ID>04</cbc:ID><cbc:Name>INC</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>
    <cac:Item><cbc:Description>Almuerzo ejecutivo</cbc:Description></cac:Item>
    <cac:Price><cbc:PriceAmount currencyID="COP">40000.00</cbc:PriceAmount></cac:Price>
  </cac:InvoiceLine>
</Invoice>
XML;
    }

    public function test_reads_full_customer_party_like_the_supplier(): void
    {
        $c = (new SupplierInvoiceParser)->parse($this->xml())['customer'];

        $this->assertSame('900000001', $c['nit']);
        $this->assertSame('5', $c['dv']);
        $this->assertSame('31', $c['id_type']);
        $this->assertSame('juridica', $c['person_type']);
        $this->assertSame('CLIENTE EJEMPLO SAS', $c['name']);
        $this->assertSame('compras@cliente.example', $c['email']);
        $this->assertSame('6080000000', $c['phone']);
        $this->assertSame('CL 1 2 3', $c['address']);
        $this->assertSame('73001', $c['municipality_code']);
        $this->assertTrue($c['vat']);
    }

    public function test_reads_withholdings_reported_in_the_document(): void
    {
        $w = (new SupplierInvoiceParser)->parse($this->xml())['withholdings'];

        $this->assertSame([['scheme' => '06', 'name' => 'ReteRenta', 'percent' => 2.5, 'base' => 80000.0, 'amount' => 2000.0]], $w);
    }

    public function test_reads_line_tax_scheme_and_document_charges(): void
    {
        $data = (new SupplierInvoiceParser)->parse($this->xml());

        $this->assertSame('04', $data['lines'][0]['tax_scheme']);
        $this->assertSame(6400.0, $data['lines'][0]['tax']);
        $this->assertSame([['reason' => 'Propina', 'amount' => 8000.0]], $data['charges']);
        $this->assertSame(8000.0, $data['totals']['charges']);
        $this->assertSame(94400.0, $data['totals']['total']);
    }

    public function test_reads_every_tax_of_a_line_and_keeps_the_first_as_primary(): void
    {
        $two = '<cac:TaxTotal><cbc:TaxAmount currencyID="COP">4750.00</cbc:TaxAmount><cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">25000.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">4750.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>19.00</cbc:Percent><cac:TaxScheme><cbc:ID>01</cbc:ID><cbc:Name>IVA</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>'
            .'<cac:TaxTotal><cbc:TaxAmount currencyID="COP">50.00</cbc:TaxAmount><cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">1250.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">50.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>4.00</cbc:Percent><cac:TaxScheme><cbc:ID>04</cbc:ID><cbc:Name>INC</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>';
        $xml = preg_replace('#<cac:InvoiceLine>(.*?)<cac:TaxTotal>.*?</cac:TaxTotal>#s', '<cac:InvoiceLine>$1'.$two, $this->xml());

        $line = (new SupplierInvoiceParser)->parse($xml)['lines'][0];

        $this->assertSame('01', $line['tax_scheme']);
        $this->assertSame(19.0, $line['tax_percent']);
        $this->assertSame(4750.0, $line['tax']);
        $this->assertSame([['scheme' => '04', 'name' => 'INC', 'percent' => 4.0, 'base' => 1250.0, 'amount' => 50.0]], $line['extra_taxes']);
    }

    public function test_one_tax_total_with_two_subtotals_uses_the_first_subtotal_amount(): void
    {
        $one = '<cac:TaxTotal><cbc:TaxAmount currencyID="COP">4800.00</cbc:TaxAmount>'
            .'<cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">25000.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">4750.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>19.00</cbc:Percent><cac:TaxScheme><cbc:ID>01</cbc:ID><cbc:Name>IVA</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal>'
            .'<cac:TaxSubtotal><cbc:TaxableAmount currencyID="COP">1250.00</cbc:TaxableAmount><cbc:TaxAmount currencyID="COP">50.00</cbc:TaxAmount><cac:TaxCategory><cbc:Percent>4.00</cbc:Percent><cac:TaxScheme><cbc:ID>04</cbc:ID><cbc:Name>INC</cbc:Name></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>';
        $xml = preg_replace('#<cac:InvoiceLine>(.*?)<cac:TaxTotal>.*?</cac:TaxTotal>#s', '<cac:InvoiceLine>$1'.$one, $this->xml());

        $line = (new SupplierInvoiceParser)->parse($xml)['lines'][0];

        $this->assertSame(4750.0, $line['tax']);
        $this->assertSame(50.0, $line['extra_taxes'][0]['amount']);
    }

    public function test_line_with_a_single_tax_has_no_extra_taxes(): void
    {
        $this->assertSame([], (new SupplierInvoiceParser)->parse($this->xml())['lines'][0]['extra_taxes']);
    }

    public function test_pos_equivalent_document_is_a_purchase_support(): void
    {
        $data = (new SupplierInvoiceParser)->parse($this->xml('20'));

        $this->assertSame('FC', $data['document_class']);
        $this->assertSame('Documento equivalente POS', $data['kind']);
        $this->assertSame('FC', SupplierInvoiceParser::documentClass('Invoice', '20'));
        $this->assertSame('Factura electrónica', (new SupplierInvoiceParser)->parse($this->xml('01'))['kind']);
    }
}
