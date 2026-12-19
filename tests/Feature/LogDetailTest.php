<?php

namespace Tests\Feature;

use App\Models\RequestLog;
use App\Models\User;
use App\Services\Logging\RequestLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LogDetailTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_detail_dun_log_montre_le_corps(): void
    {
        Storage::fake('local');

        $log = app(RequestLogger::class)->record(
            ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Clients', 'http_status' => 200, 'success' => true],
            '{"results":[{"id":"C1"}]}'
        );

        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get("/admin/logs/{$log->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/LogDetail')
                ->where('log.endpoint', 'gescom/api/v1/Clients')
                ->where('body', fn ($b) => $b !== null && str_contains($b, 'C1')));
    }

    public function test_le_detail_dun_log_lit_un_corps_compresse(): void
    {
        Storage::fake('local');

        $path = RequestLogger::DIR.'/2026/12/01/ancien.json.gz';
        Storage::disk('local')->put($path, gzencode('{"results":[{"id":"GZ1"}]}'));
        $log = RequestLog::create([
            'occurred_at' => now()->subDays(3), 'method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items',
            'http_status' => 200, 'success' => true, 'response_body_path' => $path,
        ]);

        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get("/admin/logs/{$log->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('body', fn ($b) => $b !== null && str_contains($b, 'GZ1')));
    }

    public function test_le_detail_dun_log_sans_corps_reste_affichable(): void
    {
        Storage::fake('local');

        // Corps retiré par le plafond de taille : métadonnées conservées, corps absent.
        $log = RequestLog::create([
            'occurred_at' => now()->subDays(100), 'method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items',
            'http_status' => 200, 'success' => true, 'response_body_path' => null,
        ]);

        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get("/admin/logs/{$log->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('body', null));
    }
}
