<?php

namespace Tests\Feature\Operations;

use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\InspectionFindingMedia;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * WP-09B — penutupan gap akhir kontrak mobile.
 * B7: foto temuan INSPEKSI dapat dibaca petugas INSPEKSI tim sendiri (read-only, privat) dan
 * direferensikan dari GET /inspections/{id}. B6 (koreksi oleh petugas) belum diimplementasikan:
 * butuh migration + keputusan bisnis; uji di sini memastikan tidak ada endpoint setengah jadi.
 * Data simulasi pada database uji terisolasi (SQLite in-memory).
 */
class MobileApiFinalGapWp09bTest extends OperationsTestCase
{
    private User $inspector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inspector = $this->fieldAccount($this->inspeksiTeam, 'inspeksi_hp');
    }

    public function test_inspection_detail_lists_finding_photos_and_media_is_served_privately(): void
    {
        $visit = $this->submit('ins-b7')->assertCreated();
        $inspectionId = $visit->json('data.id');
        $finding = InspectionFinding::query()->sole();
        $media = $finding->media()->orderBy('id')->get();
        $this->assertCount(2, $media);

        $detail = $this->as($this->inspector)->getJson("/api/v1/mobile/inspections/{$inspectionId}")->assertOk()
            ->assertJsonCount(2, 'data.findings.0.photos')
            ->assertJsonPath('data.findings.0.photo_count', 2)
            ->assertJsonPath('data.findings.0.photos.0.id', $media[0]->id)
            ->assertJsonPath('data.findings.0.photos.0.mime_type', 'image/jpeg')
            ->assertJsonMissingPath('data.findings.0.photos.0.storage_path')
            ->assertJsonMissingPath('data.findings.0.photos.0.disk');
        $url = $detail->json('data.findings.0.photos.0.url');
        $this->assertSame("/api/v1/mobile/inspections/{$inspectionId}/findings/{$finding->id}/media/{$media[0]->id}", $url);

        $response = $this->as($this->inspector)->get($url)->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_media_access_is_scoped_to_own_team_role_and_matching_relation(): void
    {
        $this->submit('ins-a')->assertCreated();
        $finding = InspectionFinding::query()->sole();
        $photo = $finding->media()->orderBy('id')->first();
        $url = "/api/v1/mobile/inspections/{$finding->inspection_id}/findings/{$finding->id}/media/{$photo->id}";

        // Tim INSPEKSI lain → 404 (tanpa membocorkan keberadaan); peran non-INSPEKSI → 403.
        [$otherTeam, $otherAccount] = $this->otherInspeksiTeam();
        $this->as($otherAccount)->get($url)->assertNotFound();
        $this->as($otherAccount)->getJson("/api/v1/mobile/inspections/{$finding->inspection_id}")->assertNotFound();
        $this->as($this->fieldAccount($this->poskoTeam, 'posko_hp'))->get($url)->assertForbidden();

        // Media milik temuan lain / kunjungan lain tidak dapat dibaca lewat ID temuan atau kunjungan yang salah.
        $this->submit('ins-b', $otherAccount, $otherTeam)->assertCreated();
        $foreign = InspectionFinding::query()->whereKeyNot($finding->id)->sole();
        $foreignPhoto = $foreign->media()->first();
        $this->as($this->inspector)->get("/api/v1/mobile/inspections/{$finding->inspection_id}/findings/{$finding->id}/media/{$foreignPhoto->id}")->assertNotFound();
        $this->as($otherAccount)->get("/api/v1/mobile/inspections/{$foreign->inspection_id}/findings/{$foreign->id}/media/{$photo->id}")->assertNotFound();
        $this->as($this->inspector)->get("/api/v1/mobile/inspections/{$foreign->inspection_id}/findings/{$finding->id}/media/{$photo->id}")->assertNotFound();
        $this->as($this->inspector)->get('/api/v1/mobile/inspections/'.Str::uuid()."/findings/{$finding->id}/media/{$photo->id}")->assertNotFound();
        // ID bukan UUID ditolak di level route.
        $this->as($this->inspector)->get("/api/v1/mobile/inspections/{$finding->inspection_id}/findings/{$finding->id}/media/../../x")->assertNotFound();
    }

    public function test_missing_file_and_legacy_finding_without_media_are_handled(): void
    {
        $this->submit('ins-missing')->assertCreated();
        $finding = InspectionFinding::query()->sole();
        $photo = $finding->media()->orderBy('id')->first();
        Storage::disk($photo->disk)->delete($photo->storage_path);
        $this->as($this->inspector)->get("/api/v1/mobile/inspections/{$finding->inspection_id}/findings/{$finding->id}/media/{$photo->id}")
            ->assertNotFound()->assertJsonPath('message', 'Foto temuan tidak ditemukan.');
        $this->assertSame(2, InspectionFindingMedia::query()->count(), 'Baris media tidak dihapus/diubah.');

        // Record lama tanpa media: daftar foto kosong, bukan error.
        InspectionFindingMedia::query()->delete();
        $this->as($this->inspector)->getJson("/api/v1/mobile/inspections/{$finding->inspection_id}")->assertOk()
            ->assertJsonPath('data.findings.0.photos', [])
            ->assertJsonPath('data.findings.0.photo_count', 0);
    }

    public function test_detail_photo_loading_does_not_grow_queries_per_finding(): void
    {
        $this->submit('ins-one')->assertCreated();
        $one = Inspection::query()->where('client_request_id', 'ins-one')->sole();
        $this->submit('ins-three', null, null, ['findings' => array_fill(0, 3, [
            'finding_code' => 'POHON_DEKAT', 'description' => 'Pohon condong ke JTM',
            'latitude' => -5.21, 'longitude' => 105.71, 'photos' => [$this->photo()],
        ])])->assertCreated();
        $three = Inspection::query()->where('client_request_id', 'ins-three')->sole();

        $countFor = function (Inspection $visit): int {
            $client = $this->as($this->inspector);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $client->getJson("/api/v1/mobile/inspections/{$visit->id}")->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->assertSame($countFor($one), $countFor($three));
    }

    public function test_existing_reconciliation_contract_is_unchanged(): void
    {
        $this->submit('ins-rekon')->assertCreated();
        $this->as($this->inspector)->getJson('/api/v1/mobile/inspections/by-client-request-id/ins-rekon')->assertOk()
            ->assertExactJsonStructure([
                'data' => ['client_request_id', 'submission_status', 'id', 'code', 'visited_at', 'received_at', 'has_finding', 'finding_count',
                    'findings_by_validation_status' => ['MENUNGGU_VALIDASI', 'DISETUJUI', 'DITOLAK'],
                    'findings' => [['id', 'finding_code', 'validation_status', 'photo_count']]],
                'meta' => ['server_time'],
            ]);
    }

    public function test_b6_field_officer_correction_is_not_exposed_until_design_is_approved(): void
    {
        $mobileCorrection = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/mobile/inspections') && Str::contains($route->uri(), ['correct', 'koreksi']));
        $this->assertCount(0, $mobileCorrection, 'Koreksi temuan oleh petugas (B6) masih menunggu keputusan desain/migration.');
        // Jalur TL/Admin yang ada tetap tersedia.
        $this->assertTrue(Route::has('admin.inspeksi.findings.request-correction'));
        $this->assertTrue(Route::has('admin.inspeksi.findings.correct'));
    }

    private function as(User $user): static
    {
        auth()->forgetGuards();

        return $this->withToken($user->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }

    /** @param  array<string, mixed>  $overrides */
    private function submit(string $clientRequestId, ?User $account = null, ?FieldTeam $team = null, array $overrides = []): TestResponse
    {
        $team ??= $this->inspeksiTeam;

        return $this->as($account ?? $this->inspector)->post('/api/v1/mobile/inspections', $overrides + [
            'client_request_id' => $clientRequestId,
            'penyulang_id' => $this->penyulang->id,
            'visited_at' => '2026-10-28 08:00:00',
            'latitude' => -5.2, 'longitude' => 105.7,
            'personnel_ids' => [$team->personnel()->first()->id],
            'findings' => [[
                'finding_code' => 'POHON_DEKAT', 'description' => 'Pohon condong ke JTM',
                'latitude' => -5.21, 'longitude' => 105.71, 'photos' => [$this->photo(), $this->photo('dua.jpg')],
            ]],
        ]);
    }

    /** @return array{0: FieldTeam, 1: User} */
    private function otherInspeksiTeam(): array
    {
        $team = FieldTeam::create(['code' => 'INSPEKSI-2', 'name' => 'Tim Inspeksi 2', 'role' => 'INSPEKSI']);
        $team->personnel()->create(['name' => 'Dodi Inspeksi']);

        return [$team, $this->fieldAccount($team, 'inspeksi_lain')];
    }
}
