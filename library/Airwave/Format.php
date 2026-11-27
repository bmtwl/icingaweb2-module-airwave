<?php

namespace Icinga\Module\Airwave;

final class Format
{
    public static function duration(?float $seconds): string
    {
        if ($seconds === null) {
            return '-';
        }
        $s = (int) round($seconds);
        if ($s < 90) {
            return "{$s}s";
        }
        if ($s < 5400) {
            return sprintf('%dm', round($s / 60));
        }
        if ($s < 172800) {
            return sprintf('%dh %02dm', intdiv($s, 3600), intdiv($s % 3600, 60));
        }

        return sprintf('%dd %02dh', intdiv($s, 86400), intdiv($s % 86400, 3600));
    }

    public static function ago($epoch): string
    {
        if ($epoch === null || $epoch === '') {
            return 'never';
        }

        return self::duration(max(0, time() - (float) $epoch)) . ' ago';
    }

    public static function dateTime($epoch): string
    {
        return ($epoch === null || $epoch === '') ? '-' : date('Y-m-d H:i:s', (int) $epoch);
    }

    public static function bytes(?float $bytes): string
    {
        if ($bytes === null) {
            return '-';
        }
        foreach ([['TB', 1e12], ['GB', 1e9], ['MB', 1e6], ['kB', 1e3]] as [$unit, $div]) {
            if ($bytes >= $div) {
                return sprintf('%.1f %s', $bytes / $div, $unit);
            }
        }

        return sprintf('%d B', $bytes);
    }

    /**
     * AirWave bandwidth figures (folders, radios) are shown as reported;
     * the unit is AirWave's (see README).
     */
    public static function bandwidth($value): string
    {
        return ($value === null || $value === '') ? '-' : rtrim(rtrim(sprintf('%.1F', (float) $value), '0'), '.');
    }

    /** '-' for null / empty, string otherwise */
    public static function text($value): string
    {
        return ($value === null || $value === '') ? '-' : (string) $value;
    }
}
