<?php

namespace Icinga\Module\Airwave\Controllers;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\DevicesTable;
use ipl\Html\Html;

class IndexController extends Controller
{
    public function indexAction()
    {
        $this->addSingleTab($this->translate('Overview'));
        $this->addTitle($this->translate('AirWave'));
        $this->setAutorefreshInterval(60);
        if (! $this->backendReady()) {
            return;
        }
        $this->addFreshnessHint();

        $c = Db::row(
            "SELECT count(*) FILTER (WHERE category = 'thin_ap') AS aps,"
            . " count(*) FILTER (WHERE category = 'thin_ap' AND is_up AND NOT COALESCE(planned_maintenance, false)) AS aps_up,"
            . ' count(*) FILTER (WHERE NOT is_up AND NOT COALESCE(planned_maintenance, false)) AS down,'
            . ' count(*) FILTER (WHERE COALESCE(planned_maintenance, false)) AS maintenance,'
            . " count(*) FILTER (WHERE category = 'controller') AS controllers,"
            . ' count(DISTINCT group_id) AS sites,'
            . ' (SELECT count(*) FROM airwave_association WHERE disconnected_at IS NULL) AS clients'
            . ' FROM airwave_device WHERE archived_at IS NULL'
        );
        $d = Db::row('SELECT airwave_name, airwave_version, stats FROM airwave_daemon WHERE id = 1');
        $stats = json_decode((string) ($d->stats ?? '{}'), true) ?: [];

        $tiles = Html::tag('div', ['class' => 'airwave-tiles']);
        $tile = function (
            string $label,
            $value,
            ?string $url,
            ?array $params,
            bool $problem = false,
            ?string $externalUrl = null,
            ?string $title = null
        ) use ($tiles) {
            if ($value === null) {
                return;
            }
            $inner = [Html::tag('strong', (string) $value), Html::tag('span', $label)];
            $class = 'airwave-tile' . ($problem ? ' problem' : '');
            if ($externalUrl !== null) {
                $tiles->add(Html::tag('a', [
                    'href'   => $externalUrl,
                    'target' => '_blank',
                    'rel'    => 'noopener noreferrer',
                    'class'  => $class,
                    'title'  => $title,
                ], $inner));
            } elseif ($url === null) {
                $tiles->add(Html::tag('div', ['class' => $class, 'title' => $title], $inner));
            } else {
                $tiles->add(Link::create($inner, $url, $params, ['class' => $class, 'title' => $title]));
            }
        };
        $airwaveUrl = \Icinga\Module\Airwave\Settings::baseUrl();
        $inAirwave = $this->translate('AirWave\'s API reports only the count, not which devices.'
            . ' Opens AirWave to investigate.');

        $tile($this->translate('Sites'), $c->sites, 'airwave/sites', null);
        $tile($this->translate('APs up'), sprintf('%d / %d', $c->aps_up, $c->aps), 'airwave/devices', ['category' => 'thin_ap']);
        $tile($this->translate('Down'), $c->down, 'airwave/devices', ['problems' => 1], (int) $c->down > 0);
        $tile($this->translate('Maintenance'), $c->maintenance, null, null);
        $tile($this->translate('Controllers'), $c->controllers, 'airwave/devices', ['category' => 'controller']);
        $tile($this->translate('Clients now'), $c->clients, 'airwave/clients', null);
        $tile($this->translate('Rogue APs'), $stats['rogue'] ?? null, 'airwave/rogues', null,
            (int) ($stats['rogue'] ?? 0) > 0);
        $tile($this->translate('Config mismatched ↗'), $stats['mismatched'] ?? null, null, null,
            (int) ($stats['mismatched'] ?? 0) > 0, $airwaveUrl, $inAirwave);
        $tile($this->translate('Config unknown ↗'), $stats['configuration_unknown'] ?? null, null, null,
            false, $airwaveUrl, $inAirwave);
        $tile($this->translate('Audit disabled ↗'), $stats['audit_disabled'] ?? null, null, null,
            false, $airwaveUrl, $inAirwave);
        $tile($this->translate('VPN clients'), $stats['vpn_count'] ?? null, null, null);
        $this->content()->add($tiles);
        if ($d && $d->airwave_name) {
            $this->content()->add(Html::tag('p', sprintf('%s %s', $d->airwave_name, $d->airwave_version ?? '')));
        }

        $this->content()->add($this->h2($this->translate('Down (not in planned maintenance)')));
        $problems = (new DevicesTable())->onlyProblems()->limitRows(50);
        $this->content()->add(count($problems) > 0 ? $problems : Html::tag('p', $this->translate('Nothing is down')));
    }
}
