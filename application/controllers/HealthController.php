<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Airwave\Settings;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\PollRunsTable;

class HealthController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Collector'));
        $this->addTitle($this->translate('AirWave collector'));
        $this->setAutorefreshInterval(15);
        if (! $this->backendReady()) {
            return;
        }
        $d = Db::row(
            'SELECT *, EXTRACT(EPOCH FROM started_at) AS start_e, EXTRACT(EPOCH FROM heartbeat_at) AS beat_e,'
            . ' EXTRACT(EPOCH FROM last_error_at) AS err_e, EXTRACT(EPOCH FROM stats_at) AS stats_e'
            . ' FROM airwave_daemon WHERE id = 1'
        );
        $due = Db::value(
            "SELECT count(*) FROM airwave_device WHERE archived_at IS NULL AND category = 'thin_ap'"
            . ' AND (detail_at IS NULL OR detail_at < now() - (CAST(? AS integer) * interval \'1 second\'))',
            [Settings::detailInterval()]
        );
        $queued = Db::value("SELECT count(*) FROM airwave_client WHERE lookup_status = 'queued'");
        $this->content()->add($this->nameValue([
            $this->translate('AirWave')           => trim(($d->airwave_name ?? '') . ' ' . ($d->airwave_version ?? '')),
            $this->translate('Daemon host / pid') => Format::text($d->hostname) . ' / ' . Format::text($d->pid),
            $this->translate('Running now')       => Db::lockHeld() ? $this->translate('yes (holds collector lock)')
                : $this->translate('no'),
            $this->translate('Started')           => Format::dateTime($d->start_e),
            $this->translate('Heartbeat')         => Format::ago($d->beat_e),
            $this->translate('AirWave statistics') => Format::ago($d->stats_e),
            $this->translate('Last error')        => $d->last_error
                ? Format::ago($d->err_e) . ': ' . $d->last_error : $this->translate('none'),
            $this->translate('AP details overdue') => sprintf(
                $this->translate('%d (target age %s)'),
                $due,
                Format::duration(Settings::detailInterval())
            ),
            $this->translate('Client lookups queued') => (string) (int) $queued,
        ]));
        $this->content()->add($this->h2($this->translate('Poll runs')));
        (new PollRunsTable($this->url()))->renderTo($this);
    }
}
