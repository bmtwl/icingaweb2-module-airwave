#!/usr/bin/env python3
"""Read-only Aruba AirWave API discovery probe."""

from __future__ import annotations

import argparse
import http.cookiejar
import json
import os
import re
import ssl
import stat
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from pathlib import Path
from typing import Any


class ProbeError(Exception):
    """An expected probe or configuration failure."""


class HttpFailure(ProbeError):
    def __init__(
        self,
        *,
        method: str,
        url: str,
        status: int | None,
        body: str,
        reason: str,
        elapsed_ms: int,
    ) -> None:
        super().__init__(reason)
        self.method = method
        self.url = url
        self.status = status
        self.body = body
        self.reason = reason
        self.elapsed_ms = elapsed_ms


ENDPOINTS: dict[str, tuple[str, tuple[str, ...]]] = {
    "amp-stats": ("amp_stats.xml", ()),
    "folders": ("folder_list.xml", ("id",)),
    "aps": ("ap_list.xml", ("id",)),
    "ap-detail": ("ap_detail.xml", ("id",)),
    "ap-search": ("ap_search.xml", ("query",)),
    "client-detail": ("client_detail.xml", ("mac",)),
    "client-search": ("client_search.xml", ("query",)),
    "client-location": ("visualrf/location.xml", ("mac",)),
    "rogue-detail": ("rogue_detail.xml", ("id",)),
    "report": ("latest_report.xml", ("id",)),
}

DISCOVERY_COMMANDS = ("amp-stats", "folders", "aps")
VALUE_TYPES = {
    "mac": re.compile(r"^[0-9a-f]{2}(?::[0-9a-f]{2}){5}$", re.IGNORECASE),
    "ipv4": re.compile(
        r"^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}"
        r"(?:25[0-5]|2[0-4]\d|1?\d?\d)$"
    ),
    "integer": re.compile(r"^-?\d+$"),
    "decimal": re.compile(r"^-?(?:\d+\.\d+|\d*\.\d+)$"),
    "boolean": re.compile(r"^(?:true|false|yes|no|enabled|disabled)$", re.IGNORECASE),
    "timestamp": re.compile(
        r"^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?"
        r"(?:Z|[+-]\d{2}:?\d{2})?)?$"
    ),
}


def utc_now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def strip_optional_quotes(value: str) -> str:
    value = value.strip()
    if len(value) >= 2 and value[0] == value[-1] and value[0] in ("'", '"'):
        return value[1:-1]
    return value


def load_env_file(path: Path) -> dict[str, str]:
    if not path.is_file():
        raise ProbeError(f"credentials file does not exist: {path}")

    if os.name != "nt":
        mode = stat.S_IMODE(path.stat().st_mode)
        if mode & 0o077:
            raise ProbeError(
                f"credentials file {path} is accessible by group/other users "
                f"(mode {mode:03o}); use mode 0600"
            )

    values: dict[str, str] = {}
    for number, original in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        line = original.strip()
        if not line or line.startswith("#"):
            continue
        if "=" not in line:
            raise ProbeError(f"invalid credentials line {number} in {path}: expected KEY=VALUE")
        key, value = line.split("=", 1)
        key = key.strip()
        if not re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", key):
            raise ProbeError(f"invalid credentials key on line {number} in {path}")
        values[key] = strip_optional_quotes(value)
    return values


def first_value(*values: str | None) -> str | None:
    for value in values:
        if value is not None and value != "":
            return value
    return None


def local_name(name: str) -> str:
    return name.rsplit("}", 1)[-1]


def value_shape(value: Any) -> dict[str, Any]:
    if value is None:
        return {"type": "null"}
    if isinstance(value, bool):
        return {"type": "boolean"}
    if isinstance(value, int):
        return {"type": "integer"}
    if isinstance(value, float):
        return {"type": "decimal"}
    if isinstance(value, str):
        for kind, pattern in VALUE_TYPES.items():
            if pattern.fullmatch(value.strip()):
                return {"type": kind, "length": len(value)}
        return {"type": "string", "length": len(value)}
    return {"type": type(value).__name__}


def xml_shape(element: ET.Element) -> dict[str, Any]:
    children: dict[str, list[ET.Element]] = {}
    for child in list(element):
        children.setdefault(local_name(child.tag), []).append(child)

    result: dict[str, Any] = {"element": local_name(element.tag)}
    if element.attrib:
        result["attributes"] = {
            local_name(key): value_shape(value) for key, value in sorted(element.attrib.items())
        }
    text = (element.text or "").strip()
    if text:
        result["text"] = value_shape(text)
    if children:
        result["children"] = {
            key: {
                "count": len(nodes),
                "shapes": [xml_shape(shape_node) for shape_node in nodes[:3]],
            }
            for key, nodes in sorted(children.items())
        }
    return result


