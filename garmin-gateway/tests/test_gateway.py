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

    def get_max_metrics_range(self, start: str, end: str) -> list[dict[str, Any]]:
        self.calls.append(f"fitness:{start}:{end}")
        return [{"generic": {"calendarDate": start, "vo2MaxPreciseValue": 47.3, "vo2MaxValue": 47.0, "fitnessAge": 38}}]

    def get_training_readiness_range(self, start: str, end: str) -> list[dict[str, Any]]:
        raise RuntimeError("this watch has no training readiness")

    def get_blood_pressure(self, start: str, end: str) -> dict[str, Any]:
        return {"measurementSummaries": []}

    def get_daily_hydration_stats(self, start: str, end: str) -> list[dict[str, Any]]:
        return []

    def get_activities_by_date(self, start: str, end: str) -> list[dict[str, Any]]:
        if start != "2026-11-01":
            return []
        return [{"activityId": 987, "startTimeGMT": "2026-11-01 17:02:11", "duration": 2710.4,
                 "activityName": "Tour du lac", "activityType": {"typeKey": "trail_running", "typeId": 6}}]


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
            "heart_rate_day_min": 47.0, "resting_heart_rate": 52.0, "stress_avg": 31.0,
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

    def test_day_wellness(self) -> None:
        points = {p["type"]: p["value"] for p in mapping.day_points(dt.date(2026, 11, 26), {
            "totalSteps": 100, "averageStressLevel": 31, "maxStressLevel": 88, "restStressDuration": 30000,
            "lowStressDuration": 12000, "mediumStressDuration": 0, "highStressDuration": 600,
            "bodyBatteryHighestValue": 92, "bodyBatteryLowestValue": 18, "bodyBatteryChargedValue": 60,
            "bodyBatteryDrainedValue": 74, "averageSpo2": 95.0, "lowestSpo2": 0, "avgWakingRespirationValue": 14.0,
            "sedentarySeconds": 40000, "activeSeconds": 3000, "highlyActiveSeconds": 0, "floorsDescended": 7.5,
            "bmrKilocalories": 1700.0,
        })}
        self.assertEqual(31, points["stress_avg"])
        self.assertEqual(88, points["stress_max"])
        self.assertEqual(0, points["stress_medium_duration"])  # zero minutes is a value
        self.assertEqual(92, points["body_battery_high"])
        self.assertEqual(74, points["body_battery_drained"])
        self.assertEqual(95.0, points["spo2_day_avg"])
        self.assertNotIn("spo2_day_min", points)  # zero means "not measured"
        self.assertEqual(14.0, points["respiratory_rate_day_avg"])
        self.assertEqual(40000, points["sedentary_duration"])
        self.assertEqual(7.5, points["floors_descended"])
        self.assertEqual(1700.0, points["resting_calories"])
        # Garmin writes -1 or -2 when it could not compute the stress.
        absent = mapping.day_points(dt.date(2026, 11, 26), {"totalSteps": 100, "averageStressLevel": -1})
        self.assertEqual(["steps"], [p["type"] for p in absent])

    def test_sleep_wellness(self) -> None:
        night = {"sleepTimeSeconds": 25000, "sleepStartTimestampGMT": 1795730400000, "sleepEndTimestampGMT": 1795757400000,
                 "averageSpO2Value": 94.0, "lowestSpO2Value": 88, "avgSleepStress": 17.5, "napTimeSeconds": 0,
                 "lowestRespirationValue": 11.0, "highestRespirationValue": 19.0, "avgSleepHRV": 40.0}
        points = {p["type"]: p["value"] for p in mapping.sleep_points(dt.date(2026, 11, 26), {
            "dailySleepDTO": night, "avgOvernightHrv": 52.0, "bodyBatteryChange": 61,
        })}
        self.assertEqual(52.0, points["heart_rate_variability_sleep"])  # the value next to the night wins
        self.assertEqual(61, points["body_battery_sleep_gain"])
        self.assertEqual(94.0, points["spo2_sleep_avg"])
        self.assertEqual(88, points["spo2_sleep_min"])
        self.assertEqual(17.5, points["stress_sleep_avg"])
        self.assertEqual(19.0, points["respiratory_rate_sleep_max"])
        self.assertNotIn("nap_duration", points)
        fallback = {p["type"]: p["value"] for p in mapping.sleep_points(dt.date(2026, 11, 26), {
            "dailySleepDTO": dict(night, avgSpO2=93.0, averageSpO2Value=None), "bodyBatteryChange": -4,
        })}
        self.assertEqual(40.0, fallback["heart_rate_variability_sleep"])
        self.assertEqual(93.0, fallback["spo2_sleep_avg"])
        self.assertNotIn("body_battery_sleep_gain", fallback)

    def test_fitness_and_readiness(self) -> None:
        noon = int(dt.datetime(2026, 11, 26, 12, tzinfo=dt.timezone.utc).timestamp())
        self.assertEqual([
            {"external_id": "fitness:2026-11-26", "type": "vo2_max", "value": 47.3, "measured_at": noon},
            {"external_id": "fitness:2026-11-26", "type": "fitness_age", "value": 38, "measured_at": noon},
        ], mapping.fitness_points([
            {"generic": {"calendarDate": "2026-11-26", "vo2MaxPreciseValue": 47.3, "vo2MaxValue": 47.0, "fitnessAge": 38}},
            {"generic": None, "cycling": {"calendarDate": "2026-11-26", "vo2MaxValue": 50.0}},
            "junk",
        ]))
        self.assertEqual([], mapping.fitness_points(None))
        self.assertEqual([], mapping.fitness_points({"message": "not found"}))
        self.assertEqual([
            {"external_id": "readiness:2026-11-26", "type": "training_readiness", "value": 71, "measured_at": noon},
        ], mapping.readiness_points([
            {"calendarDate": "2026-11-26", "timestamp": "2026-11-26T06:10:00.0", "score": 64},
            {"calendarDate": "2026-11-26", "timestamp": "2026-11-26T15:40:00.0", "score": 71},
            {"calendarDate": "2026-11-26", "timestamp": "2026-11-26T09:00:00.0", "score": None},
        ]))

    def test_pressure_hydration_and_workouts(self) -> None:
        taken = int(dt.datetime(2026, 11, 26, 7, 30, tzinfo=dt.timezone.utc).timestamp())
        pressure = mapping.pressure_points({"measurementSummaries": [{"measurements": [
            {"version": 12345, "systolic": 124, "diastolic": 79, "pulse": 61, "measurementTimestampGMT": "2026-11-26T07:30:00.0"},
            {"systolic": 130, "diastolic": 85},
        ]}]})
        self.assertEqual([("bp_systolic", 124), ("bp_diastolic", 79), ("heart_rate", 61)], [(p["type"], p["value"]) for p in pressure])
        self.assertEqual({"pressure:12345"}, {p["external_id"] for p in pressure})
        self.assertEqual({taken}, {p["measured_at"] for p in pressure})

        water = mapping.hydration_points([{"calendarDate": "2026-11-26", "values": {"valueInML": 1750.0}}, {"calendarDate": "2026-11-25", "valueInML": 0}])
        self.assertEqual([("water:2026-11-26", "water_intake", 1750.0)], [(p["external_id"], p["type"], p["value"]) for p in water])

        start = int(dt.datetime(2026, 11, 26, 17, 2, 11, tzinfo=dt.timezone.utc).timestamp())
        workout = mapping.workout_points([
            {"activityId": 987, "startTimeGMT": "2026-11-26 17:02:11", "duration": 2710.4, "distance": 8012.0, "calories": 540,
             "elevationGain": None, "averageHR": 148, "maxHR": 171, "activityTrainingLoad": 96.2, "activityName": "never kept"},
            {"activityId": None, "startTimeGMT": "2026-11-26 18:00:00", "duration": 60},
        ])
        self.assertEqual({"workout:987"}, {p["external_id"] for p in workout})
        self.assertEqual({start}, {p["measured_at"] for p in workout})
        self.assertEqual(
            {"workout_duration": 2710.4, "workout_distance": 8012.0, "workout_calories": 540,
             "workout_heart_rate_avg": 148, "workout_heart_rate_max": 171, "workout_training_load": 96.2},
            {p["type"]: p["value"] for p in workout},
        )

    def test_fitness_age_alone(self) -> None:
        noon = int(dt.datetime(2026, 11, 26, 12, tzinfo=dt.timezone.utc).timestamp())
        expected = [{"external_id": "fitness:2026-11-26", "type": "fitness_age", "value": 38.4, "measured_at": noon}]
        self.assertEqual(expected, mapping.fitness_age_points([{"calendarDate": "2026-11-26", "values": {"fitnessAge": 38.4}}]))
        self.assertEqual(expected, mapping.fitness_age_points([{"calendarDate": "2026-11-26", "fitnessAge": 38.4}, {"calendarDate": "2026-11-25"}]))
        self.assertEqual([], mapping.fitness_age_points({"error": "none"}))

    def test_shape_never_holds_values(self) -> None:
        described = mapping.shape([{"calendarDate": "2026-11-26", "values": {"fitnessAge": 38.4, "tags": ["secret"]}}])
        self.assertEqual("[{calendarDate, values: {fitnessAge, tags: [str]}}]", described)
        for leaked in ("2026", "38", "secret"):
            self.assertNotIn(leaked, described)
        self.assertEqual("{a: {b: {c: {...}}}}", mapping.shape({"a": {"b": {"c": {"d": 1}}}}))

    def test_workout_infos(self) -> None:
        start = int(dt.datetime(2026, 11, 26, 17, 2, 11, tzinfo=dt.timezone.utc).timestamp())
        self.assertEqual([
            {"external_id": "workout:987", "sport": "trail_running", "name": "Tour du lac", "started_at": start},
            {"external_id": "workout:988", "sport": "other", "name": None, "started_at": start},
        ], mapping.workout_infos([
            {"activityId": 987, "startTimeGMT": "2026-11-26 17:02:11", "activityName": "Tour du lac", "activityType": {"typeKey": "trail_running"}},
            {"activityId": 988, "startTimeGMT": "2026-11-26 17:02:11", "activityName": 12, "activityType": None},
            {"activityId": None, "startTimeGMT": "2026-11-26 17:02:11"},
        ]))
        self.assertEqual(200, len(mapping.workout_infos([{"activityId": 1, "startTimeGMT": "2026-11-26 17:02:11", "activityName": "x" * 500}])[0]["name"]))

    def test_field_names_never_hold_values(self) -> None:
        self.assertEqual(["a", "b"], mapping.field_names({"b": 72.4, "a": "secret"}))
        self.assertEqual([], mapping.field_names([1, 2]))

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
        # Three values per day, and VO2 max with fitness age once per range.
        self.assertEqual(9 + 4 + 1, len(result["points"]))
        self.assertEqual(
            {"day:2026-11-01", "day:2026-11-25", "day:2026-11-26", "fitness:2026-11-01", "fitness:2026-11-25", "workout:987"},
            {p["external_id"] for p in result["points"]},
        )
        # The workout comes with its sport and its name, under the id of its figures.
        self.assertEqual(
            [{"external_id": "workout:987", "sport": "trail_running", "name": "Tour du lac",
              "started_at": int(dt.datetime(2026, 11, 1, 17, 2, 11, tzinfo=dt.timezone.utc).timestamp())}],
            result["workouts"],
        )
        # A reading the watch does not offer fails without spoiling the days.
        self.assertIn("fitness:2026-11-01:2026-11-01", garmin.calls)
        self.assertIn("weight:2026-11-25:2026-11-26", garmin.calls)
        self.assertEqual(3, len([c for c in garmin.calls if c.startswith("sleep:")]))

    def test_fetch_keeps_going_after_one_bad_day(self) -> None:
        svc = service()
        FakeGarmin.stats_error = {"2026-11-25": RuntimeError("boom")}
        result = svc.fetch("{}", [(dt.date(2026, 11, 25), dt.date(2026, 11, 26))])
        self.assertEqual(["2026-11-25"], result["failed_days"])
        self.assertEqual({"day:2026-11-26", "fitness:2026-11-25"}, {p["external_id"] for p in result["points"]})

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
        self.assertEqual(3 + 2, len(body["points"]))

    def test_bad_requests(self) -> None:
        self.assertEqual("bad_request", self.call("/v1/login", {"email": "", "password": "x"})[1]["code"])
        self.assertEqual("bad_request", self.call("/v1/fetch", {"tokens": "{}", "ranges": [{"from": "nope", "to": "x"}]})[1]["code"])
        self.assertEqual("bad_request", self.call("/v1/fetch", {"tokens": "{}", "ranges": []})[1]["code"])
        self.assertEqual(404, self.call("/v1/unknown", {"a": 1})[0])


if __name__ == "__main__":
    unittest.main()
