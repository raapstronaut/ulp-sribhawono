<?php

use App\Http\Controllers\Api\V1\Mobile\AuthController;
use App\Http\Controllers\Api\V1\Mobile\BootstrapController;
use App\Http\Controllers\Api\V1\Mobile\DashboardController;
use App\Http\Controllers\Api\V1\Mobile\IncidentController;
use App\Http\Controllers\Api\V1\Mobile\InspectionController;
use App\Http\Controllers\Api\V1\Mobile\P0Controller;
use App\Http\Controllers\Api\V1\Mobile\PasilaController;
use App\Http\Controllers\Api\V1\Mobile\VegetationObservationController;
use App\Http\Controllers\Api\V1\Mobile\WorkOrderController;
use Illuminate\Support\Facades\Route;

/*
| API v1 untuk aplikasi Android tim lapangan (POSKO, HARSUS, INSPEKSI, ROW).
| Sukses: { data, meta }. Galat: { message }, ditambah errors per field pada 409/422 (dan 403
| akun nonaktif). 401 tanpa token, 403 akun/tim tidak berhak, 404 data di luar cakupan tim
| (sama dengan data tidak ada), 409 konflik workflow, 422 validasi. Panduan: docs/MOBILE_API_GUIDE.md.
*/
Route::prefix('v1/mobile')->name('api.mobile.')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:mobile-login')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', 'field', 'throttle:120,1'])->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::get('/bootstrap', [BootstrapController::class, 'show'])->name('bootstrap');
        Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');

        Route::get('/work-feed', [WorkOrderController::class, 'index'])->name('work-feed');
        Route::get('/work-orders/{workOrder}', [WorkOrderController::class, 'show'])->name('work-orders.show');
        Route::get('/work-orders/{workOrder}/media/{media}', [WorkOrderController::class, 'media'])
            ->whereUuid('workOrder')
            ->whereUuid('media')
            ->name('work-orders.media');
        Route::post('/work-orders/{workOrder}/start', [WorkOrderController::class, 'start'])->name('work-orders.start');
        Route::post('/work-orders/{workOrder}/reports', [WorkOrderController::class, 'report'])->name('work-orders.reports');
        Route::post('/work-orders/{workOrder}/reschedules', [WorkOrderController::class, 'reschedule'])->name('work-orders.reschedules');
        Route::post('/work-orders/{workOrder}/escalations', [WorkOrderController::class, 'escalate'])->name('work-orders.escalations');
        Route::post('/work-orders/{workOrder}/issues', [WorkOrderController::class, 'issue'])->name('work-orders.issues');
        // Rekonsiliasi laporan WO (APKUK, ROW, HARSUS, P0): read-only, cakupan WO yang sama dengan GET /work-orders/{id}.
        Route::get('/work-orders/{workOrder}/reports/by-client-request-id/{clientRequestId}', [WorkOrderController::class, 'reportByClientRequestId'])
            ->name('work-orders.reports.by-client-request-id');
        Route::get('/work-orders/{workOrder}/escalations/by-client-request-id/{clientRequestId}', [WorkOrderController::class, 'escalationByClientRequestId'])
            ->name('work-orders.escalations.by-client-request-id');

        // WP-06: laporan gangguan internal POSKO (flag INCIDENT_REPORTING_ENABLED untuk tulis).
        Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
        Route::post('/incidents', [IncidentController::class, 'store'])->name('incidents.store');
        Route::get('/incidents/by-client-request-id/{clientRequestId}', [IncidentController::class, 'showByClientRequestId'])
            ->name('incidents.by-client-request-id');
        Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->whereUuid('incident')->name('incidents.show');
        Route::post('/incidents/{incident}/recovery', [IncidentController::class, 'recovery'])->whereUuid('incident')->name('incidents.recovery');
        Route::post('/incidents/{incident}/corrections', [IncidentController::class, 'correction'])->whereUuid('incident')->name('incidents.corrections');
        Route::get('/incidents/{incident}/media/{media}', [IncidentController::class, 'media'])
            ->whereUuid('incident')->whereUuid('media')->name('incidents.media');

        // WP-05: riwayat observasi vegetasi per ID POHON (ROW/INSPEKSI, baca saja).
        Route::get('/vegetation/{idPohon}/observations', [VegetationObservationController::class, 'index'])
            ->where('idPohon', '[^/]{1,64}')
            ->name('vegetation.observations');
        Route::get('/inspections', [InspectionController::class, 'index'])->name('inspections.index');
        Route::post('/inspections', [InspectionController::class, 'store'])->name('inspections.store');
        // Rekonsiliasi setelah timeout: hanya membaca kunjungan tim sendiri yang sudah ter-commit.
        // Segmen statis "by-client-request-id" tidak bentrok dengan rute detail {inspection} (UUID).
        Route::get('/inspections/by-client-request-id/{clientRequestId}', [InspectionController::class, 'showByClientRequestId'])
            ->name('inspections.by-client-request-id');
        // WP-09A: detail kunjungan read-only (status validasi per temuan), cakupan tim sendiri.
        Route::get('/inspections/{inspection}', [InspectionController::class, 'show'])
            ->whereUuid('inspection')
            ->name('inspections.show');
        // WP-09B: foto bukti temuan INSPEKSI (read-only, tim pemilik kunjungan).
        Route::get('/inspections/{inspection}/findings/{finding}/media/{media}', [InspectionController::class, 'media'])
            ->whereUuid('inspection')->whereUuid('finding')->whereUuid('media')
            ->name('inspections.media');

        // PASILA POSKO: sesi dibuat server; temuan per titik (satu per request) dan laporan nihil.
        Route::get('/pasila', [PasilaController::class, 'index'])->name('pasila.index');
        Route::get('/pasila/{pasilaSession}', [PasilaController::class, 'show'])->whereUuid('pasilaSession')->name('pasila.show');
        Route::post('/pasila/{pasilaSession}/findings', [PasilaController::class, 'storeFinding'])->whereUuid('pasilaSession')->name('pasila.findings.store');
        Route::post('/pasila/{pasilaSession}/nil-report', [PasilaController::class, 'storeNilReport'])->whereUuid('pasilaSession')->name('pasila.nil-report.store');
        Route::post('/pasila/{pasilaSession}/close', [PasilaController::class, 'close'])->whereUuid('pasilaSession')->name('pasila.close');
        // Rekonsiliasi temuan PASILA: read-only, cakupan sesi Posko tim.
        Route::get('/pasila/{pasilaSession}/findings/by-client-request-id/{clientRequestId}', [PasilaController::class, 'findingByClientRequestId'])
            ->whereUuid('pasilaSession')
            ->name('pasila.findings.by-client-request-id');

        // P0 POSKO yang sudah menjadi pekerjaan; pelaksanaan lewat endpoint work-orders.
        Route::get('/p0', [P0Controller::class, 'index'])->name('p0.index');
        // WP-03 P0 lapangan (flag P0_FIELD_WORKFLOW_ENABLED, default mati → 403 FIELD_P0_DISABLED).
        Route::post('/p0', [P0Controller::class, 'store'])->name('p0.store');
        Route::post('/p0/{p0}/to-finding', [P0Controller::class, 'toFinding'])->whereUuid('p0')->name('p0.to-finding');
        // Rekonsiliasi read-only; aktif tanpa flag agar kiriman yang sempat diterima tetap bisa dicek.
        Route::get('/p0/by-client-request-id/{clientRequestId}', [P0Controller::class, 'showByClientRequestId'])
            ->name('p0.by-client-request-id');
        Route::get('/p0/{p0}/findings/by-client-request-id/{clientRequestId}', [P0Controller::class, 'findingByClientRequestId'])
            ->whereUuid('p0')
            ->name('p0.findings.by-client-request-id');
        Route::get('/p0/{p0}', [P0Controller::class, 'show'])
            ->whereUuid('p0')
            ->name('p0.show');
        Route::get('/p0/{p0}/media/{media}', [P0Controller::class, 'media'])
            ->whereUuid('p0')
            ->whereUuid('media')
            ->name('p0.media');
        // WP-09B: foto temuan lapangan hasil konversi P0 (berbeda dari foto temuan sumber di atas).
        Route::get('/p0/{p0}/field-finding/media/{media}', [P0Controller::class, 'fieldFindingMedia'])
            ->whereUuid('p0')
            ->whereUuid('media')
            ->name('p0.field-finding-media');
    });
});
