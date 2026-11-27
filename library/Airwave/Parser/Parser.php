<?php

namespace Icinga\Module\Airwave\Parser;

use RuntimeException;
use SimpleXMLElement;

/**
 * Turns AirWave XML into plain arrays. No database or Icinga dependencies,
 * so test/run.php can exercise it with php-cli alone.
 */
final class Parser
{
    /** Client history entries kept per lookup */
    const HISTORY_LIMIT = 200;

    /** amp_stats.xml: name, version and every numeric counter */
    public static function stats(SimpleXMLElement $xml): array
    {
        $counters = [];
        foreach ($xml->children() as $child) {
            if ($child->count() === 0 && is_numeric(trim((string) $child))) {
                $counters[$child->getName()] = (int) $child;
            }
        }

        return [
            'name'     => Xml::text($xml->name),
            'version'  => isset($xml['version']) ? (string) $xml['version'] : null,
            'counters' => $counters,
        ];
    }

    /** folder_list.xml, with full paths resolved */
    public static function folders(SimpleXMLElement $xml): array
    {
        $folders = [];
        foreach ($xml->children()->folder as $f) {
            $id = Xml::attr($f, 'id');
            if ($id === null) {
                continue;
            }
            $folders[$id] = [
                'id'               => $id,
                'parent_id'        => Xml::int($f->parent_id),
                'name'             => Xml::text($f->name) ?? "Folder $id",
                'client_count'     => Xml::int($f->client_count),
                'vpn_client_count' => Xml::int($f->vpn_client_count),
                'up_count'         => Xml::int($f->up),
                'down_count'       => Xml::int($f->down),
                'mismatch_count'   => Xml::int($f->mismatch),
                'bandwidth_in'     => Xml::float($f->bandwidth_in),
                'bandwidth_out'    => Xml::float($f->bandwidth_out),
            ];
        }
        foreach ($folders as $id => &$folder) {
            $parts = [];
            $seen = [];
            for ($cur = $id; $cur !== null && isset($folders[$cur]) && ! isset($seen[$cur]);) {
                $seen[$cur] = true;
                array_unshift($parts, $folders[$cur]['name']);
                $cur = $folders[$cur]['parent_id'];
            }
            $folder['path'] = implode(' / ', $parts);
        }
        unset($folder);

        return array_values($folders);
    }

