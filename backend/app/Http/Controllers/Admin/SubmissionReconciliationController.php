<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\SubmissionReconciliation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Rekonsiliasi Kiriman (baca saja): Admin mencari client_request_id kiriman mobile yang statusnya
 * tidak pasti di HP. Tidak ada aksi ubah dari halaman ini; tindak lanjut memakai halaman detail
 * yang sudah ada.
 */
class SubmissionReconciliationController extends Controller
{
    public function index(Request $request, SubmissionReconciliation $reconciliation): View
    {
        $raw = $request->query('client_request_id');
        $key = is_string($raw) ? trim($raw) : '';
        $checkFiles = $request->query('check_files') === '1';
        $error = null;
        $results = null;

        if ($raw !== null) {
            $validator = Validator::make(['client_request_id' => $key], [
                'client_request_id' => ['required', 'string', 'max:'.SubmissionReconciliation::MAX_KEY_LENGTH],
            ], [], ['client_request_id' => 'client_request_id']);
            if (! is_string($raw) || $validator->fails()) {
                $error = is_string($raw) ? $validator->errors()->first('client_request_id') : 'client_request_id harus berupa teks.';
            } else {
                $results = $reconciliation->find($key, $checkFiles);
            }
        }

        return view('admin.submission-reconciliation.index', [
            'key' => $key,
            'error' => $error,
            'results' => $results,
            'checkFiles' => $checkFiles && $results !== null,
            'maxFileChecks' => $reconciliation->maxFileChecks(),
        ]);
    }
}
