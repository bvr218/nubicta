<?php

/*
 * Conceptos DIAN de informacion exogena por prefijo de cuenta PUC (gana el prefijo mas largo).
 * El contador debe revisar estas asignaciones antes de presentar los formatos.
 */
return [
    // Formato 1001: pagos o abonos en cuenta (debitos de costos, gastos, inventarios y activos fijos)
    '1001' => [
        '510506' => '5001', '510503' => '5001', '510512' => '5001', '510515' => '5001', '510518' => '5001', '510527' => '5001', '510530' => '5001',
        '510533' => '5001', '510536' => '5001', '510539' => '5001', '510545' => '5001', '510548' => '5001', '510563' => '5001',
        '510568' => '5013', '510569' => '5011', '510570' => '5012', '510572' => '5010', '510575' => '5010', '510578' => '5010',
        '5105' => '5001', '5205' => '5001', '7205' => '5001',
        '5110' => '5002', '5210' => '5002', '7210' => '5002',
        '5235' => '5004', '5135' => '5004', '7335' => '5004', '7340' => '5004',
        '5120' => '5005', '5220' => '5005',
        '5305' => '5006',
        '1405' => '5007', '1410' => '5007', '1430' => '5007', '1435' => '5007', '6135' => '5007', '6205' => '5007',
        '15' => '5008',
        '5' => '5016', '6' => '5016', '7' => '5016',
    ],
    // Formato 1007: ingresos recibidos
    '1007' => ['4' => '4001'],
    // Formato 1008: saldos de cuentas por cobrar al 31 de diciembre
    '1008' => ['1305' => '1315', '1310' => '1316', '1325' => '1316', '1330' => '1317', '1355' => '1317', '1365' => '1317', '1380' => '1317', '1399' => '1318', '13' => '1317'],
    // Formato 1009: saldos de cuentas por pagar al 31 de diciembre
    '1009' => ['22' => '2201', '2355' => '2202', '21' => '2204', '24' => '2205', '2365' => '2205', '2367' => '2205', '2368' => '2205', '25' => '2206', '2' => '2203'],
    // Cuenta de retencion en la fuente practicada (1001) y reteIVA practicada
    'retefuente' => '2365',
    'reteiva' => '2367',
    'reteica' => '2368',
    // Retenciones que le practicaron (1003)
    '1003' => ['135515' => '1301', '135517' => '1302', '135518' => '1303', '135595' => '1301', '1355' => '1301'],
    // IVA (1005 descontable / 1006 generado)
    'iva' => '2408',
    // Formato 1012: concepto para saldos de cuentas corrientes y de ahorro (el contador debe confirmarlo con la resolución vigente)
    '1012' => '1110',
    // Cuantias menores: terceros por debajo de este valor se agrupan en 222222222
    'minor' => ['1001' => 100000, '1007' => 500000, '1008' => 1000000, '1009' => 1000000],
];
