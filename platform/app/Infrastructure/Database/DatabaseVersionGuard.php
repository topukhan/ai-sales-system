<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;

/**
 * Tells v1 and v2 databases apart by the tables only one of them has.
 * Names used by both versions (products, orders, messages, ...) prove nothing and are not listed.
 */
final class DatabaseVersionGuard
{
    /** @var list<string> */
    public const LEGACY_ONLY_TABLES = ['merchants', 'merchant_user', 'widgets', 'messenger_pages'];

    /** @var list<string> */
    public const PLATFORM_ONLY_TABLES = [
        'tenants', 'shops', 'tenant_memberships', 'membership_shop_scopes', 'tenant_invitations', 'shop_policies',
        'ai_provider_configs',
        'product_sources', 'product_variants', 'availability_records', 'catalog_imports',
        'channels', 'webhook_events', 'customers', 'channel_identities',
        'conversation_slots', 'handoff_episodes', 'ad_attributions', 'order_payment_submissions', 'system_audit_logs',
        'message_deliveries', 'server_heartbeats', 'tool_calls', 'merchant_questions',
        'order_drafts', 'order_quotes',
    ];

    private const MYSQL_UNKNOWN_DATABASE = 1049;

    public function __construct(
        private readonly DatabaseManager $databases,
        private readonly bool $legacyMode,
    ) {}

    /** @throws WrongDatabaseException */
    public function assertDatabaseMatchesMode(?string $connectionName = null): void
    {
        $connection = $this->databases->connection($connectionName);
        $tables = $this->existingTables($connectionName);
        $foreign = $this->foundIn($tables, $this->legacyMode ? self::PLATFORM_ONLY_TABLES : self::LEGACY_ONLY_TABLES);

        if ($foreign === []) {
            return;
        }

        $own = $this->foundIn($tables, $this->legacyMode ? self::LEGACY_ONLY_TABLES : self::PLATFORM_ONLY_TABLES);

        throw WrongDatabaseException::forTables(
            $this->legacyMode,
            (string) $connection->getName(),
            $connection->getDatabaseName(),
            $foreign,
            isMixed: $own !== [],
        );
    }

    /**
     * An explicit --path must not bring in the other version's migrations.
     *
     * @param  list<string>  $paths  Absolute files, directories or glob patterns.
     *
     * @throws WrongDatabaseException
     */
    public function assertPathsMatchMode(array $paths): void
    {
        $forbidden = realpath(self::migrationPath(! $this->legacyMode));

        foreach ($paths as $path) {
            foreach (glob($path) ?: [] as $match) {
                if ($forbidden !== false && str_starts_with(realpath($match).DIRECTORY_SEPARATOR, $forbidden.DIRECTORY_SEPARATOR)) {
                    throw WrongDatabaseException::forPath($this->legacyMode, $path);
                }
            }
        }
    }

    public static function migrationPath(bool $legacyMode): string
    {
        return database_path('migrations/'.($legacyMode ? 'legacy' : 'platform'));
    }

    /** @return list<string> */
    private function existingTables(?string $connectionName): array
    {
        $schema = $this->databases->connection($connectionName)->getSchemaBuilder();

        try {
            return $schema->getTableListing($schema->getCurrentSchemaListing(), schemaQualified: false);
        } catch (SQLiteDatabaseDoesNotExistException) {
            return [];
        } catch (QueryException $e) {
            // A database that does not exist yet is empty. Any other failure stops the command: it was not checked.
            if ($this->isMissingDatabase($e)) {
                return [];
            }

            throw $e;
        }
    }

    private function isMissingDatabase(QueryException $e): bool
    {
        return $e->getPrevious() instanceof SQLiteDatabaseDoesNotExistException
            || (int) ($e->errorInfo[1] ?? $e->getCode()) === self::MYSQL_UNKNOWN_DATABASE;
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $wanted
     * @return list<string>
     */
    private function foundIn(array $tables, array $wanted): array
    {
        return array_values(array_intersect($wanted, $tables));
    }
}
