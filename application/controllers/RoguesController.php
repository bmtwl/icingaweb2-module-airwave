<?php

namespace Icinga\Module\Airwave\Controllers;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\RoguesTable;
use ipl\Html\Html;

class RoguesController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Rogues'));
        $this->addTitle($this->translate('Rogue / neighbouring APs'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            return;
        }
        $this->addFreshnessHint();

        $showAll = (bool) $this->params->get('all');
        $stats = json_decode((string) Db::value('SELECT stats FROM airwave_daemon WHERE id = 1'), true) ?: [];
        $this->content()->add(Html::tag('p', ['class' => 'airwave-note'], [
            sprintf(
                $this->translate('AirWave counts %s rogue APs. This list shows what your APs hear in their RF'
                    . ' neighbour scans (refreshed with each AP detail poll), %s. '),
                isset($stats['rogue']) ? (int) $stats['rogue'] : '?',
                $showAll ? $this->translate('including managed APs')
                    : $this->translate('without neighbours AirWave reports as managed')
            ),
            $showAll
                ? Link::create($this->translate('Hide managed'), 'airwave/rogues')
                : Link::create($this->translate('Show all'), 'airwave/rogues', ['all' => 1]),
        ]));

        $table = new RoguesTable($this->url());
        if (! $showAll) {
            $table->hideManaged();
        }
        $table->renderTo($this);
    }
}
