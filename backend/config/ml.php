<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Read-only ML/Web Admin previews
    |--------------------------------------------------------------------------
    |
    | This flag is intentionally off by default. It only exposes a preview
    | page; it never enables a generator, dispatch, approval, or reschedule
    | path.
    |
    */
    'web_admin' => [
        'priority_preview' => (bool) env('ML_WEB_ADMIN_PRIORITY_PREVIEW', false),
    ],
];
