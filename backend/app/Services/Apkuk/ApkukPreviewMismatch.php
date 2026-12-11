<?php

namespace App\Services\Apkuk;

use RuntimeException;

/** Preview apkuk:sync yang disetujui tidak lagi cocok dengan rencana yang dihitung di bawah kunci. */
final class ApkukPreviewMismatch extends RuntimeException {}
