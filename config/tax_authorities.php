<?php

/*
 * Tax authority connections (App\Fiscal). Addresses are from each
 * authority's own developer document:
 *
 * - FBR: PRAL "Technical Specification for DI API" v1.12 (24 July 2025).
 * - PRA: PRAL "Technical Specification for Data Sharing through Software
 *   Fiscal Device with PRA" v1.2 (cloud posting, section 7.2.2).
 * - SRB: "SRB POS API Cloud Based Integration Guide" v1.0 (2026).
 * - KPRA: RIMS API documentation, posregistration.kpra.gov.pk/docs.
 *
 * The rates are suggestions a shop copies into its own sales tax settings
 * and can change: read from the provincial Acts' schedules as published
 * for 2026-27, and still to be confirmed by an accountant.
 */
return [
    'timeout' => (int) env('FISCAL_TIMEOUT', 10),

    'fbr' => [
        'post' => 'https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata',
        'validate' => 'https://gw.fbr.gov.pk/di_data/v1/di/validateinvoicedata',
        // Sandbox: the same addresses with "_sb" on the end.
        'sandbox_suffix' => '_sb',
        'default_uom' => 'Numbers, pieces, units',
        // As the "provinces" reference API names them.
        'provinces' => [
            'punjab' => 'PUNJAB',
            'sindh' => 'SINDH',
            'kp' => 'KHYBER PAKHTUNKHWA',
            'balochistan' => 'BALOCHISTAN',
            'islamabad' => 'CAPITAL TERRITORY',
            'ajk' => 'AZAD JAMMU AND KASHMIR',
            'gb' => 'GILGIT BALTISTAN',
        ],
    ],

    'pra' => [
        'sandbox' => 'https://ims.pral.com.pk/ims/sandbox/api/Live/PostData',
        'production' => 'https://ims.pral.com.pk/ims/production/api/Live/PostData',
        'verify' => 'https://reg.pra.punjab.gov.pk/IMSFiscalReport/SearchPOSInvoice_Report.aspx?PRAInvNo=',
        // PCT heading of restaurant services in the Second Schedule, when a product has no HS code.
        'restaurant_pct' => '98012000',
    ],

    'srb' => [
        'url' => 'https://pos.srb.gos.pk/ePOSGateway/v1/SalesInvoiceService.api',
    ],

    'kpra' => [
        'invoice' => 'https://kpra.gov.pk/api/rims-integration',
        'credit_note' => 'https://kpra.gov.pk/api/kpra-credit-note',
        'verify' => 'https://kpra.gov.pk/api/',
    ],

    // Suggested rates, percent: [cash or standard, card / wallet / QR].
    'rates' => [
        'fbr' => ['goods' => [18, 18]],
        'pra' => ['restaurant' => [16, 5], 'services' => [16, 16]],
        'srb' => ['restaurant' => [15, 8], 'services' => [15, 15]],
        'kpra' => [
            'non_corporate' => [10, 6],
            'corporate' => [15, 6],
            'dhaba' => [2, 2],
            'caterer' => [5, 5],
            'services' => [15, 15],
        ],
    ],

    // FBR sandbox scenarios (DI API v1.12, section 10): every activity's base
    // set, the extra ones its sector adds, and the retail ones.
    'fbr_scenarios' => [
        'base' => ['SN001', 'SN002', 'SN005', 'SN006', 'SN007', 'SN015', 'SN016', 'SN017', 'SN021', 'SN022', 'SN024'],
        'retail' => ['SN026', 'SN027', 'SN028', 'SN008'],
        'services' => ['SN018', 'SN019'],
        'sector' => [
            'all_other' => [],
            'steel' => ['SN003', 'SN004', 'SN011'],
            'fmcg' => ['SN008'],
            'textile' => ['SN009'],
            'telecom' => ['SN010'],
            'petroleum' => ['SN012'],
            'electricity' => ['SN013'],
            'gas' => ['SN014'],
            'services' => ['SN018', 'SN019'],
            'automobile' => ['SN020'],
            'cng_stations' => ['SN023'],
            'pharmaceuticals' => ['SN025'],
            'wholesale_retail' => ['SN026', 'SN027', 'SN028', 'SN008'],
        ],
    ],
];
