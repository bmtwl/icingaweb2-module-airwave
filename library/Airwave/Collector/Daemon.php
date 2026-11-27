<?php

namespace Icinga\Module\Airwave\Collector;

use Icinga\Module\Airwave\Api\Client;
use Icinga\Module\Airwave\Db;
use Icinga\Module\Airwave\Parser\Parser;
use Icinga\Module\Airwave\Settings;
use RuntimeException;
use Throwable;

/**
 * Single collector process. A PostgreSQL advisory lock guarantees one
 * collector per database; the heartbeat is written after every request so
 * long batches never look like a dead daemon.
 *
 * Client lookups are requested from the web UI (a row flag) and executed
 * here, so AirWave credentials never need to be readable by the web server.
 */
class Daemon
{
    const CLASSES = ['system', 'inventory', 'detail'];

    /** @var bool */
    protected $stop = false;

    /** @var bool */
    protected $verbose;

    /** @var ?Client */
    protected $client;

    /** @var Store */
    protected $store;

    /** @var array class => next due epoch */
    protected $due = [];

    /** @var array class => current backoff seconds */
    protected $backoff = [];

    /** @var int */
    protected $lastCleanup = 0;

    public function __construct(bool $verbose = false)
    {
        $this->verbose = $verbose;
        $this->store = new Store();
    }

    public function log(string $level, string $message): void
    {
        if ($level !== 'debug' || $this->verbose) {
            fwrite(STDERR, sprintf("<%s> %s\n", $level, $message));
        }
    }

    protected function client(): Client
    {
        if ($this->client === null) {
            $this->client = new Client();
        }

        return $this->client;
    }

    protected function prepare(): void
    {
        if (Db::ensureSchema()) {
            $this->log('notice', 'Created database schema');
        }
        if (! Db::tryLock()) {
            throw new RuntimeException('Another AirWave collector is running against this database');
        }
        Db::exec(
            'UPDATE airwave_daemon SET hostname = ?, pid = ?, started_at = now(), heartbeat_at = now() WHERE id = 1',
            [gethostname(), getmypid()]
        );
    }

    public function heartbeat(): void
    {
        Db::exec('UPDATE airwave_daemon SET heartbeat_at = now() WHERE id = 1');
    }

    protected function recordError(?string $error): void
    {
        try {
            if ($error === null) {
                Db::exec('UPDATE airwave_daemon SET last_error = NULL WHERE id = 1');
            } else {
                Db::exec(
                    'UPDATE airwave_daemon SET last_error = ?, last_error_at = now() WHERE id = 1',
                    [substr($error, 0, 2000)]
                );
            }
        } catch (Throwable $e) {
            $this->log('error', 'Cannot record error: ' . $e->getMessage());
        }
    }

    /**
     * Run one poll class inside a poll_run record
     *
     * @return array summary
     */
    public function poll(string $class, bool $oneDetail = false): array
    {
        $client = $this->client();
        $requests = $client->requests;
        $bytes = $client->bytes;
        $runId = (int) Db::value(
            'INSERT INTO airwave_poll_run (poll_class, status) VALUES (?, ?) RETURNING id',
            [$class, 'running']
        );
        $status = 'ok';
        $error = null;
        $rows = 0;
        $summary = [];
        try {
            switch ($class) {
                case 'system':
                    $this->store->saveStats(Parser::stats($client->xml('amp_stats.xml')));
                    $this->heartbeat();
                    $rows = $this->store->saveFolders(Parser::folders($client->xml('folder_list.xml')));
                    $summary = ['folders' => $rows];
                    break;
                case 'inventory':
                    $rows = $this->store->saveInventory(
                        Parser::devices($client->xml('ap_list.xml')),
                        Settings::archiveGrace()
                    );
                    $summary = ['devices' => $rows];
                    break;
                case 'detail':
                    $summary = $this->pollDetails($oneDetail ? 1 : Settings::detailBatchSize());
                    $rows = $summary['aps'];
                    if ($summary['failed'] > 0) {
                        $status = $summary['aps'] > 0 ? 'partial' : 'failed';
                        $error = implode('; ', array_slice($summary['errors'], 0, 5));
                    }
                    unset($summary['errors']);
                    break;
                case 'lookup':
                    $summary = $this->processLookups(Settings::lookupBatchSize());
                    $rows = $summary['done'];
                    break;
                default:
                    throw new RuntimeException("Unknown poll class $class");
            }
        } catch (Throwable $e) {
            $status = 'failed';
            $error = $e->getMessage();
        }
        Db::exec(
            'UPDATE airwave_poll_run SET status = ?, finished_at = now(), rows = ?, requests = ?, bytes = ?, error = ?'
            . ' WHERE id = ?',
            [$status, $rows, $client->requests - $requests, $client->bytes - $bytes, $error, $runId]
        );
        if ($status === 'failed') {
            throw new RuntimeException("$class poll failed: $error");
        }

        return ['status' => $status] + $summary;
    }

    protected function pollDetails(int $limit): array
    {
        $result = ['aps' => 0, 'clients' => 0, 'neighbors' => 0, 'failed' => 0, 'errors' => []];
        foreach ($this->store->detailDue($limit, Settings::detailInterval()) as $id) {
            if ($this->stop) {
                break;
            }
            try {
                $saved = $this->store->saveDetail(Parser::detail($this->client()->xml('ap_detail.xml', ['id' => $id])));
                $result['aps']++;
                $result['clients'] += $saved['clients'];
                $result['neighbors'] += $saved['neighbors'];
            } catch (Throwable $e) {
                $result['failed']++;
                $result['errors'][] = "AP $id: " . $e->getMessage();
                $this->store->detailFailed($id, $e->getMessage());
                $this->log('warning', "AP $id detail failed: " . $e->getMessage());
            }
            $this->heartbeat();
            if (Settings::detailPauseMs() > 0) {
                usleep(Settings::detailPauseMs() * 1000);
            }
        }

        return $result;
    }

