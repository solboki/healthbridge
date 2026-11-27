"""Tiny HTTP front of the gateway. Standard library only.

Every request must carry "Authorization: Bearer <secret>". The server is
meant to be reachable from the Nextcloud container only: never publish its
port.
"""

from __future__ import annotations

import datetime as dt
import hmac
import json
import logging
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from importlib import metadata
from typing import Any

from . import __version__
from .service import GarminService, GatewayError

LOG = logging.getLogger("healthbridge_garmin")
MAX_BODY = 64 * 1024
MIN_SECRET_LENGTH = 32


def _library_version() -> str:
    try:
        return metadata.version("garminconnect")
    except metadata.PackageNotFoundError:
        return "missing"


def _text(body: dict[str, Any], key: str, limit: int) -> str:
    value = body.get(key)
    if not isinstance(value, str) or value == "" or len(value) > limit:
        raise GatewayError("bad_request", f"Missing or invalid field: {key}")
    return value


def _ranges(body: dict[str, Any]) -> list[tuple[dt.date, dt.date]]:
    raw = body.get("ranges")
    if not isinstance(raw, list) or not raw or len(raw) > 4:
        raise GatewayError("bad_request", "Missing or invalid field: ranges")
    ranges = []
    for item in raw:
        try:
            ranges.append((dt.date.fromisoformat(item["from"]), dt.date.fromisoformat(item["to"])))
        except (TypeError, KeyError, ValueError):
            raise GatewayError("bad_request", "A range needs from and to as YYYY-MM-DD") from None
    return ranges


def make_handler(service: GarminService, secret: str) -> type[BaseHTTPRequestHandler]:
    class Handler(BaseHTTPRequestHandler):
        server_version = "HealthBridgeGarmin/" + __version__
        sys_version = ""

        def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
            # Method, path and status only: never a body, never a header.
            LOG.info("%s %s", self.address_string(), format % args)

        def _send(self, status: int, payload: dict[str, Any]) -> None:
            data = json.dumps(payload).encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(data)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(data)

        def _authorized(self) -> bool:
            given = self.headers.get("Authorization", "")
            return hmac.compare_digest(given.encode("utf-8"), ("Bearer " + secret).encode("utf-8"))

        def do_GET(self) -> None:  # noqa: N802
            if not self._authorized():
                self._send(401, {"status": "error", "code": "unauthorized", "message": "Wrong gateway secret"})
            elif self.path == "/v1/health":
                self._send(200, {"status": "ok", "gateway": __version__, "library": _library_version()})
            else:
                self._send(404, {"status": "error", "code": "not_found", "message": "Unknown address"})

        def do_POST(self) -> None:  # noqa: N802
            if not self._authorized():
                self._send(401, {"status": "error", "code": "unauthorized", "message": "Wrong gateway secret"})
                return
            try:
                length = int(self.headers.get("Content-Length", "0"))
                if length <= 0 or length > MAX_BODY:
                    raise GatewayError("bad_request", "Body missing or too large")
                body = json.loads(self.rfile.read(length))
                if not isinstance(body, dict):
                    raise GatewayError("bad_request", "The body must be a JSON object")

                if self.path == "/v1/login":
                    result = service.login(_text(body, "email", 320), _text(body, "password", 1024))
                elif self.path == "/v1/login/code":
                    if not isinstance(body.get("state"), dict):
                        raise GatewayError("bad_request", "Missing or invalid field: state")
                    result = service.complete_login(body["state"], _text(body, "code", 16).strip())
                elif self.path == "/v1/fetch":
                    result = service.fetch(_text(body, "tokens", 32 * 1024), _ranges(body))
                else:
                    self._send(404, {"status": "error", "code": "not_found", "message": "Unknown address"})
                    return
                self._send(200, result)
            except GatewayError as error:
                # Expected failures are answered with 200: the caller reads
                # "status". Its HTTP client treats 4xx and 5xx as transport errors.
                payload: dict[str, Any] = {"status": "error", "code": error.code, "message": str(error)}
                if error.tokens:
                    payload["tokens"] = error.tokens
                self._send(200, payload)
            except json.JSONDecodeError:
                self._send(200, {"status": "error", "code": "bad_request", "message": "The body is not JSON"})
            except Exception as error:  # noqa: BLE001
                LOG.error("unexpected failure: %s", type(error).__name__)
                self._send(200, {"status": "error", "code": "unexpected", "message": f"Gateway failure ({type(error).__name__})"})

    return Handler


def main() -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", stream=sys.stdout)
    secret = os.environ.get("HB_GATEWAY_SECRET", "")
    if len(secret) < MIN_SECRET_LENGTH:
        LOG.error("HB_GATEWAY_SECRET is missing or shorter than %d characters", MIN_SECRET_LENGTH)
        return 2
    port = int(os.environ.get("HB_GATEWAY_PORT", "8765"))
    # In a container the port is only reachable from the Docker network it
    # is attached to, as long as it is not published with -p.
    bind = os.environ.get("HB_GATEWAY_BIND", "0.0.0.0")  # noqa: S104
    server = ThreadingHTTPServer((bind, port), make_handler(GarminService(), secret))
    LOG.info("Health Bridge Garmin gateway %s, garminconnect %s, port %d", __version__, _library_version(), port)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    return 0


if __name__ == "__main__":
    sys.exit(main())
