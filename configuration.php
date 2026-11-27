<?php

/** @var \Icinga\Application\Modules\Module $this */

// Queues an AirWave client lookup (client_search + client_detail, run by the
// daemon). Granted by "Full Module Access" (airwave/*) or a global admin.
$this->providePermission('airwave/lookup', $this->translate('Request AirWave client lookups'));

$section = $this->menuSection(N_('AirWave'))
    ->setIcon('sitemap')
    ->setUrl('airwave')
    ->setPriority(73);
$section->add(N_('Overview'))->setUrl('airwave')->setPriority(10);
$section->add(N_('Sites'))->setUrl('airwave/sites')->setPriority(20);
$section->add(N_('Folders'))->setUrl('airwave/folders')->setPriority(25);
$section->add(N_('Devices'))->setUrl('airwave/devices')->setPriority(30);
$section->add(N_('Clients'))->setUrl('airwave/clients')->setPriority(40);
$section->add(N_('Rogues'))->setUrl('airwave/rogues')->setPriority(45);
$section->add(N_('Collector'))->setUrl('airwave/health')->setPriority(50);

// Global search (header search box): appends ?q=<term> to these lists
$this->provideSearchUrl($this->translate('AirWave devices'), 'airwave/devices?limit=10', 90);
$this->provideSearchUrl($this->translate('AirWave clients'), 'airwave/clients?limit=10', 91);

$this->provideConfigTab('backend', [
    'title' => $this->translate('Configure the AirWave backend'),
    'label' => $this->translate('Backend'),
    'url'   => 'config/backend'
]);
