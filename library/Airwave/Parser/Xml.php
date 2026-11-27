<?php

namespace Icinga\Module\Airwave\Parser;

use SimpleXMLElement;

/** Null-safe scalar extraction from SimpleXML nodes */
final class Xml
{
    public static function text(?SimpleXMLElement $node): ?string
    {
        if ($node === null || $node->getName() === '') {
            return null;
        }
        $value = trim((string) $node);

        return ($value === '' || $value === '--') ? null : $value;
    }

    /**
     * client_search.xml cells carry the value in ascii_value (and sometimes
     * as text). Prefer ascii_value, fall back to text.
     */
    public static function cell(?SimpleXMLElement $node): ?string
    {
        if ($node === null || $node->getName() === '') {
            return null;
        }
        if (isset($node['ascii_value'])) {
            $value = trim((string) $node['ascii_value']);
            if ($value !== '' && $value !== '--') {
                return $value;
            }
        }

        return self::text($node);
    }

    public static function int(?SimpleXMLElement $node): ?int
    {
        $value = self::text($node);

        return ($value === null || ! is_numeric($value)) ? null : (int) $value;
    }

    public static function float(?SimpleXMLElement $node): ?float
    {
        $value = self::text($node);
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/[^0-9+.\-eE]/', '', $value);

        return is_numeric($value) ? (float) $value : null;
    }

    public static function bool(?SimpleXMLElement $node): ?bool
    {
        $value = self::text($node);

        return $value === null ? null : in_array(strtolower($value), ['1', 'true', 'yes', 'enabled', 'on'], true);
    }

    /** Epoch seconds from an epoch number */
    public static function epoch(?SimpleXMLElement $node): ?int
    {
        $value = self::int($node);

        return ($value === null || $value <= 0) ? null : $value;
    }

    /** Epoch seconds from an epoch number or a date string */
    public static function timestamp(?SimpleXMLElement $node): ?int
    {
        $value = self::text($node);
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            $value = (int) $value;
            return $value > 0 ? $value : null;
        }
        $epoch = strtotime($value);

        return $epoch === false ? null : $epoch;
    }

    public static function attr(?SimpleXMLElement $node, string $name): ?int
    {
        if ($node === null || ! isset($node[$name])) {
            return null;
        }
        $value = trim((string) $node[$name]);

        return is_numeric($value) ? (int) $value : null;
    }

    public static function normalizeMac(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $hex = preg_replace('/[^0-9a-fA-F]/', '', $value);

        return strlen($hex) === 12 ? strtoupper(implode(':', str_split($hex, 2))) : null;
    }

    public static function mac(?SimpleXMLElement $node): ?string
    {
        return self::normalizeMac(self::text($node));
    }

    public static function ip(?SimpleXMLElement $node): ?string
    {
        $value = self::text($node);

        return ($value !== null && filter_var($value, FILTER_VALIDATE_IP)) ? $value : null;
    }

    /** "25 dBm" -> 25 */
    public static function dbm(?SimpleXMLElement $node): ?int
    {
        $value = self::text($node);

        return ($value !== null && preg_match('/(-?\d+)\s*dBm/i', $value, $m)) ? (int) $m[1] : null;
    }

    /** Whole element as nested array (kept as raw payload) */
    public static function toArray(SimpleXMLElement $node): array
    {
        $result = [];
        foreach ($node->attributes() as $name => $value) {
            $result['@' . $name] = (string) $value;
        }
        foreach ($node->children() as $child) {
            $name = $child->getName();
            $value = $child->count() > 0 || $child->attributes()->count() > 0
                ? self::toArray($child)
                : trim((string) $child);
            if ($child->count() === 0 && $child->attributes()->count() > 0 && trim((string) $child) !== '') {
                $value['#text'] = trim((string) $child);
            }
            if (! array_key_exists($name, $result)) {
                $result[$name] = $value;
            } elseif (is_array($result[$name]) && array_key_exists(0, $result[$name])) {
                $result[$name][] = $value;
            } else {
                $result[$name] = [$result[$name], $value];
            }
        }

        return $result;
    }
}
