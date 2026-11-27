<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\ClientsTable;

class ClientsController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Clients'));
        $this->addTitle($this->translate('Connected clients'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            return;
        }
        $this->addFreshnessHint();
        (new ClientsTable($this->url()))->renderTo($this);
    }
}
