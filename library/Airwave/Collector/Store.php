<?php

namespace Icinga\Module\Airwave\Collector;

use Icinga\Module\Airwave\Db;

/**
 * Writes parsed AirWave data. Every public write is one transaction.
 * Queries avoid '::' casts (Zend placeholder parsing), see Db.
 */
class Store
{
    public function saveStats(array $stats): void
    {
        Db::exec(
            'UPDATE airwave_daemon SET airwave_name = ?, airwave_version = ?, stats = CAST(? AS jsonb),'
            . ' stats_at = now() WHERE id = 1',
            [$stats['name'], $stats['version'], Db::json((object) $stats['counters'])]
        );
    }

    public function saveFolders(array $folders): int
    {
        return Db::transaction(function () use ($folders) {
            $ids = [];
            foreach ($folders as $f) {
                $ids[] = (int) $f['id'];
                Db::exec(
                    'INSERT INTO airwave_folder (id, parent_id, name, path, client_count, vpn_client_count, up_count,'
                    . ' down_count, mismatch_count, bandwidth_in, bandwidth_out, last_seen_at, archived_at)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now(), NULL)'
                    . ' ON CONFLICT (id) DO UPDATE SET parent_id = EXCLUDED.parent_id, name = EXCLUDED.name,'
                    . ' path = EXCLUDED.path, client_count = EXCLUDED.client_count,'
                    . ' vpn_client_count = EXCLUDED.vpn_client_count, up_count = EXCLUDED.up_count,'
                    . ' down_count = EXCLUDED.down_count, mismatch_count = EXCLUDED.mismatch_count,'
                    . ' bandwidth_in = EXCLUDED.bandwidth_in, bandwidth_out = EXCLUDED.bandwidth_out,'
                    . ' last_seen_at = now(), archived_at = NULL',
                    [
                        $f['id'], $f['parent_id'], $f['name'], $f['path'], $f['client_count'], $f['vpn_client_count'],
                        $f['up_count'], $f['down_count'], $f['mismatch_count'], $f['bandwidth_in'], $f['bandwidth_out'],
                    ]
                );
            }
            if ($ids) {
                Db::exec(
                    'UPDATE airwave_folder SET archived_at = now() WHERE archived_at IS NULL'
                    . ' AND NOT (id = ANY (CAST(? AS bigint[])))',
                    [self::pgArray($ids)]
                );
            }

            return count($ids);
        });
    }

    /**
     * Full inventory. Devices missing longer than the grace period are
     * archived (kept for history / Director, hidden in the UI).
     */
    public function saveInventory(array $devices, int $archiveGrace): int
    {
        return Db::transaction(function () use ($devices, $archiveGrace) {
            $paths = [];
            foreach (Db::all('SELECT id, path FROM airwave_folder') as $f) {
                $paths[(int) $f->id] = $f->path;
            }
            foreach ($devices as $d) {
                $this->upsertDevice($d, $paths[$d['folder_id']] ?? $d['folder_name']);
                $this->syncRadios((int) $d['id'], $d['radios']);
            }
            Db::exec(
                'UPDATE airwave_device SET archived_at = now() WHERE archived_at IS NULL'
                . ' AND last_seen_at < now() - (CAST(? AS integer) * interval \'1 second\')',
                [$archiveGrace]
            );
            // sessions on archived devices are over
            Db::exec(
                'UPDATE airwave_association a SET disconnected_at = a.last_seen_at FROM airwave_device d'
                . ' WHERE d.id = a.device_id AND d.archived_at IS NOT NULL AND a.disconnected_at IS NULL'
            );

            return count($devices);
        });
    }

