<?php

namespace App\Console\Commands;

use App\Mail\LogsPurgeFailedMail;
use App\Models\GatewayJob;
use App\Models\RequestLog;
use App\Services\Alerts\AlertService;
use App\Services\Logging\RequestLogger;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Entretien quotidien du journal des appels (voir routes/console.php), dans cet ordre :
 *
 * 1. Purge par âge : logs (métas + corps) et résultats de jobs au-delà de la rétention (365 j).
 * 2. Compression gzip des corps de réponse de plus d'un jour (`.json` → `.json.gz`).
 * 3. Plafond de taille : si les corps dépassent la taille maximale (5 Go), les plus anciens sont
 *    supprimés jusqu'à repasser sous le plafond. Leurs métadonnées restent consultables jusqu'à
 *    la fin de la rétention : seul le corps disparaît.
 *
 * On garde donc 365 jours complets OU 5 Go de corps compressés, selon la limite atteinte en premier.
 */
class PurgeLogs extends Command
{
    protected $signature = 'ebp:logs:purge';

    protected $description = 'Purge, compresse et plafonne les logs d\'appels EBP et les résultats de jobs';

    public function handle(AlertService $alerts): int
    {
        $logsDays = (int) config('ebp.retention.logs_days');
        $jobDays = (int) config('ebp.retention.job_results_days');
        $compressAfterDays = (int) config('ebp.retention.logs_compress_after_days');
        $maxMb = (int) config('ebp.retention.logs_max_mb');

        try {
            $logs = $this->purgeRequestLogs($logsDays);
            $jobs = $this->purgeJobResults($jobDays);
            [$compressed, $savedBytes] = $this->compressBodies($compressAfterDays);
            [$trimmed, $totalBytes] = $this->enforceSizeCap($maxMb);

            $this->info("Purge terminée : {$logs} log(s) > {$logsDays} j, {$jobs} job(s) > {$jobDays} j.");
            $this->info(sprintf(
                'Compression : %d corps gzip (%s économisés). Plafond %d Mo : %d corps ancien(s) supprimé(s), %s occupés.',
                $compressed, $this->human($savedBytes), $maxMb, $trimmed, $this->human($totalBytes),
            ));
        } catch (\Throwable $e) {
            $alerts->send(
                LogsPurgeFailedMail::ALERT_TYPE,
                new LogsPurgeFailedMail('purge', $e->getMessage()),
            );

            $this->error('Purge échouée : '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function purgeRequestLogs(int $days): int
    {
        $cutoff = now()->subDays($days);
        $disk = $this->disk();
        $count = 0;

        RequestLog::where('occurred_at', '<', $cutoff)
            ->chunkById(500, function ($logs) use ($disk, &$count) {
                foreach ($logs as $log) {
                    if ($log->response_body_path) {
                        $disk->delete($log->response_body_path);
                    }
                    $log->delete();
                    $count++;
                }
            });

        return $count;
    }

    protected function purgeJobResults(int $days): int
    {
        $cutoff = now()->subDays($days);
        $disk = $this->disk();
        $count = 0;

        GatewayJob::whereNotNull('finished_at')
            ->where('finished_at', '<', $cutoff)
            ->chunkById(500, function ($jobs) use ($disk, &$count) {
                foreach ($jobs as $job) {
                    if ($job->result_path) {
                        $disk->delete($job->result_path);
                    }
                    $job->delete();
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Compresse en gzip les corps de plus de $days jours encore en clair. 0 désactive la compression.
     *
     * @return array{0:int,1:int} [nombre de corps compressés, octets économisés]
     */
    protected function compressBodies(int $days): array
    {
        if ($days <= 0) {
            return [0, 0];
        }

        $disk = $this->disk();
        $count = 0;
        $saved = 0;

        RequestLog::whereNotNull('response_body_path')
            ->where('response_body_path', 'not like', '%'.RequestLogger::GZIP_EXTENSION)
            ->where('occurred_at', '<', now()->subDays($days))
            ->chunkById(500, function ($logs) use ($disk, &$count, &$saved) {
                foreach ($logs as $log) {
                    $path = $log->response_body_path;
                    if (! $disk->exists($path)) {
                        continue;
                    }

                    $raw = (string) $disk->get($path);
                    $gz = gzencode($raw, 6);
                    if ($gz === false) {
                        continue;
                    }

                    // On écrit le .gz AVANT de supprimer l'original : une coupure en cours de route
                    // laisse au pire un doublon, jamais un corps perdu.
                    $gzPath = $path.RequestLogger::GZIP_EXTENSION;
                    $disk->put($gzPath, $gz);
                    $log->forceFill(['response_body_path' => $gzPath])->saveQuietly();
                    $disk->delete($path);

                    $saved += strlen($raw) - strlen($gz);
                    $count++;
                }
            });

        return [$count, $saved];
    }

    /**
     * Supprime les corps les plus anciens tant que l'ensemble dépasse $maxMb. 0 désactive le plafond.
     * Les métadonnées sont conservées (corps marqué absent) jusqu'à la fin de la rétention.
     *
     * @return array{0:int,1:int} [nombre de corps supprimés, octets occupés après plafonnement]
     */
    protected function enforceSizeCap(int $maxMb): array
    {
        $disk = $this->disk();
        $total = $this->bodiesSize($disk);

        if ($maxMb <= 0) {
            return [0, $total];
        }

        $max = $maxMb * 1024 * 1024;
        $count = 0;

        if ($total <= $max) {
            return [0, $total];
        }

        RequestLog::whereNotNull('response_body_path')
            ->chunkById(500, function ($logs) use ($disk, $max, &$total, &$count) {
                foreach ($logs as $log) {
                    if ($total <= $max) {
                        return false;
                    }

                    $path = $log->response_body_path;
                    $size = $disk->exists($path) ? $disk->size($path) : 0;
                    $disk->delete($path);
                    $log->forceFill(['response_body_path' => null])->saveQuietly();

                    $total -= $size;
                    $count++;
                }
            });

        return [$count, $total];
    }

    /** Taille cumulée des corps d'appels sur disque (hors résultats de jobs). */
    protected function bodiesSize(Filesystem $disk): int
    {
        $prefix = RequestLogger::JOB_RESULTS_DIR.'/';
        $total = 0;

        foreach ($disk->allFiles(RequestLogger::DIR) as $file) {
            if (! str_starts_with($file, $prefix)) {
                $total += $disk->size($file);
            }
        }

        return $total;
    }

    protected function disk(): Filesystem
    {
        return Storage::disk(RequestLogger::DISK);
    }

    protected function human(int $bytes): string
    {
        return $bytes >= 1073741824
            ? round($bytes / 1073741824, 2).' Go'
            : round($bytes / 1048576, 1).' Mo';
    }
}
