<?php

namespace Icinga\Module\Airwave\Web\Table;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;

class RadiosTable extends BaseTable
{
    protected function defineColumns(): array
    {
        return [
            'index'     => [$this->translate('Radio'), 'r.radio_index', 'ASC'],
            'type'      => [$this->translate('Type'), null, 'ASC'],
            'mode'      => [$this->translate('Mode'), null, 'ASC'],
            'enabled'   => [$this->translate('Enabled'), null, 'ASC'],
            'channel'   => [$this->translate('Channel'), null, 'ASC'],
            'power'     => [$this->translate('Tx power'), null, 'ASC'],
            'bandwidth' => [$this->translate('Bandwidth'), null, 'ASC'],
            'mac'       => [$this->translate('MAC'), null, 'ASC'],
            'clients'   => [$this->translate('Clients'), null, 'ASC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'index';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['r' => 'airwave_radio'], [
            'radio_index'        => 'r.radio_index',
            'radio_type'         => 'r.radio_type',
            'operational_mode'   => 'r.operational_mode',
            'enabled'            => 'r.enabled',
            'channel'            => 'r.channel',
            'transmit_power_dbm' => 'r.transmit_power_dbm',
            'bandwidth'          => 'r.bandwidth',
            'radio_mac'          => new \Zend_Db_Expr('CAST(r.radio_mac AS text)'),
            'clients'            => '(SELECT count(*) FROM airwave_association a WHERE a.device_id = r.device_id'
                . ' AND a.radio_index = r.radio_index AND a.disconnected_at IS NULL)',
        ]);
    }

    public function filterDevice(int $deviceId): self
    {
        $this->getQuery()->where('r.device_id = ?', $deviceId);

        return $this;
    }

    public function renderRow($row)
    {
        return $this::row([
            (int) $row->radio_index,
            static::v($row->radio_type),
            static::v($row->operational_mode),
            $row->enabled === null ? '-'
                : (Db::isTrue($row->enabled) ? static::badge('up', 'yes') : static::badge('down', 'no')),
            $row->channel === null || (int) $row->channel === 0 ? '-' : (int) $row->channel,
            $row->transmit_power_dbm === null ? '-' : $row->transmit_power_dbm . ' dBm',
            Format::bandwidth($row->bandwidth),
            static::v($row->radio_mac),
            (int) $row->clients,
        ]);
    }
}