    protected function upsertDevice(array $d, ?string $folderPath): void
    {
        $cols = [
            'controller_id'       => $d['controller_id'],
            'upstream_device_id'  => $d['upstream_device_id'],
            'upstream_port_index' => $d['upstream_port_index'],
            'folder_id'           => $d['folder_id'],
            'folder_path'         => $folderPath,
            'group_id'            => $d['group_id'],
            'group_name'          => $d['group_name'],
            'category'            => $d['category'],
            'name'                => $d['name'],
            'fqdn'                => $d['fqdn'],
            'lan_ip'              => $d['lan_ip'],
            'lan_mac'             => $d['lan_mac'],
            'serial_number'       => $d['serial_number'],
            'manufacturer'        => $d['manufacturer'],
            'model'               => $d['model'],
            'firmware'            => $d['firmware'],
            'operating_mode'      => $d['operating_mode'],
            'syslocation'         => $d['syslocation'],
            'syscontact'          => $d['syscontact'],
            'is_remote_ap'        => Db::bool($d['is_remote_ap']),
            'is_up'               => Db::bool($d['is_up']),
            'monitor_only'        => Db::bool($d['monitor_only']),
            'planned_maintenance' => Db::bool($d['planned_maintenance']),
            'client_count'        => $d['client_count'],
            'reboot_count'        => $d['reboot_count'],
            'snmp_uptime'         => $d['snmp_uptime'],
            'last_contacted_at'   => Db::ts($d['last_contacted']),
            'last_reboot_at'      => Db::ts($d['last_reboot']),
        ];
        $casts = [
            'lan_ip' => 'inet', 'lan_mac' => 'macaddr', 'is_remote_ap' => 'boolean', 'is_up' => 'boolean',
            'monitor_only' => 'boolean', 'planned_maintenance' => 'boolean',
            'last_contacted_at' => 'timestamptz', 'last_reboot_at' => 'timestamptz',
        ];
        $names = array_keys($cols);
        $values = array_map(function ($c) use ($casts) {
            return isset($casts[$c]) ? "CAST(? AS {$casts[$c]})" : '?';
        }, $names);
        $updates = array_map(function ($c) {
            return "$c = EXCLUDED.$c";
        }, $names);
        Db::exec(
            'INSERT INTO airwave_device (id, ' . implode(', ', $names) . ', payload, last_seen_at, archived_at)'
            . ' VALUES (?, ' . implode(', ', $values) . ', CAST(? AS jsonb), now(), NULL)'
            . ' ON CONFLICT (id) DO UPDATE SET ' . implode(', ', $updates)
            . ', payload = EXCLUDED.payload, last_seen_at = now(), archived_at = NULL',
            array_merge([$d['id']], array_values($cols), [Db::json($d['payload'])])
        );
    }

    /** Upsert radios (keeps detail-poll bandwidth), drop radios no longer listed */
    protected function syncRadios(int $deviceId, array $radios): void
    {
        $indexes = [];
        foreach ($radios as $r) {
            $indexes[] = (int) $r['radio_index'];
            Db::exec(
                'INSERT INTO airwave_radio (device_id, radio_index, radio_interface, radio_mac, radio_type,'
                . ' operational_mode, enabled, channel, transmit_power_dbm, antenna, antenna_gain, payload)'
                . ' VALUES (?, ?, ?, CAST(? AS macaddr), ?, ?, CAST(? AS boolean), ?, ?, ?, ?, CAST(? AS jsonb))'
                . ' ON CONFLICT (device_id, radio_index) DO UPDATE SET radio_interface = EXCLUDED.radio_interface,'
                . ' radio_mac = EXCLUDED.radio_mac, radio_type = EXCLUDED.radio_type,'
                . ' operational_mode = EXCLUDED.operational_mode, enabled = EXCLUDED.enabled,'
                . ' channel = EXCLUDED.channel, transmit_power_dbm = EXCLUDED.transmit_power_dbm,'
                . ' antenna = EXCLUDED.antenna, antenna_gain = EXCLUDED.antenna_gain, payload = EXCLUDED.payload',
                [
                    $deviceId, $r['radio_index'], $r['radio_interface'], $r['radio_mac'], $r['radio_type'],
                    $r['operational_mode'], Db::bool($r['enabled']), $r['channel'], $r['transmit_power_dbm'],
                    $r['antenna'], $r['antenna_gain'], Db::json($r['payload']),
                ]
            );
        }
        Db::exec(
            'DELETE FROM airwave_radio WHERE device_id = ? AND NOT (radio_index = ANY (CAST(? AS integer[])))',
            [$deviceId, self::pgArray($indexes)]
        );
    }

