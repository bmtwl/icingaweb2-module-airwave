<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;

/** AirWave groups ("sites") aggregated from the device inventory */
class SitesTable extends BaseTable
{
    protected $searchColumns = ['d.group_name', 'd.folder_path', 'd.syslocation'];

    protected function defineColumns(): array
    {
        return [
            'name'        => [$this->translate('Site (AirWave group)'), 'max(d.group_name)', 'ASC'],
            'devices'     => [$this->translate('Devices'), 'count(*)', 'DESC'],
            'up'          => [$this->translate('APs up'), 'aps_up', 'DESC'],
            'down'        => [$this->translate('APs down'), 'aps_down', 'DESC'],
            'maintenance' => [$this->translate('Maintenance'), 'maintenance', 'DESC'],
            'clients'     => [$this->translate('Clients'), 'clients', 'DESC'],
            'folders'     => [$this->translate('Folders'), null, 'ASC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    public function prepareQuery()
    {
        $notMaint = 'NOT COALESCE(d.planned_maintenance, false)';

        return $this->db()->select()->from(['d' => 'airwave_device'], [
            'group_id'    => 'd.group_id',
            'group_name'  => 'max(d.group_name)',
            'devices'     => 'count(*)',
            'aps_up'      => "count(*) FILTER (WHERE d.category = 'thin_ap' AND d.is_up AND $notMaint)",
            'aps_down'    => "count(*) FILTER (WHERE d.category = 'thin_ap' AND NOT d.is_up AND $notMaint)",
            'maintenance' => 'count(*) FILTER (WHERE COALESCE(d.planned_maintenance, false))',
            'clients'     => 'COALESCE(sum(d.client_count), 0)',
            'folders'     => "string_agg(DISTINCT d.folder_path, ', ')",
        ])->where('d.archived_at IS NULL')
          ->where('d.group_id IS NOT NULL')
          ->group('d.group_id');
    }

    public function renderRow($row)
    {
        return $this::row([
            Link::create($row->group_name ?: "#{$row->group_id}", 'airwave/site', ['id' => $row->group_id]),
            (int) $row->devices,
            (int) $row->aps_up,
            (int) $row->aps_down > 0 ? static::badge('down', (string) $row->aps_down) : '0',
            (int) $row->maintenance,
            (int) $row->clients,
            static::v($row->folders),
        ]);
    }
}
