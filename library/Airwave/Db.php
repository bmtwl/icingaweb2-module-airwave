<?php

namespace Icinga\Module\Airwave;

use Icinga\Application\Icinga;
use Icinga\Data\Db\DbConnection;
use Icinga\Data\ResourceFactory;
use RuntimeException;
use Zend_Db_Adapter_Abstract;

/**
 * Module database (PostgreSQL only), the same connection type vspheredb uses,
 * so gipfl's query based tables can work on it directly.
 *
 * Static helpers use positional parameters and return rows as objects.
 * Never use '::' casts in queries that go through Zend (it parses ':name'
 * placeholders); use CAST(x AS type).
 */
class Db extends DbConnection
{
    const LOCK_KEY = 'icinga-airwave-collector';

    /** @var ?Db */
    private static $instance;

    public static function instance(): self
    {
        if (self::$instance === null) {
            $resource = Settings::dbResource();
            if (! $resource) {
                throw new RuntimeException(
                    'No database resource configured (Configuration > Modules > airwave > Backend)'
                );
            }
            $config = ResourceFactory::getResourceConfig($resource);
            if ($config->get('db') !== 'pgsql') {
                throw new RuntimeException("Resource '$resource' is not PostgreSQL; only pgsql is supported");
            }
            self::$instance = new static($config);
        }

        return self::$instance;
    }

    /** Drop the cached connection (daemon, after DB errors) */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public static function adapter(): Zend_Db_Adapter_Abstract
    {
        return self::instance()->getDbAdapter();
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::adapter()->fetchAll($sql, $params);
    }

    public static function row(string $sql, array $params = []): ?object
    {
        $row = self::adapter()->fetchRow($sql, $params);

        return $row ? (object) $row : null;
    }

    public static function value(string $sql, array $params = [])
    {
        $value = self::adapter()->fetchOne($sql, $params);

        return $value === false ? null : $value;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::adapter()->query($sql, $params)->rowCount();
    }

    public static function transaction(callable $fn)
    {
        $db = self::adapter();
        $db->beginTransaction();
        try {
            $result = $fn();
            $db->commit();

            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function hasSchema(): bool
    {
        return (int) self::value(
            "SELECT CASE WHEN to_regclass('public.airwave_schema') IS NULL THEN 0 ELSE 1 END"
        ) === 1;
    }

    /** Create the schema if missing. Returns true if it was created. */
    public static function ensureSchema(): bool
    {
        if (self::hasSchema()) {
            return false;
        }
        $file = Icinga::app()->getModuleManager()->getModuleDir('airwave', '/schema/pgsql.sql');
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException("Cannot read $file");
        }
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $statements = array_filter(array_map('trim', explode(';', $sql)));
        self::transaction(function () use ($statements) {
            // raw PDO: Zend's parameter parser would misread '::' casts
            $pdo = self::adapter()->getConnection();
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }
        });

        return true;
    }

    /** Session-level advisory lock: one collector per database */
    public static function tryLock(): bool
    {
        return self::isTrue(self::value('SELECT pg_try_advisory_lock(hashtext(?))', [self::LOCK_KEY]));
    }

    /** True if some session currently holds the collector lock */
    public static function lockHeld(): bool
    {
        return self::isTrue(self::value(
            "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted"
            . ' AND objid = CAST(hashtext(?) AS oid))',
            [self::LOCK_KEY]
        ));
    }

    public static function isTrue($value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }

    /** PHP bool|null -> value PostgreSQL accepts for a boolean parameter */
    public static function bool(?bool $value): ?string
    {
        return $value === null ? null : ($value ? 'true' : 'false');
    }

    public static function json($value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** ISO timestamp from epoch seconds */
    public static function ts(?int $epoch): ?string
    {
        return $epoch === null ? null : gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }
}
