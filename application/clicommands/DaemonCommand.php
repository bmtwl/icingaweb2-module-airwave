<?php

namespace Icinga\Module\Airwave\Clicommands;

use Icinga\Cli\Command;
use Icinga\Module\Airwave\Collector\Daemon;

/**
 * AirWave collector
 */
class DaemonCommand extends Command
{
    /**
     * Run the collector in the foreground (systemd)
     *
     * USAGE
     *
     *   icingacli airwave daemon run [--verbose]
     */
    public function runAction()
    {
        (new Daemon((bool) $this->params->get('verbose')))->run();
    }

    /**
     * Poll system, inventory, one AP detail and queued lookups once, then exit
     *
     * Fails if the daemon is running (one collector per database).
     *
     * USAGE
     *
     *   icingacli airwave daemon once
     */
    public function onceAction()
    {
        echo json_encode((new Daemon(true))->runOnce(), JSON_PRETTY_PRINT) . "\n";
    }
}
