<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\SitesTable;

class SitesController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Sites'));
        $this->addTitle($this->translate('Sites (AirWave groups)'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            return;
        }
        $this->addFreshnessHint();
        (new SitesTable($this->url()))->renderTo($this);
    }
}
