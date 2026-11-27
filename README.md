# Icinga Web 2 module: airwave

Aruba AirWave inventory and client visibility for Icinga.

| Part | What it does |
|---|---|
| `icingacli airwave daemon run` | The single collector (systemd). Polls AirWave into PostgreSQL and runs queued client lookups. A Postgres advisory lock allows only one collector per database. |
| Web UI (`AirWave` menu) | Overview, Sites (AirWave groups), Folders, Devices, Clients, Collector. Lists are searchable, sortable and paginated. |
| Global search | The Icinga Web header search box also covers AirWave devices and clients. |
| Director import source | "AirWave devices", keyed on `airwave_id`, including uplink columns for host parents. |
| Icinga DB host detail | AirWave summary, uplink and location on matching host pages. |
| `icingacli airwave check …` | `collector`, `airwave`, `device`, `inventory`, `folder`. These read the database only and never contact AirWave. |

Requirements:
- Icinga Web 2 from the Debian stable packages
- icinga-php-library and icinga-php-thirdparty (gipfl)
- `php-pgsql`, `php-curl`, `php-xml`, `php-pcntl`
- PostgreSQL

## Install

```bash
cp -r airwave /usr/share/icingaweb2/modules/airwave
icingacli module enable airwave

sudo -u postgres createuser -P airwave
sudo -u postgres createdb -O airwave airwave
# Icinga Web: Configuration > Application > Resources > new pgsql resource "airwave"
# Configuration > Modules > airwave > Backend: resource, AirWave URL, TLS settings

useradd -r -g icingaweb2 -d /nonexistent -s /usr/sbin/nologin icinga-airwave
install -d -o icinga-airwave -g icingaweb2 -m 0750 /etc/icinga-airwave
install -o icinga-airwave -g icinga-airwave -m 0600 /dev/null /etc/icinga-airwave/credentials.env
cat > /etc/icinga-airwave/credentials.env   # AIRWAVE_USERNAME=...  AIRWAVE_PASSWORD=...

install -m 0644 contrib/systemd/icinga-airwave.service /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now icinga-airwave
journalctl -u icinga-airwave -f      # the schema is created on first start
```

**Credentials file:**
- Read as plain `KEY=VALUE`. It is never shell-sourced, so special characters in the password are safe.
- The collector refuses to start if the file is readable by group or others.
- Only the daemon reads it. The web UI never contacts AirWave.

AirWave needs a read-only account that can reach the XML API.

## What is collected

| Poll | Endpoint | Default interval | Stored |
|---|---|---|---|
| system | `amp_stats.xml` | 120 s | AirWave name and version; all counters (rogue, mismatched, configuration_unknown, audit_disabled, up/down wired/wireless, clients, VPN) |
| system | `folder_list.xml` | 120 s | Folders with full paths; up/down/mismatch, clients, VPN clients, bandwidth in/out |
| inventory | `ap_list.xml` | 300 s | Devices: uplink device + port, syslocation, syscontact, reboot count; radios |
| detail | `ap_detail.xml?id=N` | each AP every 600 s, 25 per batch | Radio bandwidth, current clients (sessions), RF neighbours |
| lookup | `client_search.xml`, `client_detail.xml` | on request only | MAC, username, SSID, VLAN, AirWave association history |

**Data handling:**
- **Archiving:** devices missing from the inventory for longer than `archive_grace` (900 s) are archived. They are hidden in the UI and `check device` reports them.
- **Sessions:** client sessions are one row per client, AP and radio. Roaming closes the old session. Closed sessions are kept for `history_days` (30).
- **RF neighbours:** replaced on every detail poll.
- **Session expiry:** an expired AirWave session is re-established automatically.
- **Heartbeat:** written after every request.

**Bandwidth units:** folder `bandwidth_in`/`bandwidth_out` and radio `bw` are stored and shown
exactly as AirWave reports them. The module does not convert or label them. Compare one value
with the AirWave UI before setting `--warn-in`/`--crit-in` style thresholds.

## Client lookups

AirWave's AP detail feed has no client MAC or username. A lookup gets them on demand:

1. On a client page, **Look up in AirWave** queues the request. This needs the `airwave/lookup`
   permission, which "Full Module Access" includes.
2. The collector searches `client_search.xml` by the client's current IP, then by its name.
   It takes the record whose id equals the AirWave client id. As a fallback, it takes a
   single record last seen on the client's current AP.
3. It then fetches `client_detail.xml` by that MAC and stores MAC, username, SSID, VLAN and
   the newest 200 AirWave associations.
4. The page refreshes every 5 s while the lookup is queued. One `client_search` call took
   about 7.5 s in testing.

The matching in step 2 is based on one captured response, where the search was by MAC.
Whether AirWave's `query` also matches IPs and names, and whether `record@id` always equals
the client id from `ap_detail`, still needs checking on the first real lookups. If a lookup
reports "not found", look at `tools/awprobe.py client-search --query <ip>` output.

