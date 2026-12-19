<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Horizon\Horizon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pose les en-têtes HTTP de sécurité sur TOUTES les réponses de la gateway
 * (back-office Inertia, /api/v1, proxy EBP racine).
 *
 * Middleware « après » : il n'inspecte pas la requête pour la rejeter, il décore
 * seulement la réponse produite par la chaîne. Les en-têtes s'AJOUTENT — si une
 * réponse fixe déjà l'un d'eux (cas rare, ex. un contrôleur spécifique), on ne
 * l'écrase pas. Il ne touche donc ni au corps JSON des erreurs, ni au comportement
 * de block.ip / throttle / app.token.
 *
 * Tous les en-têtes sont configurables via config/ebp.php (section security.headers).
 * La CSP peut être déployée en mode report-only (observation sans blocage) avant
 * d'être passée en mode bloquant.
 *
 * Exception unique : le tableau de bord Horizon (réservé aux admins actifs). Son gabarit
 * injecte ses styles et son script en ligne et compile ses vues Vue dans le navigateur
 * (`new Function`). Sur ses seules pages, la CSP reçoit donc un nonce par requête, transmis
 * à Horizon, plus `'unsafe-eval'` et la police de son gabarit (fonts.bunny.net). Partout
 * ailleurs, la CSP reste stricte.
 */
class SecurityHeaders
{
    /** Sources de la police chargée par le gabarit d'Horizon. */
    private const HORIZON_FONT_HOST = 'https://fonts.bunny.net';

    public function handle(Request $request, Closure $next): Response
    {
        // Le nonce doit être connu d'Horizon AVANT le rendu de sa vue.
        $horizonNonce = $this->isHorizon($request) ? $this->horizonNonce() : null;

        $response = $next($request);

        $config = (array) config('ebp.security.headers', []);

        $this->setIfAbsent($response, 'X-Content-Type-Options', 'nosniff');
        $this->setIfAbsent($response, 'X-Frame-Options', (string) ($config['frame_options'] ?? 'DENY'));
        $this->setIfAbsent($response, 'Referrer-Policy', (string) ($config['referrer_policy'] ?? 'strict-origin-when-cross-origin'));

        if (! empty($config['permissions_policy'])) {
            $this->setIfAbsent($response, 'Permissions-Policy', (string) $config['permissions_policy']);
        }

        // HSTS : uniquement en HTTPS. En clair, poser HSTS n'a pas de sens et peut
        // rendre un environnement HTTP inaccessible après un premier passage HTTPS.
        if ($request->isSecure()) {
            $this->setIfAbsent($response, 'Strict-Transport-Security', $this->buildHsts($config));
        }

        if (! empty($config['csp_enabled']) && ! empty($config['csp'])) {
            $header = ! empty($config['csp_report_only'])
                ? 'Content-Security-Policy-Report-Only'
                : 'Content-Security-Policy';

            $csp = (string) $config['csp'];
            if ($horizonNonce !== null) {
                $csp = $this->relaxForHorizon($csp, $horizonNonce);
            }

            $this->setIfAbsent($response, $header, $csp);
        }

        return $response;
    }

    /** La requête vise-t-elle le tableau de bord Horizon (pages et API interne) ? */
    private function isHorizon(Request $request): bool
    {
        $path = trim((string) config('horizon.path', 'horizon'), '/');

        return $path !== '' && $request->is($path, $path.'/*');
    }

    /** Génère un nonce pour cette requête et le transmet au gabarit d'Horizon. */
    private function horizonNonce(): string
    {
        $nonce = base64_encode(random_bytes(18));
        Horizon::cspNonce($nonce);

        return $nonce;
    }

    /**
     * Assouplit la CSP pour Horizon seulement : nonce + `'unsafe-eval'` sur script-src
     * (script en ligne, gabarits Vue compilés dans le navigateur), police de son gabarit
     * sur style-src et font-src. style-src garde son `'unsafe-inline'` : y ajouter un
     * nonce le neutraliserait.
     */
    private function relaxForHorizon(string $csp, string $nonce): string
    {
        $csp = $this->addSources($csp, 'script-src', ["'nonce-{$nonce}'", "'unsafe-eval'"]);
        $csp = $this->addSources($csp, 'style-src', [self::HORIZON_FONT_HOST]);

        return $this->addSources($csp, 'font-src', [self::HORIZON_FONT_HOST]);
    }

    /**
     * Ajoute des sources à une directive CSP ; si la directive n'existe pas, elle est créée
     * à partir de `'self'` (sans elle, le navigateur retomberait sur default-src).
     *
     * @param  list<string>  $sources
     */
    private function addSources(string $csp, string $directive, array $sources): string
    {
        $parts = array_values(array_filter(array_map('trim', explode(';', $csp)), fn ($p) => $p !== ''));
        $found = false;

        foreach ($parts as $i => $part) {
            $tokens = preg_split('/\s+/', $part);
            if (strtolower($tokens[0]) === $directive) {
                $parts[$i] = implode(' ', array_unique(array_merge($tokens, $sources)));
                $found = true;
            }
        }

        if (! $found) {
            $parts[] = implode(' ', array_merge([$directive, "'self'"], $sources));
        }

        return implode('; ', $parts);
    }

    /**
     * Construit la valeur de l'en-tête Strict-Transport-Security.
     */
    private function buildHsts(array $config): string
    {
        $value = 'max-age='.(int) ($config['hsts_max_age'] ?? 31536000);

        if (! empty($config['hsts_include_subdomains'])) {
            $value .= '; includeSubDomains';
        }

        if (! empty($config['hsts_preload'])) {
            $value .= '; preload';
        }

        return $value;
    }

    /**
     * N'ajoute l'en-tête que s'il n'est pas déjà présent sur la réponse :
     * on décore, on ne remplace pas ce qu'un contrôleur aurait fixé exprès.
     */
    private function setIfAbsent(Response $response, string $name, string $value): void
    {
        if ($value === '' || $response->headers->has($name)) {
            return;
        }

        $response->headers->set($name, $value);
    }
}
