"""What the gateway does: log in, finish a login, fetch a few days.

Nothing is kept between two calls. The caller (Health Bridge) holds the
tokens, encrypted in its own database, and sends them with every request.
"""

from __future__ import annotations

import datetime as dt
import json
import logging
import time
from typing import Any, Callable

from . import mapping

LOG = logging.getLogger("healthbridge_garmin")

# One fetch covers at most this many days: two requests per day, plus seven per range.
MAX_DAYS = 40
# Pause between two requests to Garmin, in seconds.
PAUSE = 0.3
# A fetch gives up when this many days could not be read.
MAX_FAILED_DAYS = 5


class GatewayError(Exception):
    """An error the caller can act upon. The message never holds a secret."""

    def __init__(self, code: str, message: str, tokens: str | None = None) -> None:
        super().__init__(message)
        self.code = code
        self.tokens = tokens


def _default_factory(**kwargs: Any) -> Any:
    from garminconnect import Garmin  # imported late: tests use a stand-in

    return Garmin(**kwargs)


def _classify(error: Exception) -> str:
    """Map a library error to a code, by class name to stay import-free."""
    name = type(error).__name__
    if name == "GarminConnectTooManyRequestsError":
        return "rate_limited"
    if name == "GarminConnectAuthenticationError":
        return "auth"
    return "unexpected"


