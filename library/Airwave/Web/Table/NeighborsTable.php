<?php

namespace Icinga\Module\Airwave\Web\Table;

use Icinga\Module\Airwave\Format;

class NeighborsTable extends BaseTable
{
    protected function defineColumns(): array
    {
        return [
            'name'     => [$this->translate('Neighbour'), 'n.name', 'ASC'],
            'ssid'     => [$this->translate('SSID'), 'n.ssid', 'ASC'],
            'radio'    => [$this->translate('Seen on radio'), 'n.radio_index', 'ASC'],
            'channel'  => [$this->translate('Channel'), 'n.channel', 'ASC'],
            'signal'   => [$this->translate('Signal'), 'n.signal', 'DESC'],
            'type'     => [$this->translate('Type'), 'n.neighbor_type', 'ASC'],
            'security' => [$this->translate('Security'), 'n.security', 'ASC'],
            'vendor'   => [$this->translate('Vendor'), 'n.vendor', 'ASC'],
            'seen'     => [$this->translate('Discovered'), 'n.last_discovered', 'DESC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'signal';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['n' => 'airwave_neighbor'], [
            'name'          => 'n.name',
            'ssid'          => 'n.ssid',
            'radio_index'   => 'n.radio_index',
            'channel'       => 'n.channel',
            'signal'        => 'n.signal',
            'neighbor_type' => 'n.neighbor_type',
            'security'      => 'n.security',
            'vendor'        => 'n.vendor',
            'seen_e'        => 'EXTRACT(EPOCH FROM n.last_discovered)',
        ]);
    }

    public function filterDevice(int $deviceId): self
    {
        $this->getQuery()->where('n.device_id = ?', $deviceId);

        return $this;
    }

    public function renderRow($row)
    {
        return $this::row([
            static::v($row->name),
            static::v($row->ssid),
            (int) $row->radio_index,
            static::v($row->channel),
            $row->signal === null ? '-' : $row->signal . ' dBm',
            static::v($row->neighbor_type),
            static::v($row->security),
            static::v($row->vendor),
            Format::ago($row->seen_e),
        ]);
    }
}
