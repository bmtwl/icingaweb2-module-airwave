# Airwave read-only probe

`awprobe.py` is a standard-library Python 3 probe for Aruba AirWave 8.3 XML API
discovery. It authenticates with an AirWave session, performs GET requests only
after login, and never executes an AirWave management or batch command.

## Credentials

Create a file readable only by the probe user:

```sh
install -m 0600 /dev/null "$HOME/.config/airwave-probe.env"
editor "$HOME/.config/airwave-probe.env"
```

Contents:

```ini
AIRWAVE_URL=https://airwave.example.net/
AIRWAVE_USERNAME=icinga-api-probe
AIRWAVE_PASSWORD=replace-me
# Optional private CA bundle:
AIRWAVE_CA_FILE=/etc/ssl/certs/airwave-chain.pem
```

The parser accepts one optional pair of quotes around a value, but values are
never shell-evaluated. Environment variables with the same names override the
file. The password is intentionally not accepted as a command-line argument.

For the daemon, use `/etc/icinga-airwave/credentials.env` owned by
`icinga-airwave`. The daemon configuration does not need `AIRWAVE_URL` in that
file because the module Backend tab stores the URL.

## Probe sequence

Test authentication and TLS first:

```sh
python3 tools/awprobe.py \
  --config "$HOME/.config/airwave-probe.env" \
  login
```

Then probe the known, non-parameterized discovery endpoints:

```sh
python3 tools/awprobe.py \
  --config "$HOME/.config/airwave-probe.env" \
  discover
```

The normal output is a structural shape: element names, attribute names, value
types, array/repeated-element counts, HTTP status, timing, and byte count. Values
are stripped so output can be reviewed safely.

Probe parameterized endpoint shapes after obtaining IDs or search terms:

```sh
python3 tools/awprobe.py --config "$HOME/.config/airwave-probe.env" \
  ap-detail --id 123

python3 tools/awprobe.py --config "$HOME/.config/airwave-probe.env" \
  client-search --query aa:bb:cc
```

Supported named commands:

- `amp-stats`
- `folders`
- `aps`
- `ap-detail`
- `ap-search`
- `client-detail`
- `client-search`
- `client-location`
- `rogue-detail`
- `report`

For a not-yet-catalogued read-only GET endpoint:

```sh
python3 tools/awprobe.py --config "$HOME/.config/airwave-probe.env" \
  get 'new_endpoint.xml' --param id=123
```

The generic command refuses a URL on a different origin.

## TLS

System roots are used by default. A private CA can be selected in the config or
with `--ca-file`.

For a one-time self-signed certificate discovery run only:

```sh
python3 tools/awprobe.py \
  --config "$HOME/.config/airwave-probe.env" \
  --insecure \
  amp-stats
```

This mode prints a warning and is never the default. Do not combine it with a
configured CA file.

## Raw evidence

Print raw response values only when explicitly needed:

```sh
python3 tools/awprobe.py --config "$HOME/.config/airwave-probe.env" \
  --raw aps
```

Or keep normal shape output and save raw evidence in a protected directory:

```sh
umask 077
python3 tools/awprobe.py --config "$HOME/.config/airwave-probe.env" \
  --save-raw "$HOME/airwave-probe-evidence" \
  discover
```

Raw evidence can contain client, network, and operational data. The directory
and each saved file are restricted to the running user on POSIX systems. Retain
or share it according to local data-handling policy.

## Failures

Failures print the method, final URL, HTTP status when available, elapsed time,
reason, structural body shape, and a sanitized body. Known username/password
values are replaced with `[REDACTED]`. Exit codes:

- `0`: all requested endpoints succeeded.
- `1`: an HTTP/TLS/network probe failed.
- `2`: invalid configuration or arguments.

## Tests

```sh
python3 -m unittest -v tools/test_awprobe.py
```

No production AirWave connection is required for the unit tests.
