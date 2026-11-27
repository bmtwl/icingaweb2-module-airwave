<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Format;

/** Sessions of one client as seen by this module, newest first */
class SessionsTable extends BaseTable
{
    protected function defineColumns(): array
    {
        return [
            'connected' => [$this->translate('Connected'), 'a.connected_at', 'DESC'],
            'ended'     => [$this->translate('Disconnected'), null, 'DESC'],
            'duration'  => [$this->translate('Duration'), null, 'ASC'],
            'ap'        => [$this->translate('AP'), null, 'ASC'],
            'group'     => [$this->translate('Site'), null, 'ASC'],
            'radio'     => [$this->translate('Radio'), null, 'ASC'],
            'ip'        => [$this->translate('IP'), null, 'ASC'],
            'snr'       => [$this->translate('Last SNR'), null, 'ASC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'connected';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['a' => 'airwave_association'], [
            'connected_e' => 'EXTRACT(EPOCH FROM a.connected_at)',
            'ended_e'     => 'EXTRACT(EPOCH FROM a.disconnected_at)',
            'seen_e'      => 'EXTRACT(EPOCH FROM a.last_seen_at)',
            'device_id'   => 'd.id',
            'device_name' => 'd.name',
            'group_name'  => 'd.group_name',
            'radio_index' => 'a.radio_index',
            'radio_mode'  => 'a.radio_mode',
            'ipv4'        => new \Zend_Db_Expr('CAST(host(a.ipv4) AS text)'),
            'snr'         => 'a.snr',
        ])->join(['d' => 'airwave_device'], 'd.id = a.device_id', []);
    }

    public function filterClient(int $clientId): self
    {
        $this->getQuery()->where('a.client_id = ?', $clientId);

        return $this;
    }

    public function renderRow($row)
    {
        $end = $row->ended_e === null ? (float) $row->seen_e : (float) $row->ended_e;

        return $this::row([
            Format::dateTime($row->connected_e),
            $row->ended_e === null ? static::badge('up', $this->translate('connected')) : Format::dateTime($row->ended_e),
            Format::duration($end - (float) $row->connected_e),
            Link::create($row->device_name ?: "#{$row->device_id}", 'airwave/device', ['id' => $row->device_id]),
            static::v($row->group_name),
            trim($row->radio_index . ' ' . ($row->radio_mode ?? '')),
            static::v($row->ipv4),
            $row->snr === null ? '-' : $row->snr . ' dB',
        ]);
    }
}
