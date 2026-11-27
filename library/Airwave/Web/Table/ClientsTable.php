<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Format;

/**
 * Currently associated clients (open sessions). Username / MAC / SSID / VLAN
 * are only known for clients that have been looked up.
 */
class ClientsTable extends BaseTable
{
    protected $searchColumns = [
        'c.name', 'c.id', 'a.ipv4', 'a.ipv6', 'c.vendor', 'c.device_type', 'a.role', 'd.name', 'd.group_name',
        'c.username', 'c.mac', 'c.ssid',
    ];

    protected function defineColumns(): array
    {
        return [
            'client' => [$this->translate('Client'), 'c.name', 'ASC'],
            'user'   => [$this->translate('User'), 'c.username', 'ASC'],
            'ip'     => [$this->translate('IP'), 'a.ipv4', 'ASC'],
            'ap'     => [$this->translate('AP'), 'd.name', 'ASC'],
            'group'  => [$this->translate('Site'), 'd.group_name', 'ASC'],
            'mode'   => [$this->translate('Mode'), 'a.radio_mode', 'ASC'],
            'snr'    => [$this->translate('SNR'), 'a.snr', 'ASC'],
            'signal' => [$this->translate('Signal'), 'a.signal', 'ASC'],
            'role'   => [$this->translate('Role'), 'a.role', 'ASC'],
            'type'   => [$this->translate('Type / vendor'), ['c.device_type', 'c.vendor'], 'ASC'],
            'since'  => [$this->translate('Connected'), 'a.connected_at', 'DESC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'client';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['a' => 'airwave_association'], [
            'client_id'    => 'c.id',
            'client_name'  => 'c.name',
            'username'     => 'c.username',
            'device_type'  => 'c.device_type',
            'vendor'       => 'c.vendor',
            'ipv4'         => new \Zend_Db_Expr('CAST(host(a.ipv4) AS text)'),
            'device_id'    => 'd.id',
            'device_name'  => 'd.name',
            'group_id'     => 'd.group_id',
            'group_name'   => 'd.group_name',
            'radio_mode'   => 'a.radio_mode',
            'snr'          => 'a.snr',
            'signal'       => 'a.signal',
            'role'         => 'a.role',
            'connected_e'  => 'EXTRACT(EPOCH FROM a.connected_at)',
        ])->join(['c' => 'airwave_client'], 'c.id = a.client_id', [])
          ->join(['d' => 'airwave_device'], 'd.id = a.device_id', [])
          ->where('a.disconnected_at IS NULL');
    }

    public function filterDevice(int $deviceId): self
    {
        $this->getQuery()->where('a.device_id = ?', $deviceId);

        return $this;
    }

    public function filterGroup(int $groupId): self
    {
        $this->getQuery()->where('d.group_id = ?', $groupId);

        return $this;
    }

    public function renderRow($row)
    {
        $type = trim(implode(' / ', array_filter([$row->device_type, $row->vendor])));

        return $this::row([
            Link::create($row->client_name ?: "#{$row->client_id}", 'airwave/client', ['id' => $row->client_id]),
            static::v($row->username),
            static::v($row->ipv4),
            Link::create($row->device_name ?: "#{$row->device_id}", 'airwave/device', ['id' => $row->device_id]),
            $row->group_id === null ? '-'
                : Link::create(static::v($row->group_name), 'airwave/site', ['id' => $row->group_id]),
            static::v($row->radio_mode),
            $row->snr === null ? '-' : $row->snr . ' dB',
            $row->signal === null ? '-' : $row->signal . ' dBm',
            static::v($row->role),
            static::v($type),
            Format::ago($row->connected_e),
        ]);
    }
}
