<?php

namespace Tests\Feature\Operations;

use Illuminate\Support\Facades\DB;

/**
 * Request di atas post_max_size harus dijawab 413 JSON oleh ValidatePostSize sebelum autentikasi
 * dan routing, tanpa membuat transaksi. Ini menguji lapisan Laravel; perilaku PHP built-in server
 * (warning startup, display_errors) hanya dapat dibuktikan lewat uji HTTP runtime.
 */
class OversizedRequestTest extends OperationsTestCase
{
    public function test_oversized_post_returns_json_413_before_auth_and_creates_nothing(): void
    {
        $limit = (int) ini_parse_quantity((string) ini_get('post_max_size'));
        $this->assertGreaterThan(0, $limit, 'post_max_size harus terbatas agar tes bermakna');
        $server = ['CONTENT_LENGTH' => (string) ($limit + 1), 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'];
        $counts = fn () => [DB::table('inspections')->count(), DB::table('work_order_reports')->count(), DB::table('pasila_findings')->count()];
        $before = $counts();

        foreach (['/api/v1/mobile/inspections', '/api/v1/mobile/work-orders/00000000-0000-4000-8000-000000000000/reports',
            '/api/v1/mobile/pasila/00000000-0000-4000-8000-000000000000/findings', '/up'] as $uri) {
            $response = $this->call('POST', $uri, [], [], [], $server);

            $response->assertStatus(413);
            $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'), $uri);
            $this->assertSame(['message' => 'The POST data is too large.'], $response->json(), $uri);
            $this->assertStringNotContainsString('<br', $response->getContent());
        }
        $this->assertSame($before, $counts());

        // Tepat di batas: lolos ValidatePostSize, lalu ditolak autentikasi seperti biasa.
        $this->call('POST', '/api/v1/mobile/inspections', [], [], [], ['CONTENT_LENGTH' => (string) $limit] + $server)->assertUnauthorized();
    }
}