Looked-up clients are searchable by username, MAC and SSID in the Clients list.

## Search

Every list uses gipfl's `ZfQueryBasedTable`, rendered with `renderTo($controller)` as in
vspheredb. That gives the standard Icinga quick search (`?q=`), paginator and limiter. Column
headers are sort links (`?sort=alias asc|desc`).

- **Matching:** case-insensitive substring match. Every space-separated word must match at
  least one search column. `%` and `_` are matched literally.

| List | Searchable columns |
|---|---|
| Devices | name, FQDN, IP, MAC, serial, model, site, folder, firmware, location, contact, uplink device |
| Clients | name, AirWave client id, IPv4/IPv6, vendor, type, role, AP, site, and (after lookup) username, MAC, SSID |
| Sites | group name, folder path, location |
| Folders | folder path |
| Collector | poll class, status, error text |

## Checks

The checks run on the node that has Icinga Web, this module and the DB resource, usually the
master. The Icinga user must be able to read the Icinga Web config:
`usermod -aG icingaweb2 nagios`. Templates are in `contrib/icinga2/airwave.conf`.

| Check | Default behaviour |
|---|---|
| `check collector` | Heartbeat WARNING at 120 s, CRITICAL at 300 s. Also WARNING if the last good inventory is older than three intervals, or a poll class (except lookups) is failing. |
| `check airwave` | AirWave counters. `mismatched` WARNING at 1. Rogue, unknown config, audit disabled and down are reported with perfdata but have no thresholds unless you set `--warn-*`/`--crit-*`. UNKNOWN if the counters are stale. |
| `check device --id N` | Down: CRITICAL. Planned maintenance: OK. Gone from AirWave: CRITICAL. All configurable. UNKNOWN if stale. Shows uplink and location. Perfdata: clients, up, radios_enabled, uptime, reboots (counter), bandwidth (sum of radios). |
| `check inventory` | Up/down/maintenance counts per category or `--group-id`. Maintenance never counts as down. |
| `check folder --id N` | AirWave folder counters. Down WARNING at 1. Optional mismatch and bandwidth thresholds. Perfdata includes bandwidth_in/out and VPN clients, for bandwidth graphs per site. |

Output follows the same contract as the starlink module:
`AIRWAVE STATE - summary | perfdata`, then detail lines.

## Director

1. Create an import source of type **AirWave devices**. The key column is `airwave_id`.
2. In the sync rule:
   - set `vars.airwave_id` from `airwave_id`
   - use `management_ip` as the address
   - use `name` (or `fqdn`) as the object name
3. **Uplinks:** `upstream_device_name` is the AirWave name of the switch/controller the device
   is connected to. Map it to the parent host name, for example through a Director data list
   or by using the same naming in both systems. Use that for `parents` or a dependency apply
   rule, so a switch outage gives one root cause instead of one alert per AP.
   `upstream_port_index` is included for display.
4. **Folder checks:** set `vars.airwave_folders = { "Planer mill" = 12 }` on a host. Folder ids
   are listed on the Folders page; each folder links to its devices.

The Icinga DB host page matches devices in this order:
1. `vars.airwave_id`
2. host name equal to the AirWave name or FQDN
3. host address equal to the device IP

## Not included

- **VisualRF** (`visualrf/location.xml`): left out by request.
- **Rogue AP detail** (`rogue_detail.xml`) and **reports** (`latest_report.xml`): there are
  no captured responses yet, and `rogue_detail` needs ids from an unknown list endpoint.
  The rogue *count* is available now through `check airwave` and the Overview. Capture
  real responses with `tools/awprobe.py rogue-detail --id …` / `report --id …` to build these.

## Development

- `php test/run.php` runs the parser tests. They need php-cli only, not Icinga.
- `tools/awprobe.py` is the AirWave API probe; see `tools/README-awprobe.md`. Its output
  files are git-ignored because they contain real client data.

## Conventions shared with the [starlink module](https://github.com/bmtwl/icingaweb2-module-starlink)

| Topic | Convention |
|---|---|
| DB access | `Icinga\Data\Db\DbConnection` (Zend), as in vspheredb. Positional `?` parameters, rows as objects. No `::` casts in queries; use `CAST(x AS type)`. |
| Schema | `schema/pgsql.sql`. Created by the daemon or `schema apply`, applied one statement at a time. |
| Settings | Typed accessors in `Settings`; each default lives in one place. |
| Single instance | Postgres advisory lock, plus a daemon row with a heartbeat. |
| Lists | gipfl `ZfQueryBasedTable` + `renderTo()`. |
| Checks | Shared `CheckResult` output builder. |
| Hooks | Registered only if the providing module exists. |
| Credentials | Plain `KEY=VALUE` file, mode 0600 enforced, daemon-only. |
