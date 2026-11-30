<?php

namespace Tests\Feature\Operations;

use App\Models\FieldTeam;
use App\Models\WorkOrderReport;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MobileWorkOrderMediaTest extends OperationsTestCase
{
    public function test_report_photos_are_private_and_scoped_to_the_work_order(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $otherWo = $this->createApkukWorkOrder($this->apkuk());

        $account = $this->fieldAccount(
            $this->poskoTeam,
            'media_posko'
        );

        $this->actingAs($account, 'sanctum');

        $base = "/api/v1/mobile/work-orders/{$wo->id}";

        $this->postJson("$base/start")->assertOk();

        $this->post("$base/reports", [
            'client_request_id' => 'media-test-1',
            'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI,
            'installed_quantity' => 3,
            'latitude' => -5.2,
            'longitude' => 105.7,
            'personnel_ids' => [$this->poskoPerson->id],
            'photos_before' => [$this->photo('before.jpg')],
            'photos_after' => [$this->photo('after.jpg')],
        ], ['Accept' => 'application/json'])->assertCreated();

        $report = $wo->reports()->sole();

        $response = $this->getJson($base)
            ->assertOk()
            ->assertJsonCount(2, 'data.reports.0.photos');

        $photos = collect($response->json('data.reports.0.photos'));

        $this->assertEqualsCanonicalizing(
            ['BEFORE', 'AFTER'],
            $photos->pluck('type')->all()
        );

        foreach ($photos as $metadata) {
            $photo = $report->media()
                ->whereKey($metadata['id'])
                ->sole();

            $this->assertArrayNotHasKey('disk', $metadata);
            $this->assertArrayNotHasKey('storage_path', $metadata);
            $this->assertArrayNotHasKey('sha256', $metadata);

            $this->assertSame(
                "$base/media/{$photo->id}",
                $metadata['url']
            );

            $download = $this->get($metadata['url'], [
                'Accept' => 'application/json',
            ])->assertOk();

            $download->assertHeader(
                'X-Content-Type-Options',
                'nosniff'
            );

            $this->assertStringContainsString(
                'no-store',
                $download->headers->get('Cache-Control')
            );

            $this->assertSame(
                Storage::disk($photo->disk)->get($photo->storage_path),
                $download->streamedContent()
            );

            // WO lain tidak boleh dipakai untuk
            // mengambil foto WO ini.
            $this->getJson(
                "/api/v1/mobile/work-orders/{$otherWo->id}/media/{$photo->id}"
            )->assertNotFound();
        }

        $this->getJson("$base/media/".Str::uuid())
            ->assertNotFound();

        $url = $photos->first()['url'];

        $otherTeam = FieldTeam::create([
            'code' => 'POSKO-MEDIA-B',
            'name' => 'Tim media B',
            'role' => 'POSKO',
            'posko_id' => $this->posko->id,
        ]);

        $wo->forceFill([
            'field_team_id' => $this->poskoTeam->id,
        ])->save();

        $outsider = $this->fieldAccount(
            $otherTeam,
            'media_outsider'
        );

        $this->actingAs($outsider, 'sanctum');

        $this->getJson($url)->assertNotFound();

        $this->actingAs($account, 'sanctum');

        $missing = $report->media()
            ->whereKey($photos->first()['id'])
            ->sole();

        Storage::disk($missing->disk)
            ->delete($missing->storage_path);

        $this->getJson($url)->assertNotFound();
    }

    public function test_report_media_requires_authentication(): void
    {
        $wo = Str::uuid();
        $photo = Str::uuid();

        $this->getJson(
            "/api/v1/mobile/work-orders/$wo/media/$photo"
        )->assertUnauthorized();
    }

    public function test_work_order_without_reports_has_empty_report_list(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());

        $account = $this->fieldAccount(
            $this->poskoTeam,
            'media_empty'
        );

        $this->actingAs($account, 'sanctum');

        $this->getJson("/api/v1/mobile/work-orders/{$wo->id}")
            ->assertOk()
            ->assertJsonPath('data.reports', []);
    }
}
