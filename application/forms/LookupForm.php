<?php

namespace Icinga\Module\Airwave\Forms;

use Icinga\Module\Airwave\Collector\Store;
use ipl\Web\Compat\CompatForm;

/**
 * Queues an AirWave lookup for one client. The collector daemon performs it
 * (client_search.xml + client_detail.xml), the client page refreshes.
 */
class LookupForm extends CompatForm
{
    /** @var int */
    protected $clientId;

    /** @var bool */
    protected $again;

    public function __construct(int $clientId, bool $again)
    {
        $this->clientId = $clientId;
        $this->again = $again;
    }

    protected function assemble()
    {
        $this->addElement('submit', 'btn_lookup', [
            'label' => $this->again
                ? mt('airwave', 'Look up in AirWave again')
                : mt('airwave', 'Look up in AirWave (MAC, user, SSID, VLAN, history)'),
        ]);
    }

    protected function onSuccess()
    {
        Store::requestLookup($this->clientId);
    }
}
