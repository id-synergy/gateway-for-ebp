<?php

namespace Tests\Feature;

use App\Models\GatewayJob;
use App\Models\User;
use App\Services\Logging\RequestLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Couvre les commandes artisan du socle (déploiement et maintenance) :
 * gateway:create-admin, ebp:logs:purge, gateway:test-mail.
 */
class ConsoleCommandsTest extends TestCase
{
    use RefreshDatabase;

    // --- gateway:create-admin ---

    public function test_create_admin_cree_un_administrateur_actif(): void
    {
        $this->artisan('gateway:create-admin', [
            '--name' => 'Alice',
            '--email' => 'alice@example.com',
            '--password' => 'motdepasse-solide',
        ])->assertSuccessful();

        $user = User::where('email', 'alice@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('Alice', $user->name);
        $this->assertTrue($user->is_active);
        $this->assertFalse($user->is_default_contact);
    }

    public function test_create_admin_marque_le_contact_par_defaut(): void
    {
        $this->artisan('gateway:create-admin', [
            '--name' => 'Bob',
            '--email' => 'bob@example.com',
            '--password' => 'motdepasse-solide',
            '--default-contact' => true,
        ])->assertSuccessful();

        $this->assertTrue(User::where('email', 'bob@example.com')->first()->is_default_contact);
    }

    public function test_create_admin_met_a_jour_un_compte_existant(): void
    {
        User::factory()->create(['email' => 'carol@example.com', 'name' => 'Ancien']);

        $this->artisan('gateway:create-admin', [
            '--name' => 'Nouveau',
            '--email' => 'carol@example.com',
            '--password' => 'motdepasse-solide',
        ])->assertSuccessful();

        $this->assertSame(1, User::where('email', 'carol@example.com')->count());
        $this->assertSame('Nouveau', User::where('email', 'carol@example.com')->first()->name);
    }

    public function test_create_admin_refuse_un_mot_de_passe_trop_court(): void
    {
        $this->artisan('gateway:create-admin', [
            '--name' => 'Dan',
            '--email' => 'dan@example.com',
            '--password' => 'court',
        ])->assertFailed();

        $this->assertDatabaseMissing('users', ['email' => 'dan@example.com']);
    }

    public function test_create_admin_refuse_un_email_invalide(): void
    {
        $this->artisan('gateway:create-admin', [
            '--name' => 'Eve',
            '--email' => 'pas-un-email',
            '--password' => 'motdepasse-solide',
        ])->assertFailed();

        $this->assertSame(0, User::count());
    }

    // --- ebp:logs:purge ---

    public function test_purge_supprime_logs_et_corps_au_dela_de_la_retention(): void
    {
        Storage::fake(RequestLogger::DISK);
        config(['ebp.retention.logs_days' => 365]);

        // Log ancien avec corps en fichier : doit être purgé (méta + fichier).
        $old = app(RequestLogger::class)->record(
            ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Clients', 'occurred_at' => now()->subDays(400)],
            '{"old":true}',
        );
        $oldPath = $old->response_body_path;
        $this->assertNotNull($oldPath);
        Storage::disk(RequestLogger::DISK)->assertExists($oldPath);

        // Log récent : doit rester.
        $recent = app(RequestLogger::class)->record(
            ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items', 'occurred_at' => now()->subDays(5)],
            '{"recent":true}',
        );

        $this->artisan('ebp:logs:purge')->assertSuccessful();

        $this->assertDatabaseMissing('request_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('request_logs', ['id' => $recent->id]);
        Storage::disk(RequestLogger::DISK)->assertMissing($oldPath);
    }

    public function test_purge_supprime_les_resultats_de_jobs_anciens(): void
    {
        Storage::fake(RequestLogger::DISK);
        config(['ebp.retention.job_results_days' => 365]);

        $oldJob = GatewayJob::create([
            'public_id' => Str::uuid(), 'type' => 'simple', 'status' => 'done',
            'finished_at' => now()->subDays(400),
        ]);
        $recentJob = GatewayJob::create([
            'public_id' => Str::uuid(), 'type' => 'simple', 'status' => 'done',
            'finished_at' => now()->subDays(5),
        ]);

        $this->artisan('ebp:logs:purge')->assertSuccessful();

        $this->assertDatabaseMissing('gateway_jobs', ['id' => $oldJob->id]);
        $this->assertDatabaseHas('gateway_jobs', ['id' => $recentJob->id]);
    }

    public function test_purge_compresse_en_gzip_les_corps_de_plus_dun_jour(): void
    {
        Storage::fake(RequestLogger::DISK);
        config(['ebp.retention.logs_compress_after_days' => 1, 'ebp.retention.logs_max_mb' => 0]);
        $disk = Storage::disk(RequestLogger::DISK);

        $body = json_encode(['results' => array_fill(0, 200, ['id' => 'ART-001', 'caption' => 'Moteur'])]);
        $old = app(RequestLogger::class)->record(
            ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items', 'occurred_at' => now()->subDays(2)],
            $body,
        );
        $recent = app(RequestLogger::class)->record(
            ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items', 'occurred_at' => now()->subHours(2)],
            '{"recent":true}',
        );
        $plainPath = $old->response_body_path;

        $this->artisan('ebp:logs:purge')->assertSuccessful();

        // Ancien : remplacé par un .gz qui redonne exactement le corps d'origine.
        $old->refresh();
        $this->assertSame($plainPath.'.gz', $old->response_body_path);
        $disk->assertMissing($plainPath);
        $disk->assertExists($old->response_body_path);
        $this->assertLessThan(strlen($body), $disk->size($old->response_body_path));
        $this->assertSame($body, RequestLogger::readBody($old->response_body_path));

        // Récent : laissé en clair.
        $this->assertStringEndsWith('.json', $recent->fresh()->response_body_path);

        // Rejouer la purge ne recompresse pas un corps déjà compressé.
        $this->artisan('ebp:logs:purge')->assertSuccessful();
        $this->assertSame($plainPath.'.gz', $old->fresh()->response_body_path);
    }

    public function test_purge_plafonne_la_taille_en_supprimant_les_corps_les_plus_anciens(): void
    {
        Storage::fake(RequestLogger::DISK);
        // Compression coupée : on mesure le plafond seul, sur des corps de 600 Ko.
        config(['ebp.retention.logs_compress_after_days' => 0, 'ebp.retention.logs_max_mb' => 1]);
        $disk = Storage::disk(RequestLogger::DISK);

        $logs = [];
        foreach ([30, 20, 10] as $daysAgo) {
            $logs[] = app(RequestLogger::class)->record(
                ['method' => 'GET', 'ebp_endpoint' => 'gescom/api/v1/Items', 'occurred_at' => now()->subDays($daysAgo)],
                str_repeat('x', 600 * 1024),
            );
        }
        [$oldest, $middle, $newest] = $logs;
        $paths = array_map(fn ($l) => $l->response_body_path, $logs);

        // Un résultat de job ne compte pas dans le plafond et n'est jamais supprimé par lui.
        $jobResult = RequestLogger::JOB_RESULTS_DIR.'/2026/01/01/job.json';
        $disk->put($jobResult, str_repeat('j', 2 * 1024 * 1024));

        $this->artisan('ebp:logs:purge')->assertSuccessful();

        // 1,8 Mo > 1 Mo : les deux plus anciens corps partent, le plus récent reste.
        $disk->assertMissing($paths[0]);
        $disk->assertMissing($paths[1]);
        $disk->assertExists($paths[2]);
        $disk->assertExists($jobResult);

        // Les métadonnées restent, seul le corps est marqué absent.
        $this->assertNull($oldest->fresh()->response_body_path);
        $this->assertNull($middle->fresh()->response_body_path);
        $this->assertSame($paths[2], $newest->fresh()->response_body_path);
        $this->assertDatabaseCount('request_logs', 3);
    }

    // --- gateway:test-mail ---

    public function test_test_mail_envoie_un_message_au_destinataire(): void
    {
        // Mail::raw n'est pas un Mailable : on capte l'événement d'envoi du transport.
        Event::fake([MessageSent::class]);
        config(['mail.default' => 'array']); // transport en mémoire, aucun envoi réseau

        $this->artisan('gateway:test-mail', ['to' => 'dest@example.com'])->assertSuccessful();

        Event::assertDispatched(MessageSent::class, fn (MessageSent $e) => in_array(
            'dest@example.com',
            array_map(fn ($a) => $a->getAddress(), $e->message->getTo()),
            true,
        ));
    }
}
