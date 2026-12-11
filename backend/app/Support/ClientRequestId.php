<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;

/**
 * client_request_id pada endpoint rekonsiliasi mobile (GET .../by-client-request-id/{key}).
 *
 * Aturannya sama dengan POST yang menyimpan kunci itu (required|string|max:64, setelah TrimStrings),
 * agar GET tidak lebih ketat
 * daripada POST. Satu-satunya batas tambahan datang dari URL: kunci berisi "/" tidak dapat
 * dibawa sebagai satu segmen path. Format yang disarankan untuk aplikasi tetap UUID v4.
 */
final class ClientRequestId
{
    /** Format yang disarankan (UUID v4 termasuk); bukan aturan validasi. */
    public const RECOMMENDED_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/';

    /** @deprecated Gunakan RECOMMENDED_PATTERN; GET tidak lagi menolak kunci di luar pola ini. */
    public const PATTERN = self::RECOMMENDED_PATTERN;

    /**
     * Menormalkan kunci dari path seperti TrimStrings menormalkan body POST, lalu memvalidasinya
     * dengan aturan POST. Tidak sah → 422 (errors.client_request_id).
     */
    public static function fromPath(string $value): string
    {
        $value = trim($value);
        Validator::make(
            ['client_request_id' => $value],
            ['client_request_id' => ['required', 'string', 'max:64']],
            [
                'client_request_id.required' => 'client_request_id wajib diisi.',
                'client_request_id.max' => 'client_request_id maksimal 64 karakter.',
            ],
        )->validate();

        return $value;
    }
}
