<?php

namespace Tests\Feature;

use App\Models\IpEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * En-têtes HTTP de sécurité posés sur TOUTES les réponses par le middleware
 * global SecurityHeaders (back-office Inertia, /api/v1, réponses d'erreur JSON).
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_active' => true]);
    }

    public function test_une_page_back_office_porte_les_entetes_de_securite(): void
    {
        $response = $this->actingAs($this->admin())->get('/admin');

        $response->assertOk();
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeader('Content-Security-Policy');
    }

    public function test_la_csp_par_defaut_autorise_self_et_le_style_inline(): void
    {
        $csp = $this->actingAs($this->admin())->get('/admin')
            ->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        // script-src ne doit PAS être relâché en 'unsafe-inline'.
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
    }

    public function test_hsts_present_en_https(): void
    {
        $response = $this->actingAs($this->admin())->get('https://localhost/admin');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_hsts_absent_en_http(): void
    {
        $response = $this->actingAs($this->admin())->get('/admin');

        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_preload_configurable(): void
    {
        config(['ebp.security.headers.hsts_preload' => true]);

        $this->actingAs($this->admin())
            ->get('https://localhost/admin')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
    }

    public function test_la_route_api_ping_porte_les_entetes(): void
    {
        $response = $this->getJson('/api/v1/ping');

        $response->assertOk();
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy');
    }

    public function test_mode_report_only_change_le_nom_de_lentete(): void
    {
        config(['ebp.security.headers.csp_report_only' => true]);

        $response = $this->getJson('/api/v1/ping');

        $response->assertHeader('Content-Security-Policy-Report-Only');
        $response->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_csp_desactivable(): void
    {
        config(['ebp.security.headers.csp_enabled' => false]);

        $response = $this->getJson('/api/v1/ping');

        $response->assertHeaderMissing('Content-Security-Policy');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
        // Les autres en-têtes restent posés.
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_une_erreur_json_403_ip_bloquee_porte_les_entetes_et_reste_intacte(): void
    {
        IpEntry::create(['ip' => '203.0.113.77', 'status' => 'blocked']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->getJson('/api/v1/ping');

        // Le corps JSON d'erreur n'est pas altéré.
        $response->assertStatus(403)->assertJson(['error' => 'ip_blocked']);
        // Les en-têtes de sécurité sont bien posés même sur cette réponse d'erreur.
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Content-Security-Policy');
    }

    public function test_une_erreur_json_du_proxy_racine_porte_les_entetes(): void
    {
        // Requête proxy sans jeton d'app → erreur JSON d'auth (401), produite par
        // app.token en amont du contrôleur. Elle doit quand même porter les en-têtes.
        $response = $this->getJson('/gescom/api/v1/Inexistant/999');

        $response->assertStatus(401);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Content-Security-Policy');
    }

    // --- Tableau de bord Horizon : seule exception à la CSP stricte ---

    private function horizonCsp(): array
    {
        $response = $this->actingAs($this->admin())->get('/horizon');
        $response->assertOk();

        $csp = (string) $response->headers->get('Content-Security-Policy');
        preg_match("/'nonce-([^']+)'/", $csp, $m);

        return [$csp, $m[1] ?? null, $response->getContent()];
    }

    public function test_horizon_recoit_un_nonce_transmis_a_son_gabarit(): void
    {
        [$csp, $nonce, $html] = $this->horizonCsp();

        $this->assertNotNull($nonce, 'La CSP d\'Horizon doit porter un nonce.');
        // Le script en ligne et les styles d'Horizon portent ce même nonce.
        $this->assertStringContainsString('<script type="module" nonce="'.$nonce.'"', $html);
        $this->assertStringContainsString('<style nonce="'.$nonce.'"', $html);
    }

    public function test_horizon_autorise_eval_et_sa_police_sans_unsafe_inline_en_script(): void
    {
        [$csp] = $this->horizonCsp();

        $this->assertMatchesRegularExpression("/script-src [^;]*'unsafe-eval'/", $csp);
        $this->assertMatchesRegularExpression('#style-src [^;]*https://fonts\.bunny\.net#', $csp);
        $this->assertMatchesRegularExpression('#font-src [^;]*https://fonts\.bunny\.net#', $csp);
        $this->assertDoesNotMatchRegularExpression("/script-src [^;]*'unsafe-inline'/", $csp);
        // Un nonce dans style-src neutraliserait son 'unsafe-inline' : il n'y est pas.
        $this->assertDoesNotMatchRegularExpression("/style-src [^;]*'nonce-/", $csp);
    }

    public function test_le_nonce_horizon_change_a_chaque_requete(): void
    {
        [, $first] = $this->horizonCsp();
        [, $second] = $this->horizonCsp();

        $this->assertNotNull($first);
        $this->assertNotSame($first, $second);
    }

    public function test_le_back_office_garde_la_csp_stricte(): void
    {
        $csp = (string) $this->actingAs($this->admin())->get('/admin')
            ->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $this->assertStringNotContainsString("'nonce-", $csp);
        $this->assertStringNotContainsString('fonts.bunny.net', $csp);
    }

    public function test_horizon_cree_script_src_si_la_csp_configuree_nen_a_pas(): void
    {
        config(['ebp.security.headers.csp' => "default-src 'self'"]);

        [$csp, $nonce] = $this->horizonCsp();

        $this->assertStringContainsString("script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'", $csp);
    }
}