    /** IDs of APs whose detail is due, oldest first */
    public function detailDue(int $limit, int $interval): array
    {
        $rows = Db::all(
            'SELECT id FROM airwave_device WHERE archived_at IS NULL AND category = ?'
            . ' AND (detail_at IS NULL OR detail_at < now() - (CAST(? AS integer) * interval \'1 second\'))'
            . ' ORDER BY detail_at NULLS FIRST, id LIMIT ' . (int) $limit,
            ['thin_ap', $interval]
        );

        return array_map(function ($r) {
            return (int) $r->id;
        }, $rows);
    }

    /**
     * Radio bandwidth, current clients and neighbours of one AP. A client
     * seen on a different AP/radio than its open session starts a new
     * session (roam).
     */
    public function saveDetail(array $detail): array
    {
        $deviceId = (int) $detail['id'];

        return Db::transaction(function () use ($detail, $deviceId) {
            foreach ($detail['radios'] as $index => $bandwidth) {
                Db::exec(
                    'UPDATE airwave_radio SET bandwidth = ?, bandwidth_at = now() WHERE device_id = ? AND radio_index = ?',
                    [$bandwidth, $deviceId, (int) $index]
                );
            }

            $seen = [];
            foreach ($detail['clients'] as $c) {
                $cid = (int) $c['client_id'];
                $seen[] = $cid;
                Db::exec(
                    'INSERT INTO airwave_client (id, name, device_type, vendor) VALUES (?, ?, ?, ?)'
                    . ' ON CONFLICT (id) DO UPDATE SET name = COALESCE(EXCLUDED.name, airwave_client.name),'
                    . ' device_type = COALESCE(EXCLUDED.device_type, airwave_client.device_type),'
                    . ' vendor = COALESCE(EXCLUDED.vendor, airwave_client.vendor), last_seen_at = now()',
                    [$cid, $c['name'], $c['device_type'], $c['vendor']]
                );
                $open = Db::row(
                    'SELECT id, device_id, radio_index FROM airwave_association'
                    . ' WHERE client_id = ? AND disconnected_at IS NULL',
                    [$cid]
                );
                $values = [
                    $c['ipv4'], $c['ipv6'], $c['role'], $c['radio_mode'], $c['rssi'], $c['signal'], $c['snr'],
                    $c['bandwidth'], Db::bool($c['assoc_stat']), Db::bool($c['auth_stat']), Db::json($c['payload']),
                ];
                if ($open && (int) $open->device_id === $deviceId && (int) $open->radio_index === (int) $c['radio_index']) {
                    Db::exec(
                        'UPDATE airwave_association SET ipv4 = CAST(? AS inet), ipv6 = ?, role = ?, radio_mode = ?,'
                        . ' rssi = ?, signal = ?, snr = ?, bandwidth = ?, assoc_stat = CAST(? AS boolean),'
                        . ' auth_stat = CAST(? AS boolean), payload = CAST(? AS jsonb), last_seen_at = now() WHERE id = ?',
                        array_merge($values, [$open->id])
                    );
                    continue;
                }
                if ($open) {
                    Db::exec('UPDATE airwave_association SET disconnected_at = now() WHERE id = ?', [$open->id]);
                }
                Db::exec(
                    'INSERT INTO airwave_association (ipv4, ipv6, role, radio_mode, rssi, signal, snr, bandwidth,'
                    . ' assoc_stat, auth_stat, payload, client_id, device_id, radio_index) VALUES (CAST(? AS inet),'
                    . ' ?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), CAST(? AS boolean), CAST(? AS jsonb), ?, ?, ?)',
                    array_merge($values, [$cid, $deviceId, $c['radio_index']])
                );
            }
            // whoever this AP no longer lists has left it
            Db::exec(
                'UPDATE airwave_association SET disconnected_at = now() WHERE device_id = ?'
                . ' AND disconnected_at IS NULL AND NOT (client_id = ANY (CAST(? AS bigint[])))',
                [$deviceId, self::pgArray($seen)]
            );

            Db::exec('DELETE FROM airwave_neighbor WHERE device_id = ?', [$deviceId]);
            foreach ($detail['neighbors'] as $n) {
                Db::exec(
                    'INSERT INTO airwave_neighbor (device_id, radio_index, neighbor_id, name, radio_mac, ssid, channel,'
                    . ' rssi, signal, snr, security, neighbor_mode, neighbor_type, vendor, last_discovered)'
                    . ' VALUES (?, ?, ?, ?, CAST(? AS macaddr), ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS timestamptz))',
                    [
                        $deviceId, $n['radio_index'], $n['neighbor_id'], $n['name'], $n['radio_mac'], $n['ssid'],
                        $n['channel'], $n['rssi'], $n['signal'], $n['snr'], $n['security'], $n['neighbor_mode'],
                        $n['neighbor_type'], $n['vendor'], Db::ts($n['last_discovered']),
                    ]
                );
            }
            Db::exec(
                'UPDATE airwave_device SET detail_at = now(), detail_error = NULL WHERE id = ?',
                [$deviceId]
            );

            return ['clients' => count($detail['clients']), 'neighbors' => count($detail['neighbors'])];
        });
    }

