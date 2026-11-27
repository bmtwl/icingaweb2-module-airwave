<?php

namespace Icinga\Module\Airwave\Web\Table;

use Icinga\Module\Airwave\Format;

class PollRunsTable extends BaseTable
{
    protected $searchColumns = ['p.poll_class', 'p.status', 'p.error'];

    protected function defineColumns(): array
    {
        return [
            'started'  => [$this->translate('Started'), 'p.started_at', 'DESC'],
            'class'    => [$this->translate('Class'), 'p.poll_class', 'ASC'],
            'status'   => [$this->translate('Status'), 'p.status', 'ASC'],
            'duration' => [$this->translate('Duration'), 'p.finished_at - p.started_at', 'DESC'],
            'rows'     => [$this->translate('Rows'), 'p.rows', 'DESC'],
            'requests' => [$this->translate('Requests'), 'p.requests', 'DESC'],
            'bytes'    => [$this->translate('Received'), 'p.bytes', 'DESC'],
            'error'    => [$this->translate('Error'), null, 'ASC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'started';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['p' => 'airwave_poll_run'], [
            'started_e'  => 'EXTRACT(EPOCH FROM p.started_at)',
            'duration'   => 'EXTRACT(EPOCH FROM p.finished_at - p.started_at)',
            'poll_class' => 'p.poll_class',
            'status'     => 'p.status',
            'rows'       => 'p.rows',
            'requests'   => 'p.requests',
            'bytes'      => 'p.bytes',
            'error'      => 'p.error',
        ]);
    }

    public function renderRow($row)
    {
        $class = ['ok' => 'up', 'partial' => 'maintenance', 'failed' => 'down'][$row->status] ?? 'unknown';

        return $this::row([
            Format::dateTime($row->started_e),
            $row->poll_class,
            static::badge($class, $row->status),
            $row->duration === null ? '-' : sprintf('%.1fs', $row->duration),
            (int) $row->rows,
            (int) $row->requests,
            Format::bytes((float) $row->bytes),
            static::v($row->error === null ? null : substr($row->error, 0, 200)),
        ]);
    }
}
