<?php

namespace Icinga\Module\Airwave\Clicommands;

use Icinga\Cli\Command;
use Icinga\Module\Airwave\CheckResult;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Airwave\Settings;

/**
 * Icinga check plugins (read the module database only, never AirWave)
 */
class CheckCommand extends Command
{
    /**
     * Check the collector
     *
     * USAGE
     *
     *   icingacli airwave check collector [--warn <s>] [--crit <s>]
     *
     * OPTIONS
     *
     *   --warn/--crit  heartbeat age in seconds (120 / 300)
     *
     * Also WARNING when the last good inventory is older than three inventory
     * intervals or any poll class' latest run failed.
     */
    public function collectorAction()
    {
        $this->guard(function (CheckResult $r) {
            $warn = $this->float('warn', 120);
            $crit = $this->float('crit', 300);
            $d = Db::row(
                'SELECT *, EXTRACT(EPOCH FROM now() - heartbeat_at) AS age,'
                . ' EXTRACT(EPOCH FROM started_at) AS started_e FROM airwave_daemon WHERE id = 1'
            );
            $age = $d->age === null ? null : (float) $d->age;
            if ($age === null) {
                $r->summary('collector has never run', CheckResult::CRITICAL);
            } else {
                $r->summary(sprintf('heartbeat %s ago', Format::duration($age)), CheckResult::threshold($age, $warn, $crit));
            }

            $lastOk = Db::value(
                'SELECT EXTRACT(EPOCH FROM now() - max(finished_at)) FROM airwave_poll_run'
                . ' WHERE poll_class = ? AND status = ?',
                ['inventory', 'ok']
            );
            if ($lastOk === null || (float) $lastOk > 3 * Settings::inventoryInterval()) {
                $r->summary(sprintf(
                    'last good inventory %s',
                    $lastOk === null ? 'never' : Format::duration((float) $lastOk) . ' ago'
                ), CheckResult::WARNING);
            }
            $runs = Db::all(
                'SELECT DISTINCT ON (poll_class) poll_class, status, error,'
                . ' EXTRACT(EPOCH FROM now() - finished_at) AS age FROM airwave_poll_run'
                . ' WHERE status <> ? ORDER BY poll_class, started_at DESC',
                ['running']
            );
            foreach ($runs as $run) {
                if ($run->status === 'failed' && $run->poll_class !== 'lookup') {
                    $r->summary("{$run->poll_class} failing", CheckResult::WARNING);
                }
                $r->detail(sprintf(
                    '%s: %s %s ago%s',
                    $run->poll_class, $run->status, Format::duration((float) $run->age),
                    $run->error ? ' - ' . substr($run->error, 0, 300) : ''
                ));
            }
            $r->detail(sprintf(
                'Daemon on %s (pid %s), started %s',
                $d->hostname ?? '?', $d->pid ?? '?', Format::ago($d->started_e)
            ));
            if ($d->last_error) {
                $r->detail('Last error: ' . substr($d->last_error, 0, 500));
            }
            $r->perf('heartbeat_age', $age === null ? null : round($age, 1), 's', $warn, $crit, 0);
        });
    }

