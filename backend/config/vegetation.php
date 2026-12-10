<?php

return [
    /*
    |--------------------------------------------------------------------------
    | SPS VEGETASI_RAW column semantics (read-only advisory)
    |--------------------------------------------------------------------------
    |
    | The meaning of `JARAK POHON` / `JARAK POHON SAAT INI` is NOT confirmed as
    | tree-to-conductor (cable) clearance (open item DT-8, SPS BOS owner). Until
    | the owner confirms it, the column stays unmapped and every SPS candidate is
    | assessed as UNKNOWN. A mapping is only honoured when BOTH a whitelisted
    | column and a written evidence reference (decision/ticket) are configured,
    | and the unit must be metres.
    |
    */
    'sps' => [
        'cable_distance_column' => env('VEGETATION_SPS_CABLE_DISTANCE_COLUMN'),
        'cable_distance_evidence' => env('VEGETATION_SPS_CABLE_DISTANCE_EVIDENCE'),
    ],

    /*
    | Advisory block embedded in the ROW V12 read-only preview page. OFF by
    | default until performance on the real ~17k-row dataset and the SPS data
    | (DT-8) are verified. Enable explicitly for testing only.
    */
    'row_preview_advisory' => [
        'enabled' => (bool) env('VEGETATION_ROW_PREVIEW_ADVISORY', false),
        'detail_limit' => 10,
        'projection_days' => 30,
    ],
];
