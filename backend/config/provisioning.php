<?php

return [
    // Berkas kredensial sementara dari field-accounts:provision (di-ignore Git; akses hanya akun OS
    // yang menjalankan command). Tes mengarahkannya ke direktori temporary khusus.
    'credentials_dir' => env('PROVISIONING_CREDENTIALS_DIR', storage_path('app/private/provisioning')),
];
