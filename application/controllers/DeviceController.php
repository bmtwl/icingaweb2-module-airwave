<?php

namespace Icinga\Module\Airwave\Controllers;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\ClientsTable;
use Icinga\Module\Airwave\Web\Table\DevicesTable;
use Icinga\Module\Airwave\Web\Table\NeighborsTable;
use Icinga\Module\Airwave\Web\Table\RadiosTable;
use ipl\Html\Html;

class DeviceController extends Controller
{
    public function indexAction()
    {
        $id = $this->requireId();
        $this->addSingleTab($this->translate('Device'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            $this->addTitle("#$id");
            return;
        }
        $d = Db::row(
            'SELECT d.*, CAST(host(d.lan_ip) AS text) AS ip, CAST(d.lan_mac AS text) AS mac,'
            . ' EXTRACT(EPOCH FROM d.last_contacted_at) AS contacted_e, EXTRACT(EPOCH FROM d.last_reboot_at) AS reboot_e,'
            . ' EXTRACT(EPOCH FROM d.first_seen_at) AS first_e, EXTRACT(EPOCH FROM d.last_seen_at) AS seen_e,'
            . ' EXTRACT(EPOCH FROM d.detail_at) AS detail_e, EXTRACT(EPOCH FROM d.archived_at) AS archived_e,'
            . ' c.name AS controller_name, u.name AS upstream_name FROM airwave_device d'
            . ' LEFT JOIN airwave_device c ON c.id = d.controller_id'
            . ' LEFT JOIN airwave_device u ON u.id = d.upstream_device_id WHERE d.id = ?',
            [$id]
        );
        if ($d === null) {
            $this->httpNotFound($this->translate('Unknown AirWave device'));
        }
        $this->addTitle($d->name ?: "#$id");
        $this->addFreshnessHint();

        $status = [DevicesTable::status($d)];
        if ($d->archived_e !== null) {
            $status = [Html::tag('span', ['class' => 'airwave-badge down'], sprintf(
                $this->translate('gone from AirWave since %s'),
                Format::dateTime($d->archived_e)
            ))];
        }
        $this->content()->add($this->nameValue([
            $this->translate('Status')        => $status,
            $this->translate('AirWave id')    => (string) $d->id,
            $this->translate('Category')      => $d->category,
            $this->translate('FQDN')          => $d->fqdn,
            $this->translate('IP / MAC')      => Format::text($d->ip) . ' / ' . Format::text($d->mac),
            $this->translate('Model')         => trim(($d->manufacturer ?? '') . ' ' . ($d->model ?? '')),
            $this->translate('Serial')        => $d->serial_number,
            $this->translate('Firmware')      => $d->firmware,
            $this->translate('Mode')          => trim(($d->operating_mode ?? '')
                . (Db::isTrue($d->is_remote_ap) ? ' (remote AP)' : '')
                . (Db::isTrue($d->monitor_only) ? ' (monitor only)' : '')),
            $this->translate('Location')      => $d->syslocation,
            $this->translate('Contact')       => $d->syscontact,
            $this->translate('Uplink')        => DevicesTable::uplink($d),
            $this->translate('Site (group)')  => $d->group_id === null ? null
                : Link::create(Format::text($d->group_name), 'airwave/site', ['id' => $d->group_id]),
            $this->translate('Folder')        => $d->folder_id === null ? $d->folder_path
                : Link::create(Format::text($d->folder_path), 'airwave/devices', ['folder' => $d->folder_id]),
            $this->translate('Controller')    => $d->controller_id === null ? null
                : Link::create($d->controller_name ?: "#{$d->controller_id}", 'airwave/device', ['id' => $d->controller_id]),
            $this->translate('Clients')       => (string) (int) $d->client_count,
            $this->translate('Uptime')        => Format::duration($d->snmp_uptime === null ? null : (float) $d->snmp_uptime),
            $this->translate('Reboots')       => $d->reboot_count === null ? null : sprintf(
                $this->translate('%d (last %s)'),
                $d->reboot_count,
                Format::dateTime($d->reboot_e)
            ),
            $this->translate('Last contact')  => Format::ago($d->contacted_e),
            $this->translate('In inventory')  => sprintf(
                $this->translate('first %s, last %s'),
                Format::dateTime($d->first_e),
                Format::ago($d->seen_e)
            ),
            $this->translate('Detail polled') => $d->category === 'thin_ap'
                ? Format::ago($d->detail_e) . ($d->detail_error ? ' - ' . $d->detail_error : '')
                : $this->translate('n/a (not an AP)'),
        ]));

        $this->content()->add($this->h2($this->translate('Radios')));
        $this->content()->add((new RadiosTable())->filterDevice($id));

        $downstream = (new DevicesTable())->filterUpstream($id)->limitRows(500);
        if (count($downstream) > 0) {
            $this->content()->add($this->h2($this->translate('Devices using this device as uplink')));
            $this->content()->add($downstream);
        }

        if ($d->category === 'thin_ap') {
            $this->content()->add($this->h2($this->translate('Current clients')));
            $clients = (new ClientsTable())->filterDevice($id)->limitRows(500);
            $this->content()->add(count($clients) > 0 ? $clients : Html::tag('p', $this->translate('None')));

            $this->content()->add($this->h2($this->translate('RF neighbours')));
            $neighbors = (new NeighborsTable())->filterDevice($id)->limitRows(200);
            $this->content()->add(count($neighbors) > 0 ? $neighbors : Html::tag('p', $this->translate('None')));
        }
    }
}