    /**
     * Check AirWave itself (amp_stats.xml counters)
     *
     * USAGE
     *
     *   icingacli airwave check airwave [options]
     *
     * OPTIONS
     *
     *   --warn-rogue/--crit-rogue          rogue APs (off by default)
     *   --warn-mismatched/--crit-mismatched devices with config mismatch (1 / off)
     *   --warn-unknown-config/--crit-unknown-config  (off)
     *   --warn-audit-disabled/--crit-audit-disabled  (off)
     *   --warn-down/--crit-down            devices down (off; see check inventory)
     *
     * UNKNOWN when the counters are older than three system poll intervals.
     */
    public function airwaveAction()
    {
        $this->guard(function (CheckResult $r) {
            $d = Db::row(
                'SELECT airwave_name, airwave_version, stats, EXTRACT(EPOCH FROM now() - stats_at) AS age'
                . ' FROM airwave_daemon WHERE id = 1'
            );
            if ($d->age === null) {
                throw new \RuntimeException('no AirWave statistics collected yet');
            }
            if ((float) $d->age > 3 * Settings::systemInterval()) {
                throw new \RuntimeException(sprintf('AirWave statistics are %s old - collector problem',
                    Format::duration((float) $d->age)));
            }
            $s = json_decode((string) $d->stats, true) ?: [];
            $get = function (string $key) use ($s) {
                return isset($s[$key]) ? (int) $s[$key] : null;
            };
            $r->summary(trim(($d->airwave_name ?? 'AirWave') . ' ' . ($d->airwave_version ?? '')));
            foreach ([
                // counter, label, option, default warn, default crit
                ['rogue', 'rogue APs', 'rogue', null, null],
                ['mismatched', 'config mismatched', 'mismatched', 1, null],
                ['configuration_unknown', 'config unknown', 'unknown-config', null, null],
                ['audit_disabled', 'audit disabled', 'audit-disabled', null, null],
                ['down', 'down', 'down', null, null],
            ] as [$key, $label, $opt, $defWarn, $defCrit]) {
                $value = $get($key);
                if ($value === null) {
                    continue;
                }
                $warn = $this->float("warn-$opt", $defWarn);
                $crit = $this->float("crit-$opt", $defCrit);
                $r->summary("$value $label", CheckResult::threshold((float) $value, $warn, $crit));
                $r->perf($key, $value, '', $warn, $crit, 0);
            }
            foreach (['up', 'up_wired', 'down_wired', 'up_wireless', 'down_wireless', 'client_count', 'vpn_count',
                'vpn_all_users'] as $key) {
                $r->perf($key, $get($key), '', null, null, 0);
            }
            $r->detail(sprintf(
                'Devices: %s up (%s wired / %s wireless), %s down (%s wired / %s wireless); %s clients',
                Format::text($get('up')), Format::text($get('up_wired')), Format::text($get('up_wireless')),
                Format::text($get('down')), Format::text($get('down_wired')), Format::text($get('down_wireless')),
                Format::text($get('client_count'))
            ));
        });
    }

    /**
     * Check one AirWave device
     *
     * USAGE
     *
     *   icingacli airwave check device --id <airwave id> [options]
     *
     * OPTIONS
     *
     *   --id <n>                     AirWave device id (vars.airwave_id)
     *   --down-state <state>         device down (critical)
     *   --maintenance-state <state>  AirWave planned maintenance (ok)
     *   --archived-state <state>     gone from AirWave inventory (critical)
     *   --max-age <s>                UNKNOWN if inventory data is older (stale_after)
     */
    public function deviceAction()
    {
        $this->guard(function (CheckResult $r) {
            $id = $this->params->getRequired('id');
            if (! ctype_digit((string) $id)) {
                throw new \InvalidArgumentException('--id must be numeric');
            }
            $d = Db::row(
                'SELECT d.*, CAST(host(d.lan_ip) AS text) AS ip, CAST(d.lan_mac AS text) AS mac,'
                . ' EXTRACT(EPOCH FROM now() - d.last_seen_at) AS age, EXTRACT(EPOCH FROM d.archived_at) AS archived_e,'
                . ' u.name AS upstream_name,'
                . ' (SELECT count(*) FROM airwave_radio r WHERE r.device_id = d.id AND r.enabled) AS radios_on,'
                . ' (SELECT count(*) FROM airwave_radio r WHERE r.device_id = d.id) AS radios,'
                . ' (SELECT sum(r.bandwidth) FROM airwave_radio r WHERE r.device_id = d.id) AS bandwidth'
                . ' FROM airwave_device d LEFT JOIN airwave_device u ON u.id = d.upstream_device_id WHERE d.id = ?',
                [(int) $id]
            );
            if ($d === null) {
                throw new \RuntimeException("AirWave device $id is unknown");
            }
            $name = $d->name ?: "device $id";
            if ($d->archived_e !== null) {
                $r->summary(
                    "$name no longer in AirWave inventory (since " . Format::dateTime($d->archived_e) . ')',
                    CheckResult::stateFromName((string) $this->params->get('archived-state', 'critical'))
                );
                $r->finish();
            }
            $maxAge = $this->float('max-age', Settings::staleAfter());
            if ((float) $d->age > $maxAge) {
                throw new \RuntimeException(sprintf('inventory data is %s old - collector problem', Format::duration((float) $d->age)));
            }

            $isUp = Db::isTrue($d->is_up);
            if (Db::isTrue($d->planned_maintenance)) {
                $r->summary(
                    "$name in planned maintenance" . ($isUp ? '' : ' (down)'),
                    CheckResult::stateFromName((string) $this->params->get('maintenance-state', 'ok'))
                );
            } elseif (! $isUp) {
                $r->summary(
                    "$name is DOWN",
                    CheckResult::stateFromName((string) $this->params->get('down-state', 'critical'))
                );
            } else {
                $r->summary("$name is up");
            }
            $r->summary(sprintf('%d clients', (int) $d->client_count));
            if ((int) $d->radios > 0) {
                $r->summary(sprintf('%d/%d radios enabled', $d->radios_on, $d->radios));
            }

            $r->detail(sprintf('%s %s, firmware %s', $d->manufacturer ?? '', $d->model ?? '-', $d->firmware ?? '-'));
            $r->detail(sprintf('Site %s, folder %s', Format::text($d->group_name), Format::text($d->folder_path)));
            $r->detail(sprintf('IP %s, MAC %s, serial %s', Format::text($d->ip), Format::text($d->mac),
                Format::text($d->serial_number)));
            if ($d->upstream_device_id !== null) {
                $r->detail(sprintf(
                    'Uplink: %s port %s',
                    $d->upstream_name ?: '#' . $d->upstream_device_id,
                    Format::text($d->upstream_port_index)
                ));
            }
            if ($d->syslocation || $d->syscontact) {
                $r->detail(sprintf('Location: %s; contact: %s', Format::text($d->syslocation), Format::text($d->syscontact)));
            }
            if ($d->detail_error) {
                $r->detail('Last detail poll failed: ' . substr($d->detail_error, 0, 300));
            }

            $r->perf('clients', (int) $d->client_count, '', null, null, 0);
            $r->perf('up', $isUp ? 1 : 0, '', null, null, 0, 1);
            $r->perf('radios_enabled', (int) $d->radios_on, '', null, null, 0);
            $r->perf('uptime', $d->snmp_uptime === null ? null : (int) $d->snmp_uptime, 's');
            $r->perf('reboots', $d->reboot_count === null ? null : (int) $d->reboot_count, 'c');
            $r->perf('bandwidth', $d->bandwidth === null ? null : (float) $d->bandwidth, '', null, null, 0);
        });
    }

