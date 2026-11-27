"""Tests of the gateway. No network: Garmin is replaced by a stand-in."""

from __future__ import annotations

import datetime as dt
import json
import threading
import unittest
import urllib.error
import urllib.request
from http.server import ThreadingHTTPServer
from typing import Any

from healthbridge_garmin import mapping
from healthbridge_garmin.server import make_handler
from healthbridge_garmin.service import GarminService, GatewayError

SECRET = "s" * 40


class GarminConnectAuthenticationError(Exception):
    pass


class GarminConnectTooManyRequestsError(Exception):
    pass


class FakeClient:
    def __init__(self) -> None:
        self.tokens = '{"di_token": "new"}'

    def dumps(self) -> str:
        return self.tokens


class FakeGarmin:
    """Behaves like garminconnect.Garmin for what the gateway uses."""

    needs_mfa = True
    login_error: Exception | None = None
    stats_error: dict[str, Exception] = {}
    instances: list["FakeGarmin"] = []

    def __init__(self, **kwargs: Any) -> None:
        self.kwargs = kwargs
        self.client = FakeClient()
        self.loaded: str | None = None
        self.calls: list[str] = []
        FakeGarmin.instances.append(self)

    def login(self, tokenstore: str | None = None) -> tuple[Any, Any]:
        if FakeGarmin.login_error is not None:
            raise FakeGarmin.login_error
        if tokenstore is not None:
            self.loaded = tokenstore
            return None, None
        if FakeGarmin.needs_mfa:
            return "needs_mfa", {"cookies": "abc", "login_params": {}}
        return None, None

    def resume_login(self, state: Any, code: str) -> tuple[Any, Any]:
        if code != "123456":
            raise GarminConnectAuthenticationError("bad code")
        if state["login_params"] != {}:  # an empty object must stay an object
            raise ValueError("login_params must map strings to strings")
        self.calls.append(f"resume:{state['cookies']}")
        return None, None

    def get_stats(self, day: str) -> dict[str, Any]:
        self.calls.append(f"stats:{day}")
        if day in FakeGarmin.stats_error:
            raise FakeGarmin.stats_error[day]
        return {"totalSteps": 8000, "totalKilocalories": 2100.0, "restingHeartRate": 52,
                "wellnessStartTimeLocal": f"{day}T00:00:00.0",
                "wellnessStartTimeGmt": (dt.datetime.fromisoformat(day) - dt.timedelta(hours=1)).isoformat() + ".0"}

    def get_sleep_data(self, day: str) -> dict[str, Any]:
        self.calls.append(f"sleep:{day}")
        return {"dailySleepDTO": {"sleepTimeSeconds": None}}

    def get_body_composition(self, start: str, end: str) -> dict[str, Any]:
        self.calls.append(f"weight:{start}:{end}")
        return {"dateWeightList": []}


def service() -> GarminService:
    FakeGarmin.needs_mfa = True
    FakeGarmin.login_error = None
    FakeGarmin.stats_error = {}
    FakeGarmin.instances = []
    return GarminService(factory=FakeGarmin, pause=0)


