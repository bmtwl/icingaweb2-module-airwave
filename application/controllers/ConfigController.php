<?php

namespace Icinga\Module\Airwave\Controllers;

use Icinga\Application\Config;
use Icinga\Module\Airwave\Forms\Config\BackendConfigForm;
use Icinga\Web\Controller\ModuleActionController;

class ConfigController extends ModuleActionController
{
    public function init()
    {
        $this->assertPermission('config/modules');
    }

    public function backendAction()
    {
        $form = (new BackendConfigForm())->setIniConfig(Config::module('airwave'));
        $form->handleRequest();

        $this->view->tabs = $this->Module()->getConfigTabs()->activate('backend');
        $this->view->form = $form;
    }
}