    /**
     * Check a set of devices (whole inventory, a category or an AirWave group)
     *
     * USAGE
     *
     *   icingacli airwave check inventory [--category thin_ap] [--group-id <n>]
     *                                     [--warn-down <n>] [--crit-down <n>] [--min-up <n>]
     *
     * Devices in planned maintenance are reported but never count as down.
     */
    public function inventoryAction()
    {
        $this->guard(function (CheckResult $r) {
            $where = ['archived_at IS NULL'];
            $params = [];
            if ($category = $this->params->get('category')) {
                $where[] = 'category = ?';
                $params[] = $category;
            }
            if (($group = $this->params->get('group-id')) !== null) {
                $where[] = 'group_id = ?';
                $params[] = (int) $group;
            }
            $c = Db::row(
                'SELECT count(*) AS total,'
                . ' count(*) FILTER (WHERE is_up AND NOT COALESCE(planned_maintenance, false)) AS up,'
                . ' count(*) FILTER (WHERE NOT is_up AND NOT COALESCE(planned_maintenance, false)) AS down,'
                . ' count(*) FILTER (WHERE COALESCE(planned_maintenance, false)) AS maintenance,'
                . ' COALESCE(sum(client_count), 0) AS clients,'
                . ' EXTRACT(EPOCH FROM now() - max(last_seen_at)) AS age'
                . ' FROM airwave_device WHERE ' . implode(' AND ', $where),
                $params
            );
            if ((int) $c->total === 0) {
                throw new \RuntimeException('no matching devices');
            }
            if ((float) $c->age > Settings::staleAfter()) {
                throw new \RuntimeException(sprintf('inventory data is %s old - collector problem', Format::duration((float) $c->age)));
            }
            $warn = $this->float('warn-down', 1);
            $crit = $this->float('crit-down', null);
            $minUp = $this->float('min-up', null);
            $down = (int) $c->down;
            $r->summary(
                sprintf('%d up, %d down, %d in maintenance (of %d)', $c->up, $down, $c->maintenance, $c->total),
                CheckResult::threshold((float) $down, $warn, $crit)
            );
            if ($minUp !== null && (int) $c->up < $minUp) {
                $r->summary(sprintf('fewer than %d up', $minUp), CheckResult::CRITICAL);
            }
            $r->summary(sprintf('%d clients', $c->clients));
            foreach (Db::all(
                'SELECT name, id FROM airwave_device WHERE ' . implode(' AND ', $where)
                . ' AND NOT is_up AND NOT COALESCE(planned_maintenance, false) ORDER BY name LIMIT 50',
                $params
            ) as $row) {
                $r->detail(sprintf('DOWN: %s (id %d)', $row->name ?: '?', $row->id));
            }
            $r->perf('up', (int) $c->up, '', null, null, 0, (int) $c->total);
            $r->perf('down', $down, '', $warn, $crit, 0, (int) $c->total);
            $r->perf('maintenance', (int) $c->maintenance, '', null, null, 0);
            $r->perf('clients', (int) $c->clients, '', null, null, 0);
        });
    }

