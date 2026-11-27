#!/usr/bin/env python3

import json
import os
import stat
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import awprobe


class ShapeTests(unittest.TestCase):
    def test_html_response_is_not_reported_as_invalid_xml(self) -> None:
        shape = awprobe.response_shape(
            "<!DOCTYPE html><html><body>AirWave</body></html>", "text/html"
        )

        self.assertEqual(shape["format"], "html")

    def test_xml_shape_preserves_structure_without_values(self) -> None:
        body = """<?xml version="1.0"?>
        <amp:amp_ap_list xmlns:amp="http://www.airwave.com">
          <ap id="123">
            <name>Site-AP-01</name>
            <ip_address>192.0.2.10</ip_address>
          </ap>
          <ap id="124"><name>Site-AP-02</name></ap>
        </amp:amp_ap_list>
        """

        shape = awprobe.response_shape(body, "application/xml")

        self.assertEqual(shape["format"], "xml")
        self.assertNotIn("Site-AP-01", json.dumps(shape))
        self.assertNotIn("192.0.2.10", json.dumps(shape))
        ap_shape = shape["shape"]["children"]["ap"]
        self.assertEqual(ap_shape["count"], 2)
        self.assertEqual(ap_shape["shapes"][0]["attributes"]["id"]["type"], "integer")

    def test_xml_application_error_is_visible(self) -> None:
        shape = awprobe.response_shape(
            "<amp:amp_ap_detail xmlns:amp='http://www.airwave.com'>"
            "<error>Access point was not found.</error>"
            "</amp:amp_ap_detail>",
            "text/xml",
        )

        self.assertEqual(shape["errors"], ["Access point was not found."])

    def test_json_shape_preserves_keys_without_values(self) -> None:
        body = json.dumps({"devices": [{"name": "secret-name", "count": 4}]})

        shape = awprobe.response_shape(body, "application/json")
        rendered = json.dumps(shape)

        self.assertNotIn("secret-name", rendered)
        self.assertIn("devices", rendered)
        self.assertIn("count", rendered)


class ConfigTests(unittest.TestCase):
    def test_loads_quoted_values(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / "credentials.env"
            path.write_text('AIRWAVE_URL="https://airwave.example/"\n', encoding="utf-8")
            if os.name != "nt":
                os.chmod(path, 0o600)

            self.assertEqual(
                awprobe.load_env_file(path)["AIRWAVE_URL"], "https://airwave.example/"
            )

    @unittest.skipIf(os.name == "nt", "POSIX permission model")
    def test_rejects_group_readable_credentials(self) -> None:
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / "credentials.env"
            path.write_text("AIRWAVE_PASSWORD=secret\n", encoding="utf-8")
            os.chmod(path, 0o640)

            with self.assertRaisesRegex(awprobe.ProbeError, "mode 0640"):
                awprobe.load_env_file(path)


class RequestSafetyTests(unittest.TestCase):
    def test_refuses_cross_origin_endpoint(self) -> None:
        probe = awprobe.AirWaveProbe(
            base_url="https://airwave.example/",
            username="probe",
            password="secret",
            timeout=1,
            ca_file=None,
            insecure=False,
        )

        with self.assertRaisesRegex(awprobe.ProbeError, "different origin"):
            probe.endpoint_url("https://attacker.example/ap_list.xml")

    def test_parses_repeated_parameters(self) -> None:
        self.assertEqual(
            awprobe.parse_params(["id=1", "id=2"]),
            [("id", "1"), ("id", "2")],
        )


if __name__ == "__main__":
    unittest.main()
