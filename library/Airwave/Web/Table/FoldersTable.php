<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Format;

/** AirWave folders with AirWave's own counters (folder_list.xml) */
class FoldersTable extends BaseTable
{
    protected $searchColumns = ['f.path'];

    protected function defineColumns(): array
    {
        return [
            'path'     => [$this->translate('Folder'), 'f.path', 'ASC'],
            'up'       => [$this->translate('Up'), 'f.up_count', 'DESC'],
            'down'     => [$this->translate('Down'), 'f.down_count', 'DESC'],
            'mismatch' => [$this->translate('Mismatched'), 'f.mismatch_count', 'DESC'],
            'clients'  => [$this->translate('Clients'), 'f.client_count', 'DESC'],
            'vpn'      => [$this->translate('VPN clients'), 'f.vpn_client_count', 'DESC'],
            'in'       => [$this->translate('Bandwidth in'), 'f.bandwidth_in', 'DESC'],
            'out'      => [$this->translate('Bandwidth out'), 'f.bandwidth_out', 'DESC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'path';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['f' => 'airwave_folder'], [
            'id'               => 'f.id',
            'path'             => 'f.path',
            'up_count'         => 'f.up_count',
            'down_count'       => 'f.down_count',
            'mismatch_count'   => 'f.mismatch_count',
            'client_count'     => 'f.client_count',
            'vpn_client_count' => 'f.vpn_client_count',
            'bandwidth_in'     => 'f.bandwidth_in',
            'bandwidth_out'    => 'f.bandwidth_out',
        ])->where('f.archived_at IS NULL');
    }

    public function renderRow($row)
    {
        $mismatch = static::v($row->mismatch_count);
        if ((int) $row->mismatch_count > 0) {
            $mismatch = \ipl\Html\Html::tag('a', [
                'href'   => \Icinga\Module\Airwave\Settings::baseUrl(),
                'target' => '_blank',
                'rel'    => 'noopener noreferrer',
                'title'  => $this->translate('AirWave\'s API reports only the count, not which devices.'
                    . ' Opens AirWave to investigate.'),
            ], static::badge('maintenance', $row->mismatch_count . ' ↗'));
        }

        return $this::row([
            \gipfl\IcingaWeb2\Link::create($row->path, 'airwave/devices', ['folder' => $row->id]),
            static::v($row->up_count),
            (int) $row->down_count > 0 ? static::badge('down', (string) $row->down_count) : static::v($row->down_count),
            $mismatch,
            static::v($row->client_count),
            static::v($row->vpn_client_count),
            \Icinga\Module\Airwave\Format::bandwidth($row->bandwidth_in),
            \Icinga\Module\Airwave\Format::bandwidth($row->bandwidth_out),
        ]);
    }
}
