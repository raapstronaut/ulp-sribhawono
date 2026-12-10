<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SPS BOS personnel source contract (PETUGAS_BOS_RAW)
    |--------------------------------------------------------------------------
    |
    | BLOCKED: the PETUGAS_BOS_RAW header row is not available in this
    | repository (not in ImportSourceSheets, SPS_DATA_UTILIZATION_MATRIX or any
    | workbook export). Nothing here is guessed. Fill `columns` with the exact
    | header text per canonical field, `status_values` with the exact source
    | vocabulary, and `evidence` with the document/ticket that verified them.
    | Until then the contract is UNVERIFIED and no staging/apply path exists.
    |
    */
    'sps' => [
        'sheet' => 'PETUGAS_BOS_RAW',
        'columns' => [
            'identity' => null, // stable personnel identity (required)
            'name' => null,     // personnel name (required)
            'role' => null,     // must equal a FieldTeam role code when present
            'team' => null,     // FieldTeam code or name
            'posko' => null,    // Posko kode or nama
            'status' => null,   // active/inactive vocabulary below
        ],
        'status_values' => [
            'active' => [],
            'inactive' => [],
        ],
        'evidence' => null,
    ],
];
