<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;

class DevicesTable extends BaseTable
{
    protected $searchColumns = [
        'd.name', 'd.fqdn', 'd.lan_ip', 'd.lan_mac', 'd.serial_number', 'd.model',
        'd.group_name', 'd.folder_path', 'd.firmware', 'd.syslocation', 'd.syscontact', 'u.name',
    ];

    protected function defineColumns(): array
    {
        return [
            'name'     => [$this->translate('Device'), 'd.name', 'ASC'],
            'ip'       => [$this->translate('IP'), 'd.lan_ip', 'ASC'],
            'model'    => [$this->translate('Model'), 'd.model', 'ASC'],
            'group'    => [$this->translate('Site'), 'd.group_name', 'ASC'],
            'location' => [$this->translate('Location'), 'd.syslocation', 'ASC'],
            'uplink'   => [$this->translate('Uplink'), ['u.name', 'd.upstream_port_index'], 'ASC'],
            'clients'  => [$this->translate('Clients'), 'd.client_count', 'DESC'],
            'uptime'   => [$this->translate('Uptime'), 'd.snmp_uptime', 'ASC'],
            'reboots'  => [$this->translate('Reboots'), 'd.reboot_count', 'DESC'],
            'firmware' => [$this->translate('Firmware'), 'd.firmware', 'ASC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['d' => 'airwave_device'], [
            'id'                  => 'd.id',
            'name'                => 'd.name',
            'category'            => 'd.category',
            'lan_ip'              => new \Zend_Db_Expr('CAST(host(d.lan_ip) AS text)'),
            'model'               => 'd.model',
            'group_id'            => 'd.group_id',
            'group_name'          => 'd.group_name',
            'syslocation'         => 'd.syslocation',
            'upstream_device_id'  => 'd.upstream_device_id',
            'upstream_port_index' => 'd.upstream_port_index',
            'upstream_name'       => 'u.name',
            'client_count'        => 'd.client_count',
            'snmp_uptime'         => 'd.snmp_uptime',
            'reboot_count'        => 'd.reboot_count',
            'firmware'            => 'd.firmware',
            'is_up'               => 'd.is_up',
            'planned_maintenance' => 'd.planned_maintenance',
        ])->joinLeft(['u' => 'airwave_device'], 'u.id = d.upstream_device_id', [])
          ->where('d.archived_at IS NULL');
    }

    public function filterCategory(string $category): self
    {
        if ($category === 'other') {
            $this->getQuery()->where("COALESCE(d.category, '') NOT IN ('thin_ap', 'controller')");
        } else {
            $this->getQuery()->where('d.category = ?', $category);
        }

        return $this;
    }

    public function filterGroup(int $groupId): self
    {
        $this->getQuery()->where('d.group_id = ?', $groupId);

        return $this;
    }

    public function filterFolder(int $folderId): self
    {
        $this->getQuery()->where('d.folder_id = ?', $folderId);

        return $this;
    }

    /** Devices whose uplink is the given device */
    public function filterUpstream(int $deviceId): self
    {
        $this->getQuery()->where('d.upstream_device_id = ?', $deviceId);

        return $this;
    }

    /** Down and not in planned maintenance */
    public function onlyProblems(): self
    {
        $this->getQuery()->where('NOT d.is_up AND NOT COALESCE(d.planned_maintenance, false)');

        return $this;
    }

    public static function status($row)
    {
        if (Db::isTrue($row->planned_maintenance)) {
            return static::badge('maintenance', 'maintenance');
        }

        return Db::isTrue($row->is_up) ? static::badge('up', 'up') : static::badge('down', 'down');
    }

    public static function uplink($row)
    {
        if ($row->upstream_device_id === null) {
            return '-';
        }

        return [
            Link::create($row->upstream_name ?: "#{$row->upstream_device_id}", 'airwave/device', [
                'id' => $row->upstream_device_id,
            ]),
            $row->upstream_port_index === null ? '' : ' port ' . $row->upstream_port_index,
        ];
    }

    public function renderRow($row)
    {
        return $this::row([
            [static::status($row), ' ', Link::create($row->name ?: "#{$row->id}", 'airwave/device', ['id' => $row->id])],
            static::v($row->lan_ip),
            static::v($row->model),
            $row->group_id === null ? '-'
                : Link::create(static::v($row->group_name), 'airwave/site', ['id' => $row->group_id]),
            static::v($row->syslocation),
            static::uplink($row),
            (int) $row->client_count,
            Format::duration($row->snmp_uptime === null ? null : (float) $row->snmp_uptime),
            static::v($row->reboot_count),
            static::v($row->firmware),
        ]);
    }
}
