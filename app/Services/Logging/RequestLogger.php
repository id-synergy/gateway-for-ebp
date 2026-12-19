<?php

namespace App\Services\Logging;

use App\Models\RequestLog;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Journalisation hybride d'un appel : métadonnées en base (request_logs) + corps de réponse en fichier.
 * Rétention 365 j par défaut, corps compressés en gzip après un jour et plafonnés en taille
 * (voir ebp:logs:purge). Aucun secret dans les métas.
 */
class RequestLogger
{
    /** Disque de stockage des corps de réponse. */
    public const DISK = 'local';
    public const DIR = 'ebp-logs';

    /** Sous-dossier des résultats de jobs (même disque, hors journal des appels). */
    public const JOB_RESULTS_DIR = self::DIR.'/job-results';

    /** Extension ajoutée à un corps compressé par la purge. */
    public const GZIP_EXTENSION = '.gz';

    /**
     * Enregistre un appel. $meta contient les champs de métadonnées (sans secret).
     * $body est le corps brut de la réponse (écrit en fichier si non vide).
     *
     * @param  array<string,mixed>  $meta
     */
    public function record(array $meta, ?string $body = null): RequestLog
    {
        $bodyPath = null;
        $size = null;

        if ($body !== null && $body !== '') {
            $bodyPath = $this->storeBody($body);
            $size = strlen($body);
        }

        return RequestLog::create(array_merge([
            'occurred_at' => now(),
            'success' => false,
        ], $meta, [
            'response_body_path' => $bodyPath,
            'response_size' => $size,
        ]));
    }

    /**
     * Relit le corps d'une réponse journalisée, compressé (`.gz`) ou non.
     * Renvoie null si le fichier n'existe plus (purgé par le plafond de taille, par exemple).
     */
    public static function readBody(?string $path): ?string
    {
        if (! $path || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }

        $raw = Storage::disk(self::DISK)->get($path);

        if (! self::isCompressed($path)) {
            return $raw;
        }

        $decoded = gzdecode((string) $raw);

        return $decoded === false ? null : $decoded;
    }

    public static function isCompressed(string $path): bool
    {
        return str_ends_with($path, self::GZIP_EXTENSION);
    }

    protected function storeBody(string $body): string
    {
        $path = self::DIR.'/'.now()->format('Y/m/d').'/'.Str::uuid()->toString().'.json';
        Storage::disk(self::DISK)->put($path, $body);

        return $path;
    }
}