class GarminService:
    def __init__(self, factory: Callable[..., Any] = _default_factory, pause: float = PAUSE) -> None:
        self._factory = factory
        self._pause = pause

    # -- login ---------------------------------------------------------

    def login(self, email: str, password: str) -> dict[str, Any]:
        garmin = self._factory(email=email, password=password, return_on_mfa=True)
        try:
            status, state = garmin.login()
        except Exception as error:  # noqa: BLE001
            raise self._login_error(error) from None
        if status == "needs_mfa":
            # Handed over as text, not as an object: the caller must give it
            # back unchanged, and a JSON round trip in another language can
            # turn an empty object into an empty list.
            return {"status": "needs_code", "state": json.dumps(state)}
        return {"status": "ok", "tokens": garmin.client.dumps()}

    def complete_login(self, state: str, code: str) -> dict[str, Any]:
        try:
            pending = json.loads(state)
        except (TypeError, ValueError):
            pending = None
        if not isinstance(pending, dict):
            raise GatewayError("bad_request", "Missing or invalid field: state")
        garmin = self._factory(return_on_mfa=True)
        try:
            garmin.resume_login(pending, code)
        except Exception as error:  # noqa: BLE001
            raise self._login_error(error) from None
        return {"status": "ok", "tokens": garmin.client.dumps()}

    @staticmethod
    def _login_error(error: Exception) -> GatewayError:
        kind = _classify(error)
        LOG.warning("login failed: %s", type(error).__name__)
        if kind == "rate_limited":
            return GatewayError("rate_limited", "Garmin blocked the login (too many attempts or bot filter)")
        if kind == "auth":
            return GatewayError("auth_failed", "Garmin refused the e-mail, the password or the code")
        return GatewayError("unexpected", f"Login failed ({type(error).__name__})")

    # -- fetch ---------------------------------------------------------

    def fetch(self, tokens: str, ranges: list[tuple[dt.date, dt.date]]) -> dict[str, Any]:
        days = sorted({day for start, end in ranges for day in _each_day(start, end)})
        if len(days) > MAX_DAYS:
            raise GatewayError("bad_request", f"At most {MAX_DAYS} days per fetch")

        garmin = self._factory()
        try:
            # Loads the tokens, renews them when they are about to expire and
            # reads the profile: a rejected session fails here.
            garmin.login(tokenstore=tokens)
        except Exception as error:  # noqa: BLE001
            kind = _classify(error)
            LOG.warning("session refused: %s", type(error).__name__)
            if kind == "rate_limited":
                raise GatewayError("rate_limited", "Garmin answered: too many requests") from None
            if kind == "auth":
                raise GatewayError("auth_revoked", "Garmin no longer accepts the saved session") from None
            # A stored session that cannot even be read is of no use any more.
            if type(error).__name__ == "GarminConnectConnectionError" and "Token" in str(error):
                raise GatewayError("auth_revoked", "The saved session is unreadable") from None
            raise GatewayError("unexpected", f"Could not open the session ({type(error).__name__})") from None

        points: list[dict[str, Any]] = []
        workouts: dict[str, dict[str, Any]] = {}
        failed: list[str] = []

        def call(label: str, day: dt.date | None, reader: Callable[[], Any]) -> Any:
            try:
                return reader()
            except Exception as error:  # noqa: BLE001
                kind = _classify(error)
                current = _dump(garmin, tokens)
                if kind == "rate_limited":
                    raise GatewayError("rate_limited", "Garmin answered: too many requests", current) from None
                if kind == "auth":
                    raise GatewayError("auth_revoked", "Garmin no longer accepts the saved session", current) from None
                LOG.warning("%s failed: %s", label, type(error).__name__)
                if day is not None and day.isoformat() not in failed:
                    failed.append(day.isoformat())
                if len(failed) > MAX_FAILED_DAYS:
                    raise GatewayError("unexpected", "Too many days could not be read", current) from None
                return None
            finally:
                if self._pause > 0:
                    time.sleep(self._pause)

        described = False
        for day in days:
            iso = day.isoformat()
            summary = call("daily summary", day, lambda: garmin.get_stats(iso))
            sleep = call("sleep", day, lambda: garmin.get_sleep_data(iso))
            points.extend(mapping.day_points(day, summary))
            points.extend(mapping.sleep_points(day, sleep))
            if not described and isinstance(summary, dict) and isinstance(sleep, dict) and sleep.get("dailySleepDTO"):
                # Names only, never a value: they tell what this account and
                # its devices provide, and whether Garmin renamed something.
                described = True
                LOG.info("fields of a day: %s", ", ".join(mapping.field_names(summary)))
                LOG.info("fields of a night: %s", ", ".join(mapping.field_names(sleep.get("dailySleepDTO"))))
                LOG.info("fields next to a night: %s", ", ".join(mapping.field_names(sleep)))
        for start, end in ranges:
            first, last = start.isoformat(), end.isoformat()
            body = call("weight", start, lambda: garmin.get_body_composition(first, last))
            points.extend(mapping.weight_points(body))
            # Not every account or device has these. A refusal is logged and
            # the fetch goes on: it must not hold back the days already read.
            for label, reader, mapper in (
                ("fitness", lambda: garmin.get_max_metrics_range(first, last), mapping.fitness_points),
                ("fitness age", lambda: garmin.get_fitness_age_daily(first, last), mapping.fitness_age_points),
                ("training readiness", lambda: garmin.get_training_readiness_range(first, last), mapping.readiness_points),
                ("blood pressure", lambda: garmin.get_blood_pressure(first, last), mapping.pressure_points),
                ("hydration", lambda: garmin.get_daily_hydration_stats(first, last), mapping.hydration_points),
                ("workouts", lambda: garmin.get_activities_by_date(first, last), mapping.workout_points),
            ):
                answer = call(label, None, reader)
                found = mapper(answer)
                if label == "workouts":
                    workouts.update({info["external_id"]: info for info in mapping.workout_infos(answer)})
                LOG.info("%s: %d values", label, len(found))
                if not found and answer:
                    # Garmin answered something this gateway could not read:
                    # how it is built, without any value, tells what to fix.
                    LOG.info("%s, unread answer: %s", label, mapping.shape(answer)[:1500])
                points.extend(found)
        # Two readings may give the same value (fitness age): the last one wins.
        points = list({(point["external_id"], point["type"]): point for point in points}.values())
        LOG.info("types read: %s", ", ".join(sorted({point["type"] for point in points})) or "none")

        return {
            "status": "ok",
            "tokens": _dump(garmin, tokens),
            "points": points,
            # Sport and name of the workouts. Never logged: a name is free text.
            "workouts": list(workouts.values()),
            "failed_days": failed,
        }


def _dump(garmin: Any, fallback: str) -> str:
    """The session as it is now: the library may have renewed the tokens."""
    try:
        dumped = garmin.client.dumps()
        return dumped if isinstance(dumped, str) and dumped else fallback
    except Exception:  # noqa: BLE001
        return fallback


def _each_day(start: dt.date, end: dt.date) -> list[dt.date]:
    if end < start:
        raise GatewayError("bad_request", "A range ends before it starts")
    if (end - start).days >= MAX_DAYS:
        raise GatewayError("bad_request", f"At most {MAX_DAYS} days per fetch")
    return [start + dt.timedelta(days=offset) for offset in range((end - start).days + 1)]
