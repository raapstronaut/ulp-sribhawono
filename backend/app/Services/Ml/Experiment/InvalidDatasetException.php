<?php

namespace App\Services\Ml\Experiment;

use RuntimeException;

/** Dataset/eksperimen tidak sah: pipeline berhenti (fail-closed), tanpa perbaikan otomatis. */
final class InvalidDatasetException extends RuntimeException {}