def json_shape(value: Any) -> Any:
    if isinstance(value, dict):
        return {str(key): json_shape(child) for key, child in sorted(value.items())}
    if isinstance(value, list):
        return {
            "type": "array",
            "count": len(value),
            "shapes": [json_shape(child) for child in value[:3]],
        }
    return value_shape(value)


def response_shape(body: str, content_type: str) -> dict[str, Any]:
    stripped = body.lstrip()
    normalized_content_type = content_type.lower().split(";", 1)[0].strip()
    if normalized_content_type == "text/html" or re.match(
        r"(?is)^(?:<!doctype\s+html|<html\b)", stripped
    ):
        return {
            "format": "html",
            "bytes": len(body.encode("utf-8", errors="replace")),
        }
    if normalized_content_type == "application/json" or stripped.startswith(("{", "[")):
        try:
            return {"format": "json", "shape": json_shape(json.loads(stripped))}
        except json.JSONDecodeError:
            pass
    if stripped.startswith("<"):
        try:
            root = ET.fromstring(stripped)
            result: dict[str, Any] = {"format": "xml", "shape": xml_shape(root)}
            errors = [
                (node.text or "").strip()
                for node in root.iter()
                if local_name(node.tag).lower() == "error" and (node.text or "").strip()
            ]
            if errors:
                result["errors"] = errors
            return result
        except ET.ParseError as exc:
            return {
                "format": "invalid-xml",
                "bytes": len(body.encode("utf-8", errors="replace")),
                "error": str(exc),
            }
    return {
        "format": "text",
        "bytes": len(body.encode("utf-8", errors="replace")),
        "preview_type": "html" if "<html" in stripped[:1000].lower() else "text",
    }


def parse_params(items: list[str]) -> list[tuple[str, str]]:
    result: list[tuple[str, str]] = []
    for item in items:
        if "=" not in item:
            raise ProbeError(f"invalid --param {item!r}; expected KEY=VALUE")
        key, value = item.split("=", 1)
        if not key:
            raise ProbeError(f"invalid --param {item!r}; key cannot be empty")
        result.append((key, value))
    return result


def safe_filename(value: str) -> str:
    return re.sub(r"[^A-Za-z0-9_.-]+", "-", value).strip("-") or "response"


class AirWaveProbe:
    def __init__(
        self,
        *,
        base_url: str,
        username: str,
        password: str,
        timeout: float,
        ca_file: str | None,
        insecure: bool,
        secrets: tuple[str, ...] = (),
    ) -> None:
        parsed = urllib.parse.urlsplit(base_url)
        if parsed.scheme not in ("http", "https") or not parsed.netloc:
            raise ProbeError("AirWave URL must include http:// or https:// and a host")
        self.base_url = base_url.rstrip("/") + "/"
        self.username = username
        self.password = password
        self.timeout = timeout
        self.insecure = insecure
        self.secrets = tuple(value for value in (password, *secrets) if value)
        self.cookies = http.cookiejar.CookieJar()

        if insecure:
            context = ssl._create_unverified_context()  # noqa: SLF001
        else:
            try:
                context = ssl.create_default_context(cafile=ca_file)
            except (OSError, ssl.SSLError) as exc:
                raise ProbeError(f"unable to load TLS trust configuration: {exc}") from exc

        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookies),
            urllib.request.HTTPSHandler(context=context),
        )
        self.opener.addheaders = [("User-Agent", "icingaweb2-airwave-probe/1")]

    def sanitize(self, text: str) -> str:
        for secret in self.secrets:
            text = text.replace(secret, "[REDACTED]")
        return text

    def endpoint_url(self, path: str) -> str:
        base = urllib.parse.urlsplit(self.base_url)
        target = urllib.parse.urlsplit(urllib.parse.urljoin(self.base_url, path))
        if target.scheme != base.scheme or target.netloc != base.netloc:
            raise ProbeError("refusing to send credentials to a different origin")
        return urllib.parse.urlunsplit(target)

    def request(
        self,
        method: str,
        path: str,
        *,
        params: list[tuple[str, str]] | None = None,
        form: dict[str, str] | None = None,
    ) -> tuple[dict[str, Any], str]:
        url = self.endpoint_url(path)
        if params:
            url += ("&" if "?" in url else "?") + urllib.parse.urlencode(params)

        data = None
        headers: dict[str, str] = {}
        if form is not None:
            data = urllib.parse.urlencode(form).encode("utf-8")
            headers["Content-Type"] = "application/x-www-form-urlencoded"

        request = urllib.request.Request(url, data=data, headers=headers, method=method)
        started = time.monotonic()
        try:
            with self.opener.open(request, timeout=self.timeout) as response:
                body_bytes = response.read()
                metadata = {
                    "timestamp": utc_now(),
                    "method": method,
                    "url": self.sanitize(response.geturl()),
                    "status": response.getcode(),
                    "elapsed_ms": int((time.monotonic() - started) * 1000),
                    "bytes": len(body_bytes),
                    "content_type": response.headers.get_content_type(),
                }
                body = body_bytes.decode(
                    response.headers.get_content_charset() or "utf-8", errors="replace"
                )
                metadata["cookie_names"] = sorted(cookie.name for cookie in self.cookies)
                return metadata, self.sanitize(body)
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", errors="replace")
            raise HttpFailure(
                method=method,
                url=self.sanitize(exc.geturl()),
                status=exc.code,
                body=self.sanitize(body),
                reason=exc.reason if isinstance(exc.reason, str) else str(exc.reason),
                elapsed_ms=int((time.monotonic() - started) * 1000),
            ) from exc
        except urllib.error.URLError as exc:
            raise HttpFailure(
                method=method,
                url=self.sanitize(url),
                status=None,
                body="",
                reason=str(exc.reason),
                elapsed_ms=int((time.monotonic() - started) * 1000),
            ) from exc
        except TimeoutError as exc:
            raise HttpFailure(
                method=method,
                url=self.sanitize(url),
                status=None,
                body="",
                reason=f"timed out after {self.timeout:g}s",
                elapsed_ms=int((time.monotonic() - started) * 1000),
            ) from exc

    def login(self) -> tuple[dict[str, Any], str]:
        metadata, body = self.request(
            "POST",
            "LOGIN",
            form={
                "credential_0": self.username,
                "credential_1": self.password,
                "login": "Log In",
                "destination": "/",
                "next_action": "",
            },
        )
        if metadata["status"] < 200 or metadata["status"] >= 400:
            raise ProbeError(f"AirWave login returned HTTP {metadata['status']}")
        return metadata, body

    def logout(self) -> None:
        self.cookies.clear()


