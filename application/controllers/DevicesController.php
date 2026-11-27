<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\DevicesTable;

class DevicesController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Devices'));
        $this->setAutorefreshInterval(60);
        $category = $this->params->get('category');
        $folder = $this->params->get('folder');
        $titles = [
            'thin_ap'    => $this->translate('Access points'),
            'controller' => $this->translate('Controllers'),
            'other'      => $this->translate('Other devices'),
        ];
        if (! $this->backendReady()) {
            $this->addTitle($this->translate('AirWave devices'));
            return;
        }

        $table = new DevicesTable($this->url());
        $title = $titles[$category] ?? $this->translate('AirWave devices');
        if (isset($titles[$category])) {
            $table->filterCategory($category);
        }
        if ($folder !== null && ctype_digit((string) $folder)) {
            $table->filterFolder((int) $folder);
            $path = Db::value('SELECT path FROM airwave_folder WHERE id = ?', [(int) $folder]);
            $title = sprintf($this->translate('Devices in %s'), $path ?: "#$folder");
        }
        if ($this->params->get('problems')) {
            $table->onlyProblems();
            $title = $this->translate('Devices down');
        }
        $this->addTitle($title);
        $this->addFreshnessHint();
        $table->renderTo($this);
    }
}
