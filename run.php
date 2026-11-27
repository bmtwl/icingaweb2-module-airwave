<?php

use Icinga\Application\Modules\Module;

/** @var \Icinga\Application\Modules\Module $this */
if (Module::exists('director')) {
    $this->provideHook('director/ImportSource');
}

if (Module::exists('icingadb')) {
    $this->provideHook('icingadb/HostDetailExtension');
}
