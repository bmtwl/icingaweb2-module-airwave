<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\ClientsTable;
use Icinga\Module\Airwave\Web\Table\DevicesTable;
use ipl\Html\Html;

/**
 * One AirWave group. Devices are the paginated, searchable main list;
 * current clients follow below.
 */
class SiteController extends Controller
{
    public function indexAction()
    {
        $id = $this->requireId();
        $this->addSingleTab($this->translate('Site'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            $this->addTitle("#$id");
            return;
        }
        if ((int) Db::value('SELECT count(*) FROM airwave_device WHERE group_id = ?', [$id]) === 0) {
            $this->httpNotFound($this->translate('Unknown AirWave group'));
        }
        $name = Db::value('SELECT max(group_name) FROM airwave_device WHERE group_id = ?', [$id]);
        $this->addTitle($name ?: "#$id");
        $this->addFreshnessHint();

        (new DevicesTable($this->url()))->filterGroup($id)->renderTo($this);

        $this->content()->add($this->h2($this->translate('Current clients')));
        $clients = (new ClientsTable())->filterGroup($id)->limitRows(500);
        $this->content()->add(count($clients) > 0 ? $clients : Html::tag('p', $this->translate('None')));
    }
}