    /**
     * Check one AirWave folder (folder_list.xml counters, incl. bandwidth)
     *
     * USAGE
     *
     *   icingacli airwave check folder --id <folder id> [options]
     *
     * OPTIONS
     *
     *   --warn-down/--crit-down          devices down in the folder (1 / off)
     *   --warn-mismatch/--crit-mismatch  config mismatches (off)
     *   --warn-in/--crit-in              bandwidth in, AirWave units (off)
     *   --warn-out/--crit-out            bandwidth out, AirWave units (off)
     *
     * AirWave's folder counters include subfolders as AirWave reports them.
     */
    public function folderAction()
    {
        $this->guard(function (CheckResult $r) {
            $id = $this->params->getRequired('id');
            if (! ctype_digit((string) $id)) {
                throw new \InvalidArgumentException('--id must be numeric');
            }
            $f = Db::row(
                'SELECT *, EXTRACT(EPOCH FROM now() - last_seen_at) AS age, EXTRACT(EPOCH FROM archived_at) AS archived_e'
                . ' FROM airwave_folder WHERE id = ?',
                [(int) $id]
            );
            if ($f === null) {
                throw new \RuntimeException("AirWave folder $id is unknown");
            }
            if ($f->archived_e !== null) {
                throw new \RuntimeException("Folder {$f->path} no longer exists in AirWave");
            }
            if ((float) $f->age > 3 * Settings::systemInterval()) {
                throw new \RuntimeException(sprintf('folder data is %s old - collector problem', Format::duration((float) $f->age)));
            }
            $num = function ($v) {
                return $v === null ? null : (float) $v;
            };
            $wDown = $this->float('warn-down', 1);
            $cDown = $this->float('crit-down', null);
            $wMis = $this->float('warn-mismatch', null);
            $cMis = $this->float('crit-mismatch', null);
            $wIn = $this->float('warn-in', null);
            $cIn = $this->float('crit-in', null);
            $wOut = $this->float('warn-out', null);
            $cOut = $this->float('crit-out', null);

            $r->summary($f->path);
            $r->summary(sprintf('%s up, %s down', Format::text($f->up_count), Format::text($f->down_count)),
                CheckResult::threshold($num($f->down_count), $wDown, $cDown));
            if ($f->mismatch_count !== null) {
                $r->summary(sprintf('%d mismatched', $f->mismatch_count),
                    CheckResult::threshold($num($f->mismatch_count), $wMis, $cMis));
            }
            $r->summary(sprintf('%s clients', Format::text($f->client_count)));
            $r->summary(sprintf('bandwidth in %s / out %s', Format::bandwidth($f->bandwidth_in), Format::bandwidth($f->bandwidth_out)),
                max(
                    CheckResult::threshold($num($f->bandwidth_in), $wIn, $cIn),
                    CheckResult::threshold($num($f->bandwidth_out), $wOut, $cOut)
                ));

            $r->perf('up', $f->up_count === null ? null : (int) $f->up_count, '', null, null, 0);
            $r->perf('down', $f->down_count === null ? null : (int) $f->down_count, '', $wDown, $cDown, 0);
            $r->perf('mismatch', $f->mismatch_count === null ? null : (int) $f->mismatch_count, '', $wMis, $cMis, 0);
            $r->perf('clients', $f->client_count === null ? null : (int) $f->client_count, '', null, null, 0);
            $r->perf('vpn_clients', $f->vpn_client_count === null ? null : (int) $f->vpn_client_count, '', null, null, 0);
            $r->perf('bandwidth_in', $num($f->bandwidth_in), '', $wIn, $cIn, 0);
            $r->perf('bandwidth_out', $num($f->bandwidth_out), '', $wOut, $cOut, 0);
        });
    }

    protected function guard(callable $fn): void
    {
        $result = new CheckResult();
        try {
            $fn($result);
        } catch (\Throwable $e) {
            CheckResult::unknown($e->getMessage());
        }
        $result->finish();
    }

    protected function float(string $name, ?float $default): ?float
    {
        $value = $this->params->get($name);
        if ($value === null || $value === '' || $value === true) {
            return $default;
        }
        if (! is_numeric($value)) {
            throw new \InvalidArgumentException("--$name must be numeric");
        }

        return (float) $value;
    }
}
