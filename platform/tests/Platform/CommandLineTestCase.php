<?php

declare(strict_types=1);

namespace Tests\Platform;

use Symfony\Component\Process\Process;
use Tests\Support\SeparateDatabase;
use Tests\TestCase;

/** For tests that run the real `php artisan` in a separate process, against a database of their own. */
abstract class CommandLineTestCase extends TestCase
{
    /** @var list<string> */
    protected const SHARED_TABLES = [
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'password_reset_tokens', 'sessions', 'users',
    ];

    /** @var list<string> */
    protected const LEGACY_TABLES = [
        'audit_logs', 'conversations', 'delivery_zones', 'merchant_user', 'merchants', 'messages', 'messenger_pages',
        'order_items', 'orders', 'products', 'widgets',
    ];

    /** @var list<string> */
    protected const PLATFORM_TABLES = [
        'ad_attributions', 'ai_provider_configs', 'audit_logs', 'availability_records', 'catalog_imports', 'channel_identities', 'channels',
        'conversation_slots', 'conversations', 'customers', 'delivery_zones', 'handoff_episodes', 'membership_shop_scopes',
        'message_deliveries', 'messages', 'order_items', 'order_payment_submissions', 'orders', 'product_sources', 'product_variants', 'products',
        'server_heartbeats', 'shop_policies', 'shops', 'system_audit_logs', 'tenant_invitations', 'tenant_memberships', 'tenants', 'tool_calls',
        'merchant_questions', 'order_drafts', 'order_quotes',
        'webhook_events',
    ];

    protected SeparateDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new SeparateDatabase(config('database.connections.mysql'));
    }

    protected function tearDown(): void
    {
        $this->database->drop();

        parent::tearDown();
    }

    /** @return list<string> Every table a fully migrated database of this version holds. */
    protected function expectedTables(bool $legacyMode): array
    {
        $tables = [...self::SHARED_TABLES, ...($legacyMode ? self::LEGACY_TABLES : self::PLATFORM_TABLES)];
        sort($tables);

        return $tables;
    }

    protected function migrateAndSeed(bool $legacyVersion): void
    {
        $this->assertSucceeded($this->database->artisan($legacyVersion, ['migrate', '--force']));
        $this->database->execute("INSERT INTO users (name, email, password) VALUES ('Kept', 'kept@example.test', 'x')");
        $this->database->execute($legacyVersion
            ? "INSERT INTO merchants (name) VALUES ('Kept merchant')"
            : "INSERT INTO tenants (name, slug) VALUES ('Kept tenant', 'kept')");
    }

    protected function assertSucceeded(Process $process): void
    {
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    /** The message is wrapped by the terminal output, so spacing is normalised first. */
    protected function outputOf(Process $process): string
    {
        return (string) preg_replace('/\s+/', ' ', $process->getOutput().$process->getErrorOutput());
    }
}