class MappingTest(unittest.TestCase):
    def test_day(self) -> None:
        day = dt.date(2026, 11, 26)
        points = mapping.day_points(day, {
            "totalSteps": 8123, "totalDistanceMeters": 5600.4567, "floorsAscended": 4.2,
            "activeKilocalories": 310.0, "totalKilocalories": 2210.0,
            "moderateIntensityMinutes": 20, "vigorousIntensityMinutes": 0,
            "minHeartRate": 47, "maxHeartRate": 0, "restingHeartRate": 52,
            "wellnessStartTimeLocal": "2026-11-26T00:00:00.0", "wellnessStartTimeGmt": "2026-11-25T23:00:00.0",
            "averageStressLevel": 31,
        })
        found = {p["type"]: p["value"] for p in points}
        self.assertEqual({
            "steps": 8123.0, "distance": 5600.457, "floors_climbed": 4.2, "active_calories": 310.0,
            "total_calories": 2210.0, "activity_moderate_duration": 1200.0, "activity_intense_duration": 0.0,
            "heart_rate_day_min": 47.0, "resting_heart_rate": 52.0,
        }, found)
        # Noon in a zone one hour ahead of GMT is 11:00 GMT.
        noon = int(dt.datetime(2026, 11, 26, 11, 0, tzinfo=dt.timezone.utc).timestamp())
        self.assertEqual({noon}, {p["measured_at"] for p in points})
        self.assertEqual({"day:2026-11-26"}, {p["external_id"] for p in points})

    def test_day_without_device_data_is_not_a_measure(self) -> None:
        self.assertEqual([], mapping.day_points(dt.date(2020, 1, 1), {"totalSteps": None, "totalKilocalories": 1700.0}))
        self.assertEqual([], mapping.day_points(dt.date(2020, 1, 1), None))
        self.assertEqual([], mapping.day_points(dt.date(2020, 1, 1), {"totalSteps": True, "totalDistanceMeters": float("nan")}))

    def test_sleep(self) -> None:
        points = mapping.sleep_points(dt.date(2026, 11, 27), {"dailySleepDTO": {
            "sleepTimeSeconds": 25200, "deepSleepSeconds": 6200, "lightSleepSeconds": 14000, "remSleepSeconds": 5000,
            "awakeSleepSeconds": 1800, "awakeCount": 2, "averageRespirationValue": 14.0,
            "sleepStartTimestampGMT": 1795640000000, "sleepEndTimestampGMT": 1795667000000,
            "sleepScores": {"overall": {"value": 82}},
        }})
        found = {p["type"]: p["value"] for p in points}
        self.assertEqual(25200.0, found["sleep_duration"])
        self.assertEqual(27000.0, found["sleep_time_in_bed"])
        self.assertEqual(82.0, found["sleep_score"])
        self.assertEqual(2.0, found["sleep_wakeups"])
        self.assertEqual({1795667000}, {p["measured_at"] for p in points})
        self.assertEqual([], mapping.sleep_points(dt.date(2026, 11, 27), {"dailySleepDTO": {"sleepTimeSeconds": None}}))
        self.assertEqual([], mapping.sleep_points(dt.date(2026, 11, 27), {}))

    def test_weight(self) -> None:
        points = mapping.weight_points({"dateWeightList": [
            {"samplePk": 99, "date": 1795600000000, "weight": 72400.0, "bodyFat": 18.5, "boneMass": None, "muscleMass": 0},
            {"samplePk": None, "date": 1795600000000, "weight": 70000.0},
            "junk",
        ]})
        self.assertEqual(
            [("weight:99", "weight", 72.4, 1795600000), ("weight:99", "fat_ratio", 18.5, 1795600000)],
            [(p["external_id"], p["type"], p["value"], p["measured_at"]) for p in points],
        )


