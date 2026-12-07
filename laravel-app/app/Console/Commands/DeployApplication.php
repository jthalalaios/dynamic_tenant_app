<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Throwable;

/**
 * Release step for multi-replica deployments (Kubernetes init container):
 * migrate → sync permissions → seed on the first boot (opt-in) → ensure the Passport client
 * → queue an exchange rate fetch when none are stored.
 *
 * Every API pod runs it before starting, so it is serialized by a lock in the shared
 * cache (Redis): the first pod migrates, the others wait, then find nothing left to do.
 * Without the lock, replicas starting together race on migrations and could each create
 * a personal access client.
 */
#[Signature('app:deploy
    {--seed : Seed the database when it is empty (first boot)}
    {--wait=600 : Seconds to wait for another pod\'s deploy to finish}')]
#[Description('Run migrations and one-time setup, once across all replicas')]
class DeployApplication extends Command
{
    private const LOCK = 'app:deploy';

    public function handle(): int
    {
        $wait = max(1, (int) $this->option('wait'));

        try {
            // The lock outlives a crashed holder by at most $wait seconds
            return Cache::lock(self::LOCK, $wait)->block($wait, fn () => $this->deploy());
        } catch (LockTimeoutException) {
            $this->components->error("Another deploy still holds the lock after {$wait}s.");

            return self::FAILURE;
        }
    }

    private function deploy(): int
    {
        $firstBoot = ! Schema::hasTable('migrations');

        // Output stays visible: it is what the init container's logs show when a release fails
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            $this->components->error('Migrations failed.');

            return self::FAILURE;
        }

        $this->call('permissions:sync');

        if ($firstBoot && $this->option('seed')) {
            $this->call('db:seed', ['--force' => true]);
        }

        $this->ensurePersonalAccessClient();

        // First boot (or rates lost): queue the retrying fetch; never fails the release
        rescue(fn () => $this->call('exchange-rates:fetch', ['--queue' => true, '--if-missing' => true]), report: false);

        return self::SUCCESS;
    }

    private function ensurePersonalAccessClient(): void
    {
        try {
            app(ClientRepository::class)->personalAccessClient('users');
            $this->components->info('Passport personal access client present.');
        } catch (Throwable) {
            $this->call('passport:client', [
                '--personal' => true,
                '--name' => 'SPA Personal Access Client',
                '--provider' => 'users',
                '--no-interaction' => true,
            ]);
        }
    }
}
