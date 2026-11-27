<?php

namespace Icinga\Module\Airwave\ProvidedHook\Icingadb;

use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Icingadb\Hook\HostDetailExtensionHook;
use Icinga\Module\Icingadb\Model\Host;
use ipl\Html\Html;
use ipl\Html\HtmlString;
use ipl\Html\ValidHtml;
use ipl\Stdlib\Filter;
use ipl\Web\Url;
use ipl\Web\Widget\Link;

/**
 * AirWave summary on Icinga DB host pages. Match order: vars.airwave_id,
 * then host name = AirWave name / FQDN, then host address = device IP.
 * Never breaks the host page: any error renders nothing.
 */
class HostDetailExtension extends HostDetailExtensionHook
{
    public function getHtmlForObject(Host $host): ValidHtml
    {
        try {
            $d = $this->findDevice($host);
        } catch (\Throwable $e) {
            return new HtmlString('');
        }
        if ($d === null) {
            return new HtmlString('');
        }
        $status = Db::isTrue($d->planned_maintenance) ? 'planned maintenance'
            : (Db::isTrue($d->is_up) ? 'up' : 'DOWN');
        $lines = [
            Html::tag('p', [
                new Link($d->name ?: '#' . $d->id, Url::fromPath('airwave/device', ['id' => $d->id])),
                sprintf(
                    ' - %s; %s; site %s; %d clients; inventory %s',
                    $status,
                    trim(($d->model ?? '') . ' ' . ($d->firmware ?? '')) ?: (string) $d->category,
                    $d->group_name ?? '-',
                    (int) $d->client_count,
                    Format::ago($d->seen_e)
                ),
            ]),
        ];
        if ($d->upstream_device_id !== null) {
            $lines[] = Html::tag('p', [
                'Uplink: ',
                new Link(
                    $d->upstream_name ?: '#' . $d->upstream_device_id,
                    Url::fromPath('airwave/device', ['id' => $d->upstream_device_id])
                ),
                $d->upstream_port_index === null ? '' : ' port ' . $d->upstream_port_index,
            ]);
        }
        if ($d->syslocation) {
            $lines[] = Html::tag('p', 'Location: ' . $d->syslocation);
        }

        return Html::tag('div', ['class' => 'icinga-module module-airwave'], array_merge([Html::tag('h2', 'AirWave')], $lines));
    }

    protected function findDevice(Host $host): ?object
    {
        $select = 'SELECT d.*, EXTRACT(EPOCH FROM d.last_seen_at) AS seen_e, u.name AS upstream_name'
            . ' FROM airwave_device d LEFT JOIN airwave_device u ON u.id = d.upstream_device_id'
            . ' WHERE d.archived_at IS NULL AND ';
        $id = $this->customVar($host, 'airwave_id');
        if ($id !== null && ctype_digit($id)) {
            if ($d = Db::row($select . 'd.id = ?', [(int) $id])) {
                return $d;
            }
        }
        if ($d = Db::row(
            $select . '(lower(d.name) = lower(?) OR lower(d.fqdn) = lower(?)) ORDER BY d.id LIMIT 1',
            [$host->name, $host->name]
        )) {
            return $d;
        }
        if ($host->address && filter_var($host->address, FILTER_VALIDATE_IP)) {
            return Db::row($select . 'd.lan_ip = CAST(? AS inet) ORDER BY d.id LIMIT 1', [$host->address]);
        }

        return null;
    }

    protected function customVar(Host $host, string $name): ?string
    {
        $var = $host->customvar->filter(Filter::equal('name', $name))->first();
        if ($var === null) {
            return null;
        }
        $value = json_decode($var->value);

        return is_scalar($value) ? (string) $value : null;
    }
}