class ServiceTest(unittest.TestCase):
    def test_login_in_two_steps(self) -> None:
        svc = service()
        first = svc.login("me@example.org", "pw")
        self.assertEqual({"status": "needs_code", "state": '{"cookies": "abc", "login_params": {}}'}, first)
        self.assertTrue(FakeGarmin.instances[0].kwargs["return_on_mfa"])

        second = svc.complete_login(first["state"], "123456")
        self.assertEqual({"status": "ok", "tokens": '{"di_token": "new"}'}, second)
        self.assertEqual(["resume:abc"], FakeGarmin.instances[1].calls)

    def test_login_without_code(self) -> None:
        svc = service()
        FakeGarmin.needs_mfa = False
        self.assertEqual("ok", svc.login("me@example.org", "pw")["status"])

    def test_errors_never_quote_secrets(self) -> None:
        svc = service()
        FakeGarmin.login_error = GarminConnectAuthenticationError("refused for me@example.org / hunter2")
        with self.assertRaises(GatewayError) as caught:
            svc.login("me@example.org", "hunter2")
        self.assertEqual("auth_failed", caught.exception.code)
        self.assertNotIn("hunter2", str(caught.exception))
        self.assertNotIn("example.org", str(caught.exception))

        with self.assertRaises(GatewayError) as caught:
            service().complete_login('{"cookies": "abc", "login_params": {}}', "000000")
        self.assertEqual("auth_failed", caught.exception.code)
        for broken in ("not json", "[]", '"text"'):
            with self.assertRaises(GatewayError) as caught:
                service().complete_login(broken, "123456")
            self.assertEqual("bad_request", caught.exception.code)

    def test_fetch(self) -> None:
        svc = service()
        result = svc.fetch('{"di_token": "old"}', [
            (dt.date(2026, 11, 25), dt.date(2026, 11, 26)),
            (dt.date(2026, 11, 1), dt.date(2026, 11, 1)),
        ])
        garmin = FakeGarmin.instances[0]
        self.assertEqual('{"di_token": "old"}', garmin.loaded)
        self.assertEqual('{"di_token": "new"}', result["tokens"])  # the renewed session goes back
        self.assertEqual([], result["failed_days"])
        self.assertEqual(9, len(result["points"]))
        self.assertEqual({"day:2026-11-01", "day:2026-11-25", "day:2026-11-26"}, {p["external_id"] for p in result["points"]})
        self.assertIn("weight:2026-11-25:2026-11-26", garmin.calls)
        self.assertEqual(3, len([c for c in garmin.calls if c.startswith("sleep:")]))

    def test_fetch_keeps_going_after_one_bad_day(self) -> None:
        svc = service()
        FakeGarmin.stats_error = {"2026-11-25": RuntimeError("boom")}
        result = svc.fetch("{}", [(dt.date(2026, 11, 25), dt.date(2026, 11, 26))])
        self.assertEqual(["2026-11-25"], result["failed_days"])
        self.assertEqual({"day:2026-11-26"}, {p["external_id"] for p in result["points"]})

    def test_fetch_stops_on_rate_limit_and_hands_tokens_back(self) -> None:
        svc = service()
        FakeGarmin.stats_error = {"2026-11-25": GarminConnectTooManyRequestsError()}
        with self.assertRaises(GatewayError) as caught:
            svc.fetch("{}", [(dt.date(2026, 11, 25), dt.date(2026, 11, 26))])
        self.assertEqual("rate_limited", caught.exception.code)
        self.assertEqual('{"di_token": "new"}', caught.exception.tokens)
        self.assertEqual(["stats:2026-11-25"], FakeGarmin.instances[0].calls)

    def test_refused_session(self) -> None:
        svc = service()
        FakeGarmin.login_error = GarminConnectAuthenticationError()
        with self.assertRaises(GatewayError) as caught:
            svc.fetch("{}", [(dt.date(2026, 11, 25), dt.date(2026, 11, 25))])
        self.assertEqual("auth_revoked", caught.exception.code)

    def test_too_many_days(self) -> None:
        with self.assertRaises(GatewayError) as caught:
            service().fetch("{}", [(dt.date(2026, 1, 1), dt.date(2026, 3, 1))])
        self.assertEqual("bad_request", caught.exception.code)
        self.assertEqual([], FakeGarmin.instances)


class ServerTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(service(), SECRET))
        cls.base = f"http://127.0.0.1:{cls.server.server_address[1]}"
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls) -> None:
        cls.server.shutdown()
        cls.server.server_close()

    def call(self, path: str, body: Any = None, secret: str = SECRET) -> tuple[int, dict[str, Any]]:
        data = None if body is None else json.dumps(body).encode()
        request = urllib.request.Request(self.base + path, data=data, headers={"Authorization": "Bearer " + secret})
        try:
            with urllib.request.urlopen(request, timeout=5) as response:  # noqa: S310
                return response.status, json.loads(response.read())
        except urllib.error.HTTPError as error:
            return error.code, json.loads(error.read())

    def test_secret_is_required(self) -> None:
        self.assertEqual(401, self.call("/v1/health", secret="wrong")[0])
        self.assertEqual(401, self.call("/v1/login", {"email": "a", "password": "b"}, secret="")[0])

    def test_health(self) -> None:
        status, body = self.call("/v1/health")
        self.assertEqual((200, "ok"), (status, body["status"]))

    def test_login_and_fetch_over_http(self) -> None:
        service()  # reset the stand-in
        status, body = self.call("/v1/login", {"email": "me@example.org", "password": "pw"})
        self.assertEqual((200, "needs_code"), (status, body["status"]))
        status, body = self.call("/v1/login/code", {"state": body["state"], "code": " 123456 "})
        self.assertEqual((200, "ok"), (status, body["status"]))
        status, body = self.call("/v1/fetch", {"tokens": body["tokens"], "ranges": [{"from": "2026-11-26", "to": "2026-11-26"}]})
        self.assertEqual((200, "ok"), (status, body["status"]))
        self.assertEqual(3, len(body["points"]))

    def test_bad_requests(self) -> None:
        self.assertEqual("bad_request", self.call("/v1/login", {"email": "", "password": "x"})[1]["code"])
        self.assertEqual("bad_request", self.call("/v1/fetch", {"tokens": "{}", "ranges": [{"from": "nope", "to": "x"}]})[1]["code"])
        self.assertEqual("bad_request", self.call("/v1/fetch", {"tokens": "{}", "ranges": []})[1]["code"])
        self.assertEqual(404, self.call("/v1/unknown", {"a": 1})[0])


if __name__ == "__main__":
    unittest.main()