def write_saved_response(
    directory: Path, label: str, metadata: dict[str, Any], body: str
) -> dict[str, str]:
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    if os.name != "nt":
        os.chmod(directory, 0o700)
    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    base = directory / f"{stamp}-{safe_filename(label)}"
    body_path = Path(str(base) + ".body")
    metadata_path = Path(str(base) + ".json")
    for path, content in (
        (body_path, body),
        (metadata_path, json.dumps(metadata, indent=2, sort_keys=True) + "\n"),
    ):
        descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8") as handle:
            handle.write(content)
    return {"body": str(body_path), "metadata": str(metadata_path)}


def output_result(
    *,
    command: str,
    metadata: dict[str, Any],
    body: str,
    raw: bool,
    save_raw: Path | None,
) -> None:
    result: dict[str, Any] = {
        "command": command,
        **metadata,
    }
    if raw:
        result["body"] = body
    else:
        result["response"] = response_shape(body, metadata.get("content_type", ""))
    if save_raw is not None:
        result["saved"] = write_saved_response(save_raw, command, metadata, body)
    print(json.dumps(result, indent=2, sort_keys=True))


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description="Read-only Aruba AirWave XML API discovery probe."
    )
    parser.add_argument(
        "--config",
        type=Path,
        help="mode-0600 KEY=VALUE file containing AIRWAVE_URL, AIRWAVE_USERNAME, "
        "and AIRWAVE_PASSWORD",
    )
    parser.add_argument("--url", help="AirWave base URL; overrides AIRWAVE_URL")
    parser.add_argument("--username", help="AirWave username; overrides AIRWAVE_USERNAME")
    parser.add_argument("--ca-file", help="PEM CA bundle; overrides AIRWAVE_CA_FILE")
    tls_group = parser.add_mutually_exclusive_group()
    tls_group.add_argument(
        "--verify",
        action="store_true",
        help="verify TLS using the system trust store (default)",
    )
    tls_group.add_argument(
        "--insecure",
        action="store_true",
        help="disable TLS verification explicitly (not recommended)",
    )
    parser.add_argument(
        "--timeout",
        type=float,
        default=15.0,
        help="request timeout in seconds (default: 15)",
    )
    parser.add_argument(
        "--raw",
        action="store_true",
        help="print raw response values; shape output is the default",
    )
    parser.add_argument(
        "--save-raw",
        type=Path,
        metavar="DIRECTORY",
        help="also save raw responses with mode 0600 in this directory",
    )

    subcommands = parser.add_subparsers(dest="command", required=True)
    subcommands.add_parser("login", help="test login and display session metadata")
    subcommands.add_parser("discover", help=f"probe: {', '.join(DISCOVERY_COMMANDS)}")

    for name, (_path, parameter_names) in ENDPOINTS.items():
        command = subcommands.add_parser(name, help=f"query the AirWave {name} endpoint")
        for parameter_name in parameter_names:
            flags = {
                "action": "append",
                "dest": parameter_name,
                "required": name
                in (
                    "ap-detail",
                    "ap-search",
                    "client-detail",
                    "client-search",
                    "client-location",
                    "rogue-detail",
                    "report",
                ),
                "help": f"AirWave {parameter_name!r} parameter; repeat for multiple IDs",
            }
            command.add_argument(f"--{parameter_name}", **flags)

    generic = subcommands.add_parser("get", help="perform a read-only GET against a relative path")
    generic.add_argument("path", help="relative endpoint path, for example ap_list.xml")
    generic.add_argument(
        "--param",
        action="append",
        default=[],
        help="query parameter as KEY=VALUE; repeat as needed",
    )
    return parser