    /** ap_list.xml */
    public static function devices(SimpleXMLElement $xml): array
    {
        $devices = [];
        foreach ($xml->children()->ap as $ap) {
            $id = Xml::attr($ap, 'id');
            if ($id === null) {
                throw new RuntimeException('AirWave inventory contains a device without id');
            }
            $radios = [];
            foreach ($ap->radio as $radio) {
                $index = Xml::attr($radio, 'index');
                if ($index === null) {
                    continue;
                }
                $radios[$index] = [
                    'radio_index'        => $index,
                    'radio_interface'    => Xml::int($radio->radio_interface),
                    'radio_mac'          => Xml::mac($radio->radio_mac),
                    'radio_type'         => Xml::text($radio->radio_type),
                    'operational_mode'   => Xml::text($radio->operational_mode),
                    // display_* is what the AP actually runs (channel 0 = auto)
                    'enabled'            => Xml::bool($radio->display_enabled) ?? Xml::bool($radio->enabled),
                    'channel'            => Xml::int($radio->display_channel) ?? Xml::int($radio->channel),
                    'transmit_power_dbm' => Xml::dbm($radio->display_transmit_power) ?? Xml::dbm($radio->transmit_power),
                    'antenna'            => Xml::text($radio->antenna),
                    'antenna_gain'       => Xml::float($radio->antenna_gain),
                    'payload'            => Xml::toArray($radio),
                ];
            }
            $payload = Xml::toArray($ap);
            unset($payload['radio']);
            $devices[$id] = [
                'id'                  => $id,
                'controller_id'       => Xml::int($ap->controller_id),
                'upstream_device_id'  => Xml::int($ap->upstream_device_id),
                'upstream_port_index' => Xml::int($ap->upstream_port_index),
                'folder_id'           => Xml::attr($ap->folder, 'id'),
                'folder_name'         => Xml::text($ap->folder),
                'group_id'            => Xml::attr($ap->group, 'id'),
                'group_name'          => Xml::text($ap->group),
                'category'            => Xml::text($ap->device_category),
                'name'                => Xml::text($ap->name),
                'fqdn'                => Xml::text($ap->fqdn),
                'lan_ip'              => Xml::ip($ap->lan_ip),
                'lan_mac'             => Xml::mac($ap->lan_mac),
                'serial_number'       => Xml::text($ap->serial_number),
                'manufacturer'        => Xml::text($ap->mfgr),
                'model'               => Xml::text($ap->model),
                'firmware'            => Xml::text($ap->firmware),
                'operating_mode'      => Xml::text($ap->operating_mode),
                'syslocation'         => Xml::text($ap->syslocation),
                'syscontact'          => Xml::text($ap->syscontact),
                'is_remote_ap'        => Xml::bool($ap->is_remote_ap),
                'is_up'               => Xml::bool($ap->is_up),
                'monitor_only'        => Xml::bool($ap->monitor_only),
                'planned_maintenance' => Xml::bool($ap->planned_maintenance_mode),
                'client_count'        => Xml::int($ap->client_count),
                'reboot_count'        => Xml::int($ap->reboot_count),
                'snmp_uptime'         => Xml::int($ap->snmp_uptime),
                'last_contacted'      => Xml::epoch($ap->last_contacted),
                'last_reboot'         => Xml::epoch($ap->last_reboot),
                'radios'              => array_values($radios),
                'payload'             => $payload,
            ];
        }
        if (! $devices) {
            throw new RuntimeException('AirWave inventory contained no devices');
        }

        return array_values($devices);
    }

    /** ap_detail.xml?id=N: radio bandwidth, current clients, RF neighbours */
    public static function detail(SimpleXMLElement $xml): array
    {
        $ap = $xml->ap;
        $id = Xml::attr($ap, 'id');
        if ($id === null) {
            throw new RuntimeException('AirWave AP detail response has no AP id');
        }
        $radioBandwidth = [];
        $clients = [];
        $neighbors = [];
        foreach ($ap->radio as $radio) {
            $index = Xml::attr($radio, 'index');
            if ($index === null) {
                continue;
            }
            $radioBandwidth[$index] = Xml::float($radio->bw);
            foreach ($radio->client as $c) {
                $cid = Xml::attr($c, 'id');
                if ($cid === null) {
                    continue;
                }
                // a client is listed once per AP; last radio wins
                $clients[$cid] = [
                    'client_id'   => $cid,
                    'name'        => Xml::text($c->name),
                    'device_type' => Xml::text($c->device_type),
                    'vendor'      => Xml::text($c->vendor),
                    'radio_index' => $index,
                    'ipv4'        => Xml::ip($c->ipv4),
                    'ipv6'        => Xml::text($c->ipv6),
                    'role'        => Xml::text($c->role),
                    'radio_mode'  => Xml::text($c->radio_mode),
                    'rssi'        => Xml::int($c->rssi),
                    'signal'      => Xml::int($c->signal),
                    'snr'         => Xml::int($c->snr),
                    'bandwidth'   => Xml::float($c->bw),
                    'assoc_stat'  => Xml::bool($c->assoc_stat),
                    'auth_stat'   => Xml::bool($c->auth_stat),
                    'payload'     => Xml::toArray($c),
                ];
            }
            foreach ($radio->neighbor_ap as $n) {
                $nid = Xml::attr($n, 'id');
                if ($nid === null) {
                    continue;
                }
                $neighbors[$index . ':' . $nid] = [
                    'radio_index'     => $index,
                    'neighbor_id'     => $nid,
                    'name'            => Xml::text($n->name),
                    'radio_mac'       => Xml::mac($n->radio_mac),
                    'ssid'            => Xml::text($n->ssid),
                    'channel'         => Xml::int($n->channel),
                    'rssi'            => Xml::int($n->rssi),
                    'signal'          => Xml::int($n->signal),
                    'snr'             => Xml::int($n->snr),
                    'security'        => Xml::text($n->security),
                    'neighbor_mode'   => Xml::text($n->neighbor_mode),
                    'neighbor_type'   => Xml::text($n->neighbor_type),
                    'vendor'          => Xml::text($n->vendor),
                    'last_discovered' => Xml::epoch($n->last_discovered),
                ];
            }
        }

        return [
            'id'        => $id,
            'radios'    => $radioBandwidth,
            'clients'   => array_values($clients),
            'neighbors' => array_values($neighbors),
        ];
    }

