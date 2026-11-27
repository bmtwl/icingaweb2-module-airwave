<?php

namespace Icinga\Module\Airwave;

use Icinga\Application\Config;
use RuntimeException;

/**
 * Typed access to /etc/icingaweb2/modules/airwave/config.ini.
 * Every default lives here and nowhere else.
 */
final class Settings
{
    private static function get(string $section, string $key, $default = null)
    {
        $value = Config::module('airwave')->get($section, $key);

        return ($value === null || $value === '') ? $default : $value;
    }

    private static function int(string $section, string $key, int $default, int $min = 1): int
    {
        return max($min, (int) self::get($section, $key, $default));
    }

    public static function dbResource(): ?string
    {
        return self::get('db', 'resource');
    }

    public static function baseUrl(): string
    {
        $url = rtrim((string) self::get('source', 'url', ''), '/');
        if ($url === '') {
            throw new RuntimeException('AirWave URL is not configured (Configuration > Modules > airwave > Backend)');
        }

        return $url;
    }

    public static function credentialsFile(): string
    {
        return (string) self::get('source', 'credentials_file', '/etc/icinga-airwave/credentials.env');
    }

    public static function tlsVerify(): bool
    {
        return ! in_array(strtolower((string) self::get('source', 'tls_verify', '1')), ['0', 'n', 'no', 'false', 'off'], true);
    }

    public static function caFile(): ?string
    {
        return self::get('source', 'ca_file');
    }

    public static function requestTimeout(): int
    {
        return self::int('collector', 'request_timeout', 30);
    }

    public static function systemInterval(): int
    {
        return self::int('collector', 'system_interval', 120, 30);
    }

    public static function inventoryInterval(): int
    {
        return self::int('collector', 'inventory_interval', 300, 60);
    }

    /** Target age of AP detail (clients, neighbours, radio bandwidth) per AP */
    public static function detailInterval(): int
    {
        return self::int('collector', 'detail_interval', 600, 60);
    }

    public static function detailBatchSize(): int
    {
        return self::int('collector', 'detail_batch_size', 25);
    }

    public static function detailPauseMs(): int
    {
        return self::int('collector', 'detail_pause_ms', 100, 0);
    }

    /** Queued client lookups processed per collector loop (each can take several seconds) */
    public static function lookupBatchSize(): int
    {
        return self::int('collector', 'lookup_batch_size', 2);
    }

    /** Devices missing from inventory this long are archived */
    public static function archiveGrace(): int
    {
        return self::int('collector', 'archive_grace', 900, 0);
    }

    /** Closed client sessions are kept this many days */
    public static function historyDays(): int
    {
        return self::int('collector', 'history_days', 30);
    }

    public static function pollRunDays(): int
    {
        return self::int('collector', 'poll_run_days', 7);
    }

    /** Data older than this is shown / checked as stale */
    public static function staleAfter(): int
    {
        return self::int('collector', 'stale_after', 900, 60);
    }
}