def resolve_settings(args: argparse.Namespace) -> dict[str, str]:
    file_values = load_env_file(args.config) if args.config else {}
    environment = os.environ

    values = {
        "url": first_value(args.url, environment.get("AIRWAVE_URL"), file_values.get("AIRWAVE_URL")),
        "username": first_value(
            args.username,
            environment.get("AIRWAVE_USERNAME"),
            file_values.get("AIRWAVE_USERNAME"),
        ),
        "password": first_value(
            environment.get("AIRWAVE_PASSWORD"), file_values.get("AIRWAVE_PASSWORD")
        ),
        "ca_file": first_value(
            args.ca_file,
            environment.get("AIRWAVE_CA_FILE"),
            file_values.get("AIRWAVE_CA_FILE"),
        ),
    }
    missing = [key.upper() for key in ("url", "username", "password") if not values[key]]
    if missing:
        raise ProbeError(
            "missing required setting(s): "
            + ", ".join(f"AIRWAVE_{item}" for item in missing)
            + "; use environment variables or --config"
        )
    return {key: str(value) for key, value in values.items() if value is not None}


def endpoint_request(
    probe: AirWaveProbe, command: str, args: argparse.Namespace
) -> tuple[str, list[tuple[str, str]]]:
    path, parameter_names = ENDPOINTS[command]
    params: list[tuple[str, str]] = []
    for parameter_name in parameter_names:
        for value in getattr(args, parameter_name, None) or []:
            params.append((parameter_name, value))
    return path, params


def print_http_failure(failure: HttpFailure, probe: AirWaveProbe) -> None:
    payload: dict[str, Any] = {
        "error": "http",
        "method": failure.method,
        "url": failure.url,
        "status": failure.status,
        "elapsed_ms": failure.elapsed_ms,
        "reason": probe.sanitize(failure.reason),
    }
    if failure.body:
        payload["body_bytes"] = len(failure.body.encode("utf-8", errors="replace"))
        try:
            payload["body_shape"] = response_shape(failure.body, "")
        except ET.ParseError:
            payload["body"] = failure.body
        payload["body"] = failure.body
    print(json.dumps(payload, indent=2, sort_keys=True), file=sys.stderr)


def run() -> int:
    parser = build_parser()
    args = parser.parse_args()
    if args.timeout <= 0:
        parser.error("--timeout must be greater than zero")
    settings = resolve_settings(args)
    if args.insecure and settings.get("ca_file"):
        parser.error("--insecure cannot be combined with a CA file")
    if args.insecure:
        print(
            "WARNING: TLS certificate verification is disabled for this probe run.",
            file=sys.stderr,
        )

    probe = AirWaveProbe(
        base_url=settings["url"],
        username=settings["username"],
        password=settings["password"],
        timeout=args.timeout,
        ca_file=settings.get("ca_file"),
        insecure=args.insecure,
        secrets=(settings["username"],),
    )

    try:
        login_metadata, login_body = probe.login()
        if args.command == "login":
            output_result(
                command="login",
                metadata=login_metadata,
                body=login_body,
                raw=args.raw,
                save_raw=args.save_raw,
            )
            return 0

        commands = DISCOVERY_COMMANDS if args.command == "discover" else (args.command,)
        any_failure = False
        for command in commands:
            if command == "get":
                path = args.path
                params = parse_params(args.param)
            else:
                path, params = endpoint_request(probe, command, args)
            try:
                metadata, body = probe.request("GET", path, params=params)
                output_result(
                    command=command,
                    metadata=metadata,
                    body=body,
                    raw=args.raw,
                    save_raw=args.save_raw,
                )
            except HttpFailure as failure:
                any_failure = True
                print_http_failure(failure, probe)
        return 1 if any_failure else 0
    except HttpFailure as failure:
        print_http_failure(failure, probe)
        return 1
    except ProbeError as exc:
        print(json.dumps({"error": str(exc)}, indent=2), file=sys.stderr)
        return 2
    finally:
        probe.logout()


if __name__ == "__main__":
    raise SystemExit(run())
