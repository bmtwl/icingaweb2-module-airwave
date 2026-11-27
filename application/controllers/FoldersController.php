<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\FoldersTable;
use ipl\Html\Html;

class FoldersController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Folders'));
        $this->addTitle($this->translate('AirWave folders'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            return;
        }
        $this->addFreshnessHint();
        $this->content()->add(Html::tag('p', ['class' => 'airwave-note'], $this->translate(
            'Counters and bandwidth are AirWave\'s own folder figures, in AirWave\'s units.'
        )));
        (new FoldersTable($this->url()))->renderTo($this);
    }
}
