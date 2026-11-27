"""Translate Garmin Connect answers into the Health Bridge vocabulary.

Pure functions, no network. Every function returns a list of points:
    {"external_id": str, "type": str, "value": float, "measured_at": int}
The type names are those of lib/Model/MeasureType.php. Health Bridge sets the
unit itself and rejects any type it does not know.
"""

from __future__ import annotations

import datetime as dt
import math
from typing import Any

Point = dict[str, Any]

# Garmin field of the daily summary => (Health Bridge type, multiplier)
_DAY_FIELDS: dict[str, tuple[str, float]] = {
    "totalSteps": ("steps", 1),
    "totalDistanceMeters": ("distance", 1),
    "floorsAscended": ("floors_climbed", 1),
    "activeKilocalories": ("active_calories", 1),
    "totalKilocalories": ("total_calories", 1),
    "moderateIntensityMinutes": ("activity_moderate_duration", 60),
    "vigorousIntensityMinutes": ("activity_intense_duration", 60),
    "minHeartRate": ("heart_rate_day_min", 1),
    "maxHeartRate": ("heart_rate_day_max", 1),
    "restingHeartRate": ("resting_heart_rate", 1),
}

# Garmin field of a night => (Health Bridge type, multiplier)
_SLEEP_FIELDS: dict[str, tuple[str, float]] = {
    "sleepTimeSeconds": ("sleep_duration", 1),
    "deepSleepSeconds": ("sleep_deep_duration", 1),
    "lightSleepSeconds": ("sleep_light_duration", 1),
    "remSleepSeconds": ("sleep_rem_duration", 1),
    "awakeSleepSeconds": ("sleep_awake_duration", 1),
    "awakeCount": ("sleep_wakeups", 1),
    "averageRespirationValue": ("respiratory_rate_sleep_avg", 1),
    "avgHeartRate": ("heart_rate_sleep_avg", 1),
}

# Garmin field of a weigh-in => (Health Bridge type, multiplier). Masses are grams.
_WEIGHT_FIELDS: dict[str, tuple[str, float]] = {
    "weight": ("weight", 0.001),
    "bodyFat": ("fat_ratio", 1),
    "boneMass": ("bone_mass", 0.001),
    "muscleMass": ("muscle_mass", 0.001),
}

# A rate of zero means "not measured".
_ZERO_MEANS_ABSENT = {
    "minHeartRate", "maxHeartRate", "restingHeartRate", "avgHeartRate",
    "averageRespirationValue", "weight", "bodyFat", "boneMass", "muscleMass",
}


def _number(value: Any) -> float | None:
    """A finite, non-negative number, or None."""
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return None
    number = float(value)
    if not math.isfinite(number) or number < 0:
        return None
    return number


def _points(external_id: str, source: dict[str, Any], fields: dict[str, tuple[str, float]], measured_at: int) -> list[Point]:
    points: list[Point] = []
    for field, (measure_type, factor) in fields.items():
        number = _number(source.get(field))
        if number is None or (number == 0 and field in _ZERO_MEANS_ABSENT):
            continue
        points.append({
            "external_id": external_id,
            "type": measure_type,
            "value": round(number * factor, 3),
            "measured_at": measured_at,
        })
    return points


def _parse_garmin_time(value: Any) -> dt.datetime | None:
    """Garmin writes "2026-11-26T23:00:00.0", without a time zone."""
    if not isinstance(value, str):
        return None
    try:
        return dt.datetime.fromisoformat(value.split(".")[0])
    except ValueError:
        return None


def day_points(day: dt.date, summary: Any) -> list[Point]:
    """Daily totals. Stamped at noon local time of the day, like Withings."""
    if not isinstance(summary, dict):
        return []
    # Garmin answers for every date, even one without any device data: it
    # then still estimates resting calories. Such a day is not a measure.
    has_device_data = any(
        _number(summary.get(field)) is not None
        for field in ("totalSteps", "minHeartRate", "maxHeartRate", "restingHeartRate")
    )
    if not has_device_data:
        return []

    noon = dt.datetime.combine(day, dt.time(12, 0), tzinfo=dt.timezone.utc)
    local_start = _parse_garmin_time(summary.get("wellnessStartTimeLocal"))
    gmt_start = _parse_garmin_time(summary.get("wellnessStartTimeGmt"))
    if local_start is not None and gmt_start is not None:
        offset = local_start - gmt_start
        if abs(offset) <= dt.timedelta(hours=14):
            noon -= offset
    return _points(f"day:{day.isoformat()}", summary, _DAY_FIELDS, int(noon.timestamp()))


def sleep_points(day: dt.date, sleep: Any) -> list[Point]:
    """One night. Stamped at wake-up time, like Withings."""
    if not isinstance(sleep, dict) or not isinstance(sleep.get("dailySleepDTO"), dict):
        return []
    night = sleep["dailySleepDTO"]
    start = _number(night.get("sleepStartTimestampGMT"))
    end = _number(night.get("sleepEndTimestampGMT"))
    if end is None or _number(night.get("sleepTimeSeconds")) is None:
        return []
    measured_at = int(end // 1000)
    external_id = f"sleep:{day.isoformat()}"

    points = _points(external_id, night, _SLEEP_FIELDS, measured_at)
    if start is not None and end > start:
        points.append({
            "external_id": external_id,
            "type": "sleep_time_in_bed",
            "value": round((end - start) / 1000, 3),
            "measured_at": measured_at,
        })
    scores = night.get("sleepScores")
    overall = scores.get("overall") if isinstance(scores, dict) else None
    score = _number(overall.get("value")) if isinstance(overall, dict) else None
    if score:
        points.append({"external_id": external_id, "type": "sleep_score", "value": score, "measured_at": measured_at})
    return points


def weight_points(body: Any) -> list[Point]:
    """Weigh-ins of a date range."""
    if not isinstance(body, dict) or not isinstance(body.get("dateWeightList"), list):
        return []
    points: list[Point] = []
    for entry in body["dateWeightList"]:
        if not isinstance(entry, dict):
            continue
        stamp = _number(entry.get("timestampGMT")) or _number(entry.get("date"))
        key = entry.get("samplePk")
        if not stamp or isinstance(key, bool) or not isinstance(key, (int, str)) or key == "":
            continue
        points.extend(_points(f"weight:{key}", entry, _WEIGHT_FIELDS, int(stamp // 1000)))
    return points
