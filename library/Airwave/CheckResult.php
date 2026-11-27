<?php

namespace Icinga\Module\Airwave;

/**
 * Plugin output builder: "AIRWAVE STATE - a; b | perf" + detail lines.
 * Same output contract as the starlink module's checks.
 */
class CheckResult
{
    const OK = 0;
    const WARNING = 1;
    const CRITICAL = 2;
    const UNKNOWN = 3;
    const NAMES = ['OK', 'WARNING', 'CRITICAL', 'UNKNOWN'];
    const BY_NAME = ['ok' => 0, 'warning' => 1, 'critical' => 2, 'unknown' => 3];

    /** @var int */
    public $state = self::OK;

    /** @var string[] */
    protected $summary = [];

    /** @var string[] */
    protected $details = [];

    /** @var string[] */
    protected $perf = [];

    public static function stateFromName(string $name): int
    {
        $name = strtolower($name);
        if (! isset(self::BY_NAME[$name])) {
            throw new \InvalidArgumentException("Invalid state '$name' (ok, warning, critical, unknown)");
        }

        return self::BY_NAME[$name];
    }

    /** Escalate; CRITICAL beats UNKNOWN beats WARNING beats OK */
    public function raise(int $state): self
    {
        $order = [0 => 0, 1 => 1, 3 => 2, 2 => 3];
        if ($order[$state] > $order[$this->state]) {
            $this->state = $state;
        }

        return $this;
    }

    public function summary(string $text, int $state = self::OK): self
    {
        $this->summary[] = $text;

        return $this->raise($state);
    }

    /** Value against optional thresholds (>=) */
    public static function threshold(?float $value, ?float $warn, ?float $crit): int
    {
        if ($value === null) {
            return self::OK;
        }
        if ($crit !== null && $value >= $crit) {
            return self::CRITICAL;
        }

        return ($warn !== null && $value >= $warn) ? self::WARNING : self::OK;
    }

    public function detail(string $line): self
    {
        $this->details[] = $line;

        return $this;
    }

    public function perf(string $label, $value, string $uom = '', $warn = null, $crit = null, $min = null, $max = null): self
    {
        if ($value === null) {
            return $this;
        }
        $fmt = function ($v) {
            if ($v === null) {
                return '';
            }
            return is_float($v) ? rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') : (string) $v;
        };
        $this->perf[] = rtrim(sprintf(
            "'%s'=%s%s;%s;%s;%s;%s",
            $label, $fmt($value), $uom, $fmt($warn), $fmt($crit), $fmt($min), $fmt($max)
        ), ';');

        return $this;
    }

    /** Print and exit with the state */
    public function finish(): void
    {
        $line = 'AIRWAVE ' . self::NAMES[$this->state] . ' - ' . (implode('; ', $this->summary) ?: 'no data');
        if ($this->perf) {
            $line .= ' | ' . implode(' ', $this->perf);
        }
        echo $line . "\n";
        foreach ($this->details as $detail) {
            echo $detail . "\n";
        }
        exit($this->state);
    }

    public static function unknown(string $message): void
    {
        (new static())->summary(str_replace(["\r", "\n"], ' ', $message), self::UNKNOWN)->finish();
    }
}
