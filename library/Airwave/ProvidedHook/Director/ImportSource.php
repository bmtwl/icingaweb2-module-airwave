<?php

namespace Icinga\Module\Airwave\ProvidedHook\Director;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Director\Hook\ImportSourceHook;
use Icinga\Module\Director\Web\Form\QuickForm;

/**
 * One row per AirWave device. Key column: airwave_id (stable AirWave id).
 * upstream_* lets a sync rule build host parents / dependencies.
 */
class ImportSource extends ImportSourceHook
{
    const COLUMNS = [
        'airwave_id', 'name', 'fqdn', 'management_ip', 'mac', 'serial_number', 'category', 'manufacturer',
        'model', 'firmware', 'operating_mode', 'is_remote_ap', 'monitor_only', 'syslocation', 'syscontact',
        'group_id', 'group_name', 'folder_id', 'folder_path', 'controller_id', 'controller_name',
        'upstream_device_id', 'upstream_device_name', 'upstream_port_index', 'archived',
    ];

    public function getName()
    {
        return 'AirWave devices';
    }

    public static function addSettingsFormFields(QuickForm $form)
    {
        $form->addElement('select', 'category', [
            'label'        => 'Device category',
            'multiOptions' => [
                ''           => '- all -',
                'thin_ap'    => 'Access points (thin_ap)',
                'controller' => 'Controllers',
                'other'      => 'Everything else',
            ],
        ]);
        $form->addElement('select', 'include_archived', [
            'label'        => 'Include archived devices',
            'description'  => 'Devices that disappeared from AirWave. Useful with a Director'
                . ' "purge" policy that should only act after you decide.',
            'multiOptions' => ['n' => 'No', 'y' => 'Yes'],
            'value'        => 'n',
        ]);
    }

    public function listColumns()
    {
        return self::COLUMNS;
    }

    public function fetchData()
    {
        $where = [];
        $params = [];
        if ($this->getSetting('include_archived', 'n') !== 'y') {
            $where[] = 'd.archived_at IS NULL';
        }
        $category = (string) $this->getSetting('category', '');
        if ($category === 'other') {
            $where[] = "COALESCE(d.category, '') NOT IN ('thin_ap', 'controller')";
        } elseif ($category !== '') {
            $where[] = 'd.category = ?';
            $params[] = $category;
        }
        $rows = Db::all(
            'SELECT d.id AS airwave_id, d.name, d.fqdn, CAST(host(d.lan_ip) AS text) AS management_ip,'
            . ' CAST(d.lan_mac AS text) AS mac, d.serial_number, d.category, d.manufacturer, d.model, d.firmware,'
            . ' d.operating_mode, d.is_remote_ap, d.monitor_only, d.syslocation, d.syscontact,'
            . ' d.group_id, d.group_name, d.folder_id, d.folder_path, d.controller_id, c.name AS controller_name,'
            . ' d.upstream_device_id, u.name AS upstream_device_name, d.upstream_port_index,'
            . ' d.archived_at IS NOT NULL AS archived'
            . ' FROM airwave_device d LEFT JOIN airwave_device c ON c.id = d.controller_id'
            . ' LEFT JOIN airwave_device u ON u.id = d.upstream_device_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY d.id',
            $params
        );
        foreach ($rows as $row) {
            foreach (['is_remote_ap', 'monitor_only', 'archived'] as $bool) {
                $row->$bool = $row->$bool === null ? null : Db::isTrue($row->$bool);
            }
            foreach (['airwave_id', 'group_id', 'folder_id', 'controller_id', 'upstream_device_id', 'upstream_port_index'] as $int) {
                $row->$int = $row->$int === null ? null : (int) $row->$int;
            }
        }

        return $rows;
    }
}
