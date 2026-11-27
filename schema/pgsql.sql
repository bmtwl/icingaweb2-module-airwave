-- AirWave module schema, version 1 (PostgreSQL)
-- Applied one statement at a time by "icingacli airwave schema apply" or the
-- daemon on start. Keep it free of functions / DO blocks (split on ';').

CREATE TABLE airwave_schema (
  version     integer PRIMARY KEY,
  applied_at  timestamptz NOT NULL DEFAULT now()
);

-- single row: collector process + AirWave system info (amp_stats.xml)
CREATE TABLE airwave_daemon (
  id               smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  hostname         text,
  pid              integer,
  started_at       timestamptz,
  heartbeat_at     timestamptz,
  last_error       text,
  last_error_at    timestamptz,
  airwave_name     text,
  airwave_version  text,
  stats            jsonb NOT NULL DEFAULT '{}'::jsonb,
  stats_at         timestamptz
);

CREATE TABLE airwave_poll_run (
  id           bigserial PRIMARY KEY,
  poll_class   text NOT NULL,
  status       text NOT NULL CHECK (status IN ('running', 'ok', 'partial', 'failed')),
  started_at   timestamptz NOT NULL DEFAULT now(),
  finished_at  timestamptz,
  rows         integer NOT NULL DEFAULT 0,
  requests     integer NOT NULL DEFAULT 0,
  bytes        bigint NOT NULL DEFAULT 0,
  error        text
);
CREATE INDEX airwave_poll_run_class ON airwave_poll_run (poll_class, started_at DESC);

-- bandwidth_* are stored exactly as AirWave reports them
CREATE TABLE airwave_folder (
  id                bigint PRIMARY KEY,
  parent_id         bigint,
  name              text NOT NULL,
  path              text NOT NULL,
  client_count      integer,
  vpn_client_count  integer,
  up_count          integer,
  down_count        integer,
  mismatch_count    integer,
  bandwidth_in      numeric,
  bandwidth_out     numeric,
  last_seen_at      timestamptz NOT NULL DEFAULT now(),
  archived_at       timestamptz
);

CREATE TABLE airwave_device (
  id                    bigint PRIMARY KEY,
  controller_id         bigint,
  upstream_device_id    bigint,
  upstream_port_index   integer,
  folder_id             bigint,
  folder_path           text,
  group_id              bigint,
  group_name            text,
  category              text,
  name                  text,
  fqdn                  text,
  lan_ip                inet,
  lan_mac               macaddr,
  serial_number         text,
  manufacturer          text,
  model                 text,
  firmware              text,
  operating_mode        text,
  syslocation           text,
  syscontact            text,
  is_remote_ap          boolean,
  is_up                 boolean,
  monitor_only          boolean,
  planned_maintenance   boolean,
  client_count          integer,
  reboot_count          integer,
  snmp_uptime           bigint,
  last_contacted_at     timestamptz,
  last_reboot_at        timestamptz,
  detail_at             timestamptz,
  detail_error          text,
  first_seen_at         timestamptz NOT NULL DEFAULT now(),
  last_seen_at          timestamptz NOT NULL DEFAULT now(),
  archived_at           timestamptz,
  payload               jsonb NOT NULL DEFAULT '{}'::jsonb
);
CREATE INDEX airwave_device_group ON airwave_device (group_id);
CREATE INDEX airwave_device_folder ON airwave_device (folder_id);
CREATE INDEX airwave_device_upstream ON airwave_device (upstream_device_id);
CREATE INDEX airwave_device_category ON airwave_device (category);
CREATE INDEX airwave_device_detail_due ON airwave_device (detail_at NULLS FIRST) WHERE archived_at IS NULL;

-- inventory writes everything but bandwidth; AP detail writes bandwidth
CREATE TABLE airwave_radio (
  device_id             bigint NOT NULL REFERENCES airwave_device (id) ON DELETE CASCADE,
  radio_index           integer NOT NULL,
  radio_interface       integer,
  radio_mac             macaddr,
  radio_type            text,
  operational_mode      text,
  enabled               boolean,
  channel               integer,
  transmit_power_dbm    integer,
  antenna               text,
  antenna_gain          numeric,
  bandwidth             numeric,
  bandwidth_at          timestamptz,
  payload               jsonb NOT NULL DEFAULT '{}'::jsonb,
  PRIMARY KEY (device_id, radio_index)
);

-- id is AirWave's own client id. lookup_* / mac / username etc. are only
-- filled by an on-demand lookup (client_search.xml + client_detail.xml).
CREATE TABLE airwave_client (
  id                   bigint PRIMARY KEY,
  name                 text,
  device_type          text,
  vendor               text,
  mac                  macaddr,
  username             text,
  ssid                 text,
  vlan                 text,
  airwave_history      jsonb NOT NULL DEFAULT '[]'::jsonb,
  lookup_status        text CHECK (lookup_status IN ('queued', 'ok', 'not_found', 'failed')),
  lookup_requested_at  timestamptz,
  lookup_at            timestamptz,
  lookup_error         text,
  first_seen_at        timestamptz NOT NULL DEFAULT now(),
  last_seen_at         timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX airwave_client_lookup_queue ON airwave_client (lookup_requested_at) WHERE lookup_status = 'queued';

-- one row per (client, AP, radio) session; open sessions have disconnected_at NULL
CREATE TABLE airwave_association (
  id               bigserial PRIMARY KEY,
  client_id        bigint NOT NULL REFERENCES airwave_client (id) ON DELETE CASCADE,
  device_id        bigint NOT NULL REFERENCES airwave_device (id) ON DELETE CASCADE,
  radio_index      integer,
  ipv4             inet,
  ipv6             text,
  role             text,
  radio_mode       text,
  rssi             integer,
  signal           integer,
  snr              integer,
  bandwidth        numeric,
  assoc_stat       boolean,
  auth_stat        boolean,
  connected_at     timestamptz NOT NULL DEFAULT now(),
  last_seen_at     timestamptz NOT NULL DEFAULT now(),
  disconnected_at  timestamptz,
  payload          jsonb NOT NULL DEFAULT '{}'::jsonb
);
CREATE UNIQUE INDEX airwave_association_open ON airwave_association (client_id) WHERE disconnected_at IS NULL;
CREATE INDEX airwave_association_device ON airwave_association (device_id) WHERE disconnected_at IS NULL;
CREATE INDEX airwave_association_history ON airwave_association (client_id, connected_at DESC);
CREATE INDEX airwave_association_closed ON airwave_association (disconnected_at) WHERE disconnected_at IS NOT NULL;

-- replaced wholesale per AP on every detail poll
CREATE TABLE airwave_neighbor (
  device_id        bigint NOT NULL REFERENCES airwave_device (id) ON DELETE CASCADE,
  radio_index      integer NOT NULL,
  neighbor_id      bigint NOT NULL,
  name             text,
  radio_mac        macaddr,
  ssid             text,
  channel          integer,
  rssi             integer,
  signal           integer,
  snr              integer,
  security         text,
  neighbor_mode    text,
  neighbor_type    text,
  vendor           text,
  last_discovered  timestamptz,
  PRIMARY KEY (device_id, radio_index, neighbor_id)
);

INSERT INTO airwave_daemon (id) VALUES (1);
INSERT INTO airwave_schema (version) VALUES (1);
