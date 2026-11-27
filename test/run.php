<?php

/*
 * Parser tests, php-cli only (no Icinga needed):  php test/run.php
 */

spl_autoload_register(function ($class) {
    $prefix = 'Icinga\\Module\\Airwave\\';
    if (strpos($class, $prefix) === 0) {
        $file = dirname(__DIR__) . '/library/Airwave/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Icinga\Module\Airwave\Parser\Parser;

$failed = 0;
function check(bool $ok, string $what): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
}
function fixture(string $name): SimpleXMLElement
{
    return simplexml_load_file(__DIR__ . "/fixtures/$name");
}

$devices = Parser::devices(fixture('inventory.xml'));
check(count($devices) === 2, 'two devices');
check($devices[0]['id'] === 10, 'device id');
check($devices[0]['controller_id'] === 5, 'controller id');
check($devices[0]['group_id'] === 3 && $devices[0]['group_name'] === 'Test Site', 'group');
check($devices[0]['planned_maintenance'] === false, 'boolean false');
check($devices[0]['lan_mac'] === '00:11:22:33:44:55', 'mac normalized');
check(count($devices[0]['radios']) === 1, 'one radio');
check($devices[0]['radios'][0]['channel'] === 11, 'display channel preferred over 0/auto');
check($devices[0]['radios'][0]['transmit_power_dbm'] === 25, 'display tx power parsed');
check($devices[0]['last_contacted'] === 1795156831, 'epoch');
check($devices[0]['upstream_device_id'] === 77 && $devices[0]['upstream_port_index'] === 14, 'uplink');
check($devices[0]['syslocation'] === 'Planer mill, east wall', 'syslocation');
check($devices[0]['syscontact'] === 'IT Service Desk', 'syscontact');
check($devices[0]['reboot_count'] === 4, 'reboot count');
check($devices[1]['client_count'] === null && $devices[1]['upstream_device_id'] === null, 'missing elements are null');

$detail = Parser::detail(fixture('ap-detail.xml'));
check($detail['id'] === 10, 'detail AP id');
check($detail['radios'][1] === 12.5, 'radio bandwidth');
check(count($detail['clients']) === 1, 'one client');
check($detail['clients'][0]['client_id'] === 12345678, 'client id');
check($detail['clients'][0]['ipv6'] === null, '"--" is null');
check($detail['clients'][0]['ipv4'] === '192.0.2.100', 'ipv4');
check($detail['clients'][0]['bandwidth'] === 1.25, 'client bandwidth');
check(count($detail['neighbors']) === 1, 'one neighbour');
check($detail['neighbors'][0]['signal'] === -70, 'neighbour signal');

$folders = array_column(Parser::folders(fixture('folders.xml')), null, 'id');
check($folders[2]['path'] === 'Top / Mill', 'folder path');
check($folders[3]['path'] === 'Loop', 'self-referencing folder does not loop');
check($folders[1]['bandwidth_in'] === 1500.5 && $folders[1]['bandwidth_out'] === 320.0, 'folder bandwidth');
check($folders[1]['vpn_client_count'] === 3 && $folders[1]['down_count'] === 1, 'folder counters');
check($folders[2]['bandwidth_in'] === null, 'missing folder bandwidth is null');

$records = Parser::clientSearch(fixture('client-search.xml'));
check(count($records) === 2, 'two search records');
check($records[0]['id'] === 12345678 && $records[0]['mac'] === '62:F2:4A:9A:1B:3C', 'search id + mac');
check($records[0]['username'] === 'jdoe' && $records[0]['vlan'] === '20', 'search username / vlan');
check($records[0]['last_ap_id'] === 10 && $records[0]['lan_ips'] === ['192.0.2.100'], 'search last AP + IPs');

$client = Parser::clientDetail(fixture('client-detail.xml'));
check($client['mac'] === '62:F2:4A:9A:1B:3C' && $client['username'] === 'jdoe', 'detail mac / username');
check(count($client['history']) === 2, 'two associations');
check($client['history'][0]['connect'] === 1795150000, 'history newest first, epoch timestamp');
check($client['history'][1]['disconnect'] === strtotime('2026-11-19T09:00:00Z'), 'ISO timestamp parsed');
check($client['history'][0]['ap_id'] === 10 && $client['history'][0]['bytes_used'] === 2048, 'history AP + bytes');

echo $failed ? "$failed FAILED\n" : "All parser tests passed\n";
exit($failed ? 1 : 0);
