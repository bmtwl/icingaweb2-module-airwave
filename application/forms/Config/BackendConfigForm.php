<?php

namespace Icinga\Module\Airwave\Forms\Config;

use Icinga\Data\ResourceFactory;
use Icinga\Forms\ConfigForm;

/** Defaults are shown as placeholders; they live in Settings only */
class BackendConfigForm extends ConfigForm
{
    public function init()
    {
        $this->setName('form_config_airwave_backend');
        $this->setSubmitLabel($this->translate('Save Changes'));
    }

    public function createElements(array $formData)
    {
        $resources = [];
        foreach (ResourceFactory::getResourceConfigs('db') as $name => $config) {
            if ($config->get('db') === 'pgsql') {
                $resources[$name] = $name;
            }
        }
        $this->addElement('select', 'db_resource', [
            'label'        => $this->translate('Database resource'),
            'description'  => $this->translate('PostgreSQL resource holding the AirWave data'),
            'multiOptions' => array_merge(['' => $this->translate('(please choose)')], $resources),
            'required'     => true,
        ]);
        $this->addElement('text', 'source_url', [
            'label'       => $this->translate('AirWave URL'),
            'description' => $this->translate('Base URL, e.g. https://airwave.example.com'),
            'required'    => true,
        ]);
        $this->addElement('text', 'source_credentials_file', [
            'label'       => $this->translate('Credentials file'),
            'description' => $this->translate('KEY=VALUE file with AIRWAVE_USERNAME and AIRWAVE_PASSWORD,'
                . ' mode 0600, readable by the daemon user only'),
            'placeholder' => '/etc/icinga-airwave/credentials.env',
        ]);
        $this->addElement('select', 'source_tls_verify', [
            'label'        => $this->translate('Verify TLS certificate'),
            'multiOptions' => ['1' => $this->translate('Yes'), '0' => $this->translate('No')],
        ]);
        $this->addElement('text', 'source_ca_file', [
            'label'       => $this->translate('CA bundle'),
            'description' => $this->translate('Optional PEM file for an internal CA'),
        ]);
        foreach ([
            'system_interval'    => [$this->translate('System poll interval (s)'), '120'],
            'inventory_interval' => [$this->translate('Inventory poll interval (s)'), '300'],
            'detail_interval'    => [$this->translate('Target age of AP client/neighbour/radio data (s)'), '600'],
            'detail_batch_size'  => [$this->translate('AP details per batch'), '25'],
            'detail_pause_ms'    => [$this->translate('Pause between AP detail requests (ms)'), '100'],
            'lookup_batch_size'  => [$this->translate('Client lookups per collector loop'), '2'],
            'request_timeout'    => [$this->translate('Request timeout (s)'), '30'],
            'archive_grace'      => [$this->translate('Archive devices missing from inventory after (s)'), '900'],
            'history_days'       => [$this->translate('Keep client session history (days)'), '30'],
            'poll_run_days'      => [$this->translate('Keep poll run log (days)'), '7'],
            'stale_after'        => [$this->translate('Treat data as stale after (s)'), '900'],
        ] as $key => [$label, $default]) {
            $this->addElement('text', "collector_$key", [
                'label'       => $label,
                'placeholder' => $default,
                'validators'  => [['Digits', true]],
            ]);
        }
    }
}