    /** Record a failed detail fetch; the AP goes to the back of the queue */
    public function detailFailed(int $deviceId, string $error): void
    {
        Db::exec(
            'UPDATE airwave_device SET detail_at = now(), detail_error = ? WHERE id = ?',
            [substr($error, 0, 1000), $deviceId]
        );
    }

    // ---------------------------------------------------------------- lookups

    /** Called from the web UI */
    public static function requestLookup(int $clientId): void
    {
        Db::exec(
            "UPDATE airwave_client SET lookup_status = 'queued', lookup_requested_at = now(), lookup_error = NULL"
            . ' WHERE id = ?',
            [$clientId]
        );
    }

    /** Queued lookups with what we know to search for */
    public function pendingLookups(int $limit): array
    {
        return Db::all(
            'SELECT c.id, c.name, CAST(host(a.ipv4) AS text) AS ip, a.device_id FROM airwave_client c'
            . ' LEFT JOIN airwave_association a ON a.client_id = c.id AND a.disconnected_at IS NULL'
            . " WHERE c.lookup_status = 'queued' ORDER BY c.lookup_requested_at LIMIT " . (int) $limit
        );
    }

    public function saveLookup(int $clientId, array $record, array $detail): void
    {
        Db::exec(
            "UPDATE airwave_client SET lookup_status = 'ok', lookup_at = now(), lookup_error = NULL,"
            . ' mac = CAST(? AS macaddr), username = ?, ssid = ?, vlan = ?, airwave_history = CAST(? AS jsonb),'
            . ' device_type = COALESCE(device_type, ?), vendor = COALESCE(vendor, ?) WHERE id = ?',
            [
                $detail['mac'] ?? $record['mac'],
                $detail['username'] ?? $record['username'],
                $detail['ssid'] ?? $record['ssid'],
                $detail['vlan'] ?? $record['vlan'],
                Db::json($detail['history']),
                $detail['device_type'],
                $detail['vendor'],
                $clientId,
            ]
        );
    }

    public function lookupFailed(int $clientId, string $status, string $error): void
    {
        Db::exec(
            'UPDATE airwave_client SET lookup_status = ?, lookup_at = now(), lookup_error = ? WHERE id = ?',
            [$status, substr($error, 0, 1000), $clientId]
        );
    }

    public function cleanup(int $historyDays, int $pollRunDays): array
    {
        return [
            'sessions' => Db::exec(
                'DELETE FROM airwave_association WHERE disconnected_at < now() - (CAST(? AS integer) * interval \'1 day\')',
                [$historyDays]
            ),
            'clients' => Db::exec(
                'DELETE FROM airwave_client c WHERE last_seen_at < now() - (CAST(? AS integer) * interval \'1 day\')'
                . ' AND NOT EXISTS (SELECT 1 FROM airwave_association a WHERE a.client_id = c.id)',
                [$historyDays]
            ),
            'poll_runs' => Db::exec(
                'DELETE FROM airwave_poll_run WHERE started_at < now() - (CAST(? AS integer) * interval \'1 day\')',
                [$pollRunDays]
            ),
        ];
    }

    /** @param int[] $ids */
    protected static function pgArray(array $ids): string
    {
        return '{' . implode(',', array_map('intval', $ids)) . '}';
    }
}