    /** client_search.xml?query=...: one entry per <record> */
    public static function clientSearch(SimpleXMLElement $xml): array
    {
        $records = [];
        foreach ($xml->children()->record as $r) {
            $ips = [];
            foreach ($r->lan_ips->content ?? [] as $ip) {
                if (($v = trim((string) $ip)) !== '') {
                    $ips[] = $v;
                }
            }
            if (! $ips && ($v = Xml::cell($r->lan_ips)) !== null) {
                $ips = preg_split('/[\s,]+/', $v);
            }
            $lastAp = Xml::cell($r->last_ap_id);
            $records[] = [
                'id'          => Xml::attr($r, 'id'),
                'mac'         => Xml::normalizeMac(Xml::cell($r->mac)),
                'client_name' => Xml::cell($r->client_name),
                'username'    => Xml::cell($r->username),
                'ssid'        => Xml::cell($r->ssid),
                'vlan'        => Xml::cell($r->vlan),
                'last_ap_id'  => is_numeric($lastAp) ? (int) $lastAp : null,
                'lan_ips'     => array_values(array_filter($ips)),
            ];
        }

        return $records;
    }

    /** client_detail.xml?mac=...: current identity + AirWave association history */
    public static function clientDetail(SimpleXMLElement $xml): array
    {
        $c = $xml->client;
        if ($c === null || $c->getName() === '') {
            throw new RuntimeException('AirWave client detail response has no client');
        }
        $history = [];
        foreach ($c->association as $a) {
            $lan = [];
            foreach ($a->lan_elements->lan ?? [] as $l) {
                $lan[] = trim((string) ($l['ip_address'] ?? '')) ?: null;
            }
            $history[] = [
                'ap_id'      => Xml::attr($a->ap, 'id'),
                'ap_name'    => Xml::text($a->ap),
                'connect'    => Xml::timestamp($a->connect_time),
                'disconnect' => Xml::timestamp($a->disconnect_time),
                'bytes_used' => Xml::int($a->bytes_used),
                'ssid'       => Xml::text($a->ssid),
                'username'   => Xml::text($a->username),
                'vlan'       => Xml::text($a->vlan),
                'radio_mode' => Xml::text($a->radio_mode),
                'rssi'       => Xml::int($a->rssi),
                'ips'        => array_values(array_filter($lan)),
            ];
        }
        usort($history, function ($x, $y) {
            return ($y['connect'] ?? 0) <=> ($x['connect'] ?? 0);
        });

        return [
            'mac'         => Xml::normalizeMac(isset($c['mac']) ? (string) $c['mac'] : null),
            'username'    => Xml::text($c->username),
            'ssid'        => Xml::text($c->ssid),
            'vlan'        => Xml::text($c->vlan),
            'device_type' => Xml::text($c->device_type),
            'vendor'      => Xml::text($c->vendor),
            'history'     => array_slice($history, 0, self::HISTORY_LIMIT),
        ];
    }
}