    /**
     * client_search.xml by the client's current IP, then by name; the record
     * whose id is our AirWave client id wins (fallback: a single record that
     * was last seen on the client's current AP). Then client_detail.xml by MAC.
     */
    protected function processLookups(int $limit): array
    {
        $result = ['done' => 0, 'not_found' => 0, 'failed' => 0];
        foreach ($this->store->pendingLookups($limit) as $c) {
            if ($this->stop) {
                break;
            }
            $id = (int) $c->id;
            try {
                $record = null;
                foreach (array_unique(array_filter([$c->ip, $c->name])) as $query) {
                    $records = Parser::clientSearch($this->client()->xml('client_search.xml', ['query' => $query]));
                    $this->heartbeat();
                    foreach ($records as $r) {
                        if ($r['id'] === $id && $r['mac'] !== null) {
                            $record = $r;
                            break 2;
                        }
                    }
                    $withMac = array_values(array_filter($records, function ($r) {
                        return $r['mac'] !== null;
                    }));
                    if (count($withMac) === 1 && $c->device_id !== null
                        && $withMac[0]['last_ap_id'] === (int) $c->device_id
                    ) {
                        $record = $withMac[0];
                        break;
                    }
                }
                if ($record === null) {
                    $this->store->lookupFailed($id, 'not_found', $c->ip === null && $c->name === null
                        ? 'Client has no IP or name to search for'
                        : 'AirWave client search returned no matching client');
                    $result['not_found']++;
                    continue;
                }
                $detail = Parser::clientDetail($this->client()->xml('client_detail.xml', ['mac' => $record['mac']]));
                $this->heartbeat();
                $this->store->saveLookup($id, $record, $detail);
                $result['done']++;
            } catch (Throwable $e) {
                $this->store->lookupFailed($id, 'failed', $e->getMessage());
                $this->log('warning', "Lookup of client $id failed: " . $e->getMessage());
                $result['failed']++;
            }
        }

        return $result;
    }

    protected function interval(string $class): int
    {
        switch ($class) {
            case 'system':
                return Settings::systemInterval();
            case 'inventory':
                return Settings::inventoryInterval();
            default:
                return 10; // detail: small batches, the per-AP interval decides what is due
        }
    }

    public function runOnce(): array
    {
        $this->prepare();
        $result = [];
        foreach (self::CLASSES as $class) {
            $result[$class] = $this->poll($class, true);
        }
        $result['lookup'] = $this->poll('lookup');
        $this->client()->close();

        return $result;
    }

    public function run(): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            $handler = function ($signo) {
                $this->log('notice', "Got signal $signo, stopping");
                $this->stop = true;
            };
            pcntl_signal(SIGTERM, $handler);
            pcntl_signal(SIGINT, $handler);
        } else {
            $this->log('warning', 'php-pcntl not loaded, SIGTERM will interrupt mid-request');
        }

        $this->prepare();
        $this->log('notice', 'AirWave collector started');

        while (! $this->stop) {
            try {
                $now = time();
                foreach (self::CLASSES as $class) {
                    if ($this->stop || ($this->due[$class] ?? 0) > $now) {
                        continue;
                    }
                    try {
                        $summary = $this->poll($class);
                        $this->log('debug', "$class: " . json_encode($summary));
                        $this->backoff[$class] = 0;
                        $this->due[$class] = time() + $this->interval($class);
                        $this->recordError(null);
                    } catch (Throwable $e) {
                        $wait = $this->backoff[$class] = min(900, max(30, ($this->backoff[$class] ?? 0) * 2));
                        $this->due[$class] = time() + $wait;
                        $this->log('warning', $e->getMessage() . " (retry in {$wait}s)");
                        $this->recordError($e->getMessage());
                    }
                }
                // user-requested lookups: checked every loop, no poll_run noise when idle
                if (! $this->stop && $this->store->pendingLookups(1)) {
                    try {
                        $this->log('debug', 'lookup: ' . json_encode($this->poll('lookup')));
                    } catch (Throwable $e) {
                        $this->log('warning', $e->getMessage());
                    }
                }
                if (time() - $this->lastCleanup >= 3600) {
                    $this->lastCleanup = time();
                    $this->log('info', 'Cleanup: ' . json_encode(
                        $this->store->cleanup(Settings::historyDays(), Settings::pollRunDays())
                    ));
                }
                $this->heartbeat();
            } catch (Throwable $e) {
                // database trouble: the lock went with the connection, start over
                $this->log('error', get_class($e) . ': ' . $e->getMessage());
                Db::reset();
                $this->sleep(15);
                try {
                    $this->prepare();
                } catch (Throwable $e) {
                    $this->log('error', 'Cannot re-initialize: ' . $e->getMessage());
                    throw $e; // let systemd restart us
                }
            }
            $this->sleep(1);
        }
        if ($this->client !== null) {
            $this->client->close();
        }
        $this->log('notice', 'AirWave collector stopped');
    }

    protected function sleep(int $seconds): void
    {
        $until = time() + $seconds;
        while (! $this->stop && time() < $until) {
            sleep(1);
        }
    }
}
