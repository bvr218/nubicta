<?php

/*
 * Reserva de impuestos: obligaciones con la DIAN (y el municipio) que se calculan por saldo contable.
 * owed = crédito − débito de "accounts" menos débito − crédito de "less"; si da negativo es saldo a favor.
 * calendar = obligación de TaxDeadline para el vencimiento. Las apagadas quedan previstas: se activan agregando su vencimiento.
 */
return [
    'obligations' => [
        'iva' => ['label' => 'IVA', 'accounts' => ['2408'], 'less' => ['135517'], 'calendar' => 'iva', 'monthly_detail' => 'vat', 'enabled' => true],
        'retencion' => ['label' => 'Retención en la fuente', 'accounts' => ['2365', '2367'], 'less' => [], 'calendar' => 'retencion', 'monthly_detail' => 'by_subaccount', 'enabled' => true],
        'reteica' => ['label' => 'ReteICA', 'accounts' => ['2368'], 'less' => [], 'calendar' => 'reteica', 'monthly_detail' => 'by_subaccount', 'enabled' => false],
        'ica' => ['label' => 'Industria y comercio', 'accounts' => ['2412'], 'less' => [], 'calendar' => 'ica', 'monthly_detail' => null, 'enabled' => false],
        'renta' => ['label' => 'Impuesto de renta', 'accounts' => ['2404'], 'less' => ['135515', '135519'], 'calendar' => 'renta', 'monthly_detail' => null, 'enabled' => false],
    ],
    // Días antes del vencimiento en que, si falta plata, el aviso se vuelve urgente.
    'urgent_days' => 10,
];
