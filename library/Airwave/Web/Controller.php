<?php

namespace Icinga\Module\Airwave\Web;

use gipfl\IcingaWeb2\CompatController;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Format;
use Icinga\Module\Airwave\Settings;
use ipl\Html\Html;
use ipl\Html\Table;

/**
 * gipfl CompatController (as in vspheredb): provides controls()/content()/
 * url(), which gipfl tables use to render quick search, paginator and limiter.
 */
abstract class Controller extends CompatController
{
    public function init()
    {
        parent::init();
        $this->assertPermission('module/airwave');
    }

    /** Renders a hint and returns false when the backend is not usable yet */
    protected function backendReady(): bool
    {
        try {
            if (Db::hasSchema()) {
                return true;
            }
            $message = $this->translate('The database has no AirWave schema yet. Start the collector'
                . ' daemon or run "icingacli airwave schema apply".');
        } catch (\Throwable $e) {
            $message = $e->getMessage();
        }
        $this->content()->add(Html::tag('p', ['class' => 'airwave-hint'], $message));

        return false;
    }

    /** One-line warning when the collector looks dead or data is old */
    protected function addFreshnessHint(): void
    {
        $age = Db::value('SELECT EXTRACT(EPOCH FROM now() - heartbeat_at) FROM airwave_daemon WHERE id = 1');
        if ($age === null || (float) $age > Settings::staleAfter()) {
            $this->content()->add(Html::tag('p', ['class' => 'airwave-hint'], sprintf(
                $this->translate('Collector heartbeat %s - data shown may be out of date.'),
                $age === null ? $this->translate('never seen') : Format::duration((float) $age) . ' ago'
            )));
        }
    }

    protected function nameValue(array $pairs): Table
    {
        $table = new Table();
        $table->getAttributes()->add('class', 'name-value-table');
        foreach ($pairs as $name => $value) {
            $table->getBody()->add(Html::tag('tr', [
                Html::tag('th', $name),
                Html::tag('td', ($value === null || $value === '') ? '-' : $value),
            ]));
        }

        return $table;
    }

    protected function h2(string $text)
    {
        return Html::tag('h2', $text);
    }

    /** Integer id parameter or 404 */
    protected function requireId(): int
    {
        $id = $this->params->getRequired('id');
        if (! ctype_digit((string) $id)) {
            $this->httpNotFound($this->translate('Invalid id'));
        }

        return (int) $id;
    }
}
