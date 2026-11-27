<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Link;
use Icinga\Module\Airwave\Format;
use ipl\Html\Html;

/**
 * Neighbouring APs heard by managed APs (ap_detail.xml), one row per
 * neighbour id. By default neighbours AirWave reports as "managed" are hidden.
 */
class RoguesTable extends BaseTable
{
    const MAX_LINKS = 5;

    protected $searchColumns = [
        'n.name', 'n.ssid', 'n.radio_mac', 'n.vendor', 'n.security', 'n.neighbor_type', 'd.name', 'd.group_name',
    ];

    protected function defineColumns(): array
    {
        return [
            'name'     => [$this->translate('Neighbour'), 'max(n.name)', 'ASC'],
            'ssid'     => [$this->translate('SSID'), 'max(n.ssid)', 'ASC'],
            'type'     => [$this->translate('Type'), 'max(n.neighbor_type)', 'ASC'],
            'signal'   => [$this->translate('Strongest signal'), 'max(n.signal)', 'DESC'],
            'heard'    => [$this->translate('Heard by APs'), 'count(DISTINCT n.device_id)', 'DESC'],
            'sites'    => [$this->translate('Sites'), null, 'ASC'],
            'channels' => [$this->translate('Channels'), null, 'ASC'],
            'security' => [$this->translate('Security'), 'max(n.security)', 'ASC'],
            'vendor'   => [$this->translate('Vendor'), 'max(n.vendor)', 'ASC'],
            'seen'     => [$this->translate('Last discovered'), 'max(n.last_discovered)', 'DESC'],
        ];
    }

    protected function defaultSort(): string
    {
        return 'signal';
    }

    public function prepareQuery()
    {
        return $this->db()->select()->from(['n' => 'airwave_neighbor'], [
            'neighbor_id'   => 'n.neighbor_id',
            'name'          => 'max(n.name)',
            'radio_mac'     => new \Zend_Db_Expr('max(CAST(n.radio_mac AS text))'),
            'ssid'          => 'max(n.ssid)',
            'neighbor_type' => 'max(n.neighbor_type)',
            'best_signal'   => 'max(n.signal)',
            'heard_by'      => 'count(DISTINCT n.device_id)',
            'aps'           => new \Zend_Db_Expr(
                "json_agg(DISTINCT jsonb_build_object('id', d.id, 'name', d.name))"
            ),
            'sites'         => new \Zend_Db_Expr(
                "json_agg(DISTINCT jsonb_build_object('id', d.group_id, 'name', d.group_name))"
                . ' FILTER (WHERE d.group_id IS NOT NULL)'
            ),
            'channels'      => new \Zend_Db_Expr("string_agg(DISTINCT CAST(n.channel AS text), ', ')"),
            'security'      => 'max(n.security)',
            'vendor'        => 'max(n.vendor)',
            'seen_e'        => 'EXTRACT(EPOCH FROM max(n.last_discovered))',
        ])->join(['d' => 'airwave_device'], 'd.id = n.device_id', [])
          ->where('d.archived_at IS NULL')
          ->group('n.neighbor_id');
    }

    /** Hide neighbours AirWave reports as managed (default view) */
    public function hideManaged(): self
    {
        $this->getQuery()->where("COALESCE(lower(n.neighbor_type), '') <> 'managed'");

        return $this;
    }

    public function filterGroup(int $groupId): self
    {
        $this->getQuery()->where('d.group_id = ?', $groupId);

        return $this;
    }

    /**
     * Comma separated links for a json_agg list of {id, name}
     */
    protected function linkList($json, string $url): array
    {
        $items = json_decode((string) $json, true) ?: [];
        usort($items, function ($a, $b) {
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });
        $out = [];
        foreach (array_slice($items, 0, self::MAX_LINKS) as $i => $item) {
            if ($i > 0) {
                $out[] = ', ';
            }
            $out[] = Link::create($item['name'] ?: '#' . $item['id'], $url, ['id' => $item['id']]);
        }
        $more = count($items) - self::MAX_LINKS;
        if ($more > 0) {
            $all = implode(', ', array_map(function ($item) {
                return $item['name'] ?: '#' . $item['id'];
            }, $items));
            $out[] = Html::tag('span', ['title' => $all], sprintf(' +%d more', $more));
        }

        return $out ?: ['-'];
    }

    public function renderRow($row)
    {
        $label = $row->name ?: $row->radio_mac;
        // AirWave often uses the MAC as the name; only add the MAC line for real names
        $normalize = function ($v) {
            return strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string) $v));
        };
        $showMac = $row->radio_mac && $row->name && $normalize($row->name) !== $normalize($row->radio_mac);

        return $this::row([
            [
                static::v($label),
                $showMac ? [Html::tag('br'), Html::tag('small', $row->radio_mac)] : null,
            ],
            static::v($row->ssid),
            static::v($row->neighbor_type),
            $row->best_signal === null ? '-' : $row->best_signal . ' dBm',
            [Html::tag('strong', (string) (int) $row->heard_by), ': ', $this->linkList($row->aps, 'airwave/device')],
            $this->linkList($row->sites, 'airwave/site'),
            static::v($row->channels),
            static::v($row->security),
            static::v($row->vendor),
            Format::ago($row->seen_e),
        ]);
    }
}
