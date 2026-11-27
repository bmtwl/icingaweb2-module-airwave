<?php

namespace Icinga\Module\Airwave\Controllers;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Airwave\Forms\LookupForm;
use Icinga\Module\Airwave\Web\Controller;
use Icinga\Module\Airwave\Web\Table\SessionsTable;
use ipl\Html\Html;
use ipl\Html\Table;

class ClientController extends Controller
{
    public function indexAction()
    {
        $id = $this->requireId();
        $this->addSingleTab($this->translate('Client'));
        if (! $this->backendReady()) {
            $this->addTitle("#$id");
            return;
        }
        $c = Db::row(
            'SELECT c.*, CAST(c.mac AS text) AS mac_text, EXTRACT(EPOCH FROM c.first_seen_at) AS first_e,'
            . ' EXTRACT(EPOCH FROM c.last_seen_at) AS seen_e, EXTRACT(EPOCH FROM c.lookup_at) AS lookup_e,'
            . ' EXTRACT(EPOCH FROM c.lookup_requested_at) AS requested_e,'
            . ' a.role, a.rssi, a.signal, a.snr, a.radio_mode, a.ipv6,'
            . ' CAST(host(a.ipv4) AS text) AS ipv4, a.device_id FROM airwave_client c'
            . ' LEFT JOIN airwave_association a ON a.client_id = c.id AND a.disconnected_at IS NULL'
            . ' WHERE c.id = ?',
            [$id]
        );
        if ($c === null) {
            $this->httpNotFound($this->translate('Unknown AirWave client'));
        }
        $this->addTitle($c->name ?: "#$id");
        // poll quickly while a lookup is pending
        $this->setAutorefreshInterval($c->lookup_status === 'queued' ? 5 : 60);
        $connected = $c->device_id !== null;

        $this->content()->add($this->nameValue([
            $this->translate('Status')      => Html::tag(
                'span',
                ['class' => 'airwave-badge ' . ($connected ? 'up' : 'unknown')],
                $connected ? $this->translate('connected') : $this->translate('not connected')
            ),
            $this->translate('AirWave client id') => (string) $c->id,
            $this->translate('Device type') => $c->device_type,
            $this->translate('Vendor')      => $c->vendor,
            $this->translate('IPv4 / IPv6') => $connected ? Format::text($c->ipv4) . ' / ' . Format::text($c->ipv6) : null,
            $this->translate('Role')        => $connected ? $c->role : null,
            $this->translate('Radio')       => $connected ? sprintf(
                '%s, SNR %s dB, signal %s dBm',
                Format::text($c->radio_mode),
                Format::text($c->snr),
                Format::text($c->signal)
            ) : null,
            $this->translate('Seen')        => sprintf(
                $this->translate('first %s, last %s'),
                Format::dateTime($c->first_e),
                Format::ago($c->seen_e)
            ),
        ]));

        $this->content()->add($this->h2($this->translate('AirWave lookup')));
        $this->renderLookup($c);

        $this->content()->add($this->h2($this->translate('Sessions seen by this module')));
        $this->content()->add((new SessionsTable())->filterClient($id)->limitRows(100));

        $history = json_decode((string) $c->airwave_history, true) ?: [];
        if ($history) {
            $this->content()->add($this->h2(sprintf(
                $this->translate('AirWave association history (as of %s)'),
                Format::dateTime($c->lookup_e)
            )));
            $this->content()->add($this->historyTable($history));
        }
    }

    protected function renderLookup(object $c): void
    {
        $status = [
            'queued'    => sprintf($this->translate('Queued %s - the collector will run it shortly'), Format::ago($c->requested_e)),
            'ok'        => sprintf($this->translate('Looked up %s'), Format::ago($c->lookup_e)),
            'not_found' => sprintf($this->translate('Not found in AirWave (%s): %s'), Format::ago($c->lookup_e), $c->lookup_error),
            'failed'    => sprintf($this->translate('Lookup failed (%s): %s'), Format::ago($c->lookup_e), $c->lookup_error),
        ][$c->lookup_status] ?? $this->translate('Never looked up. MAC, username, SSID and VLAN come only from a lookup.');

        $pairs = [$this->translate('Lookup') => $status];
        if ($c->lookup_status === 'ok' || $c->mac_text !== null) {
            $pairs += [
                $this->translate('MAC')      => $c->mac_text,
                $this->translate('Username') => $c->username,
                $this->translate('SSID')     => $c->ssid,
                $this->translate('VLAN')     => $c->vlan,
            ];
        }
        $this->content()->add($this->nameValue($pairs));

        if ($c->lookup_status !== 'queued' && $this->hasPermission('airwave/lookup')) {
            $form = (new LookupForm((int) $c->id, $c->lookup_status !== null))
                ->on(LookupForm::ON_SUCCESS, function () {
                    $this->redirectNow($this->url());
                })
                ->handleRequest($this->getServerRequest());
            $this->content()->add($form);
        }
    }

    protected function historyTable(array $history): Table
    {
        $table = new Table();
        $table->getAttributes()->add('class', 'common-table airwave-table');
        $table->getHeader()->add(Table::row([
            $this->translate('Connected'), $this->translate('Disconnected'), $this->translate('AP'),
            $this->translate('SSID'), $this->translate('User'), $this->translate('VLAN'),
            $this->translate('Radio'), $this->translate('IP'), $this->translate('Data'),
        ], null, 'th'));
        foreach (array_slice($history, 0, 100) as $h) {
            $ap = $h['ap_name'] ?? null;
            if ($h['ap_id'] !== null) {
                $ap = Link::create($ap ?: '#' . $h['ap_id'], 'airwave/device', ['id' => $h['ap_id']]);
            }
            $table->getBody()->add(Table::row([
                Format::dateTime($h['connect'] ?? null),
                ($h['disconnect'] ?? null) === null ? '-' : Format::dateTime($h['disconnect']),
                $ap ?? '-',
                Format::text($h['ssid'] ?? null),
                Format::text($h['username'] ?? null),
                Format::text($h['vlan'] ?? null),
                Format::text($h['radio_mode'] ?? null),
                Format::text(implode(', ', $h['ips'] ?? [])),
                ($h['bytes_used'] ?? null) === null ? '-' : Format::bytes((float) $h['bytes_used']),
            ]));
        }

        return $table;
    }
}
