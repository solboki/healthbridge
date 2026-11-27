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
    "floorsDescended": ("floors_descended", 1),
    "bmrKilocalories": ("resting_calories", 1),
    "sedentarySeconds": ("sedentary_duration", 1),
    "activeSeconds": ("active_duration", 1),
    "highlyActiveSeconds": ("highly_active_duration", 1),
    "averageStressLevel": ("stress_avg", 1),
    "maxStressLevel": ("stress_max", 1),
    "restStressDuration": ("stress_rest_duration", 1),
    "lowStressDuration": ("stress_low_duration", 1),
    "mediumStressDuration": ("stress_medium_duration", 1),
    "highStressDuration": ("stress_high_duration", 1),
    "bodyBatteryHighestValue": ("body_battery_high", 1),
    "bodyBatteryLowestValue": ("body_battery_low", 1),
    "bodyBatteryChargedValue": ("body_battery_charged", 1),
    "bodyBatteryDrainedValue": ("body_battery_drained", 1),
    "averageSpo2": ("spo2_day_avg", 1),
    "lowestSpo2": ("spo2_day_min", 1),
    "avgWakingRespirationValue": ("respiratory_rate_day_avg", 1),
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
    "lowestRespirationValue": ("respiratory_rate_sleep_min", 1),
    "highestRespirationValue": ("respiratory_rate_sleep_max", 1),
    "averageSpO2Value": ("spo2_sleep_avg", 1),
    "lowestSpO2Value": ("spo2_sleep_min", 1),
    "avgSleepStress": ("stress_sleep_avg", 1),
    "napTimeSeconds": ("nap_duration", 1),
}

# Garmin field of a workout => (Health Bridge type, multiplier)
_WORKOUT_FIELDS: dict[str, tuple[str, float]] = {
    "duration": ("workout_duration", 1),
    "distance": ("workout_distance", 1),
    "calories": ("workout_calories", 1),
    "elevationGain": ("workout_elevation_gain", 1),
    "averageHR": ("workout_heart_rate_avg", 1),
    "maxHR": ("workout_heart_rate_max", 1),
    "activityTrainingLoad": ("workout_training_load", 1),
}

# Garmin field of a blood pressure reading => (Health Bridge type, multiplier)
_PRESSURE_FIELDS: dict[str, tuple[str, float]] = {
    "systolic": ("bp_systolic", 1),
    "diastolic": ("bp_diastolic", 1),
    "pulse": ("heart_rate", 1),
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
    "averageStressLevel", "maxStressLevel", "averageSpo2", "lowestSpo2",
    "avgWakingRespirationValue", "lowestRespirationValue", "highestRespirationValue",
    "averageSpO2Value", "lowestSpO2Value", "avgSleepStress", "napTimeSeconds",
    "duration", "distance", "calories", "elevationGain", "averageHR", "maxHR",
    "activityTrainingLoad", "systolic", "diastolic", "pulse",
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
    # Heart rate variability of the night, in milliseconds. Garmin gives it
    # next to the night or inside it, depending on the device.
    variability = _number(sleep.get("avgOvernightHrv")) or _number(night.get("avgSleepHRV"))
    if variability:
        points.append({"external_id": external_id, "type": "heart_rate_variability_sleep", "value": round(variability, 3), "measured_at": measured_at})
    # A night that drained the battery is not a gain: left out.
    gain = _number(sleep.get("bodyBatteryChange"))
    if gain:
        points.append({"external_id": external_id, "type": "body_battery_sleep_gain", "value": gain, "measured_at": measured_at})
    if "avgSpO2" in night and not any(point["type"] == "spo2_sleep_avg" for point in points):
        oxygen = _number(night.get("avgSpO2"))
        if oxygen:
            points.append({"external_id": external_id, "type": "spo2_sleep_avg", "value": oxygen, "measured_at": measured_at})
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


def _noon(value: Any) -> tuple[str, int] | None:
    """A "YYYY-MM-DD" date and its noon, UTC. For values Garmin gives per day."""
    if not isinstance(value, str):
        return None
    try:
        day = dt.date.fromisoformat(value[:10])
    except ValueError:
        return None
    return day.isoformat(), int(dt.datetime.combine(day, dt.time(12, 0), tzinfo=dt.timezone.utc).timestamp())


def _gmt_seconds(value: Any) -> int | None:
    """Garmin writes GMT times as "2026-11-26 17:02:11", as "...T17:02:11.0" or in milliseconds."""
    number = _number(value)
    if number:
        return int(number // 1000) if number > 1e11 else int(number)
    if not isinstance(value, str):
        return None
    moment = _parse_garmin_time(value.replace(" ", "T"))
    if moment is None:
        return None
    return int(moment.replace(tzinfo=dt.timezone.utc).timestamp())


def _rows(body: Any, *keys: str) -> list[dict[str, Any]]:
    """The list of entries of an answer, whether it is the answer itself or sits under one of `keys`."""
    if isinstance(body, dict):
        for key in keys:
            if isinstance(body.get(key), list):
                body = body[key]
                break
    return [row for row in body if isinstance(row, dict)] if isinstance(body, list) else []


def fitness_points(body: Any) -> list[Point]:
    """VO2 max and fitness age, one value per day they were estimated."""
    points: list[Point] = []
    for row in _rows(body):
        generic = row.get("generic")
        if not isinstance(generic, dict):
            continue
        stamp = _noon(generic.get("calendarDate"))
        if stamp is None:
            continue
        for field, measure_type in (("vo2MaxPreciseValue", "vo2_max"), ("fitnessAge", "fitness_age")):
            number = _number(generic.get(field))
            if field == "vo2MaxPreciseValue" and not number:
                number = _number(generic.get("vo2MaxValue"))
            if number:
                points.append({"external_id": f"fitness:{stamp[0]}", "type": measure_type, "value": round(number, 3), "measured_at": stamp[1]})
    return points


def fitness_age_points(body: Any) -> list[Point]:
    """Fitness age per day, for accounts that have one without a VO2 max."""
    points: list[Point] = []
    for row in _rows(body):
        stamp = _noon(row.get("calendarDate"))
        values = row.get("values") if isinstance(row.get("values"), dict) else row
        age = _number(values.get("fitnessAge"))
        if stamp is None or not age:
            continue
        points.append({"external_id": f"fitness:{stamp[0]}", "type": "fitness_age", "value": round(age, 3), "measured_at": stamp[1]})
    return points


def readiness_points(body: Any) -> list[Point]:
    """Training readiness: Garmin recomputes it during the day, the last one is kept."""
    latest: dict[str, tuple[str, float]] = {}
    for row in _rows(body):
        stamp = _noon(row.get("calendarDate"))
        score = _number(row.get("score"))
        if stamp is None or score is None:
            continue
        moment = row.get("timestamp") if isinstance(row.get("timestamp"), str) else ""
        if stamp[0] not in latest or moment >= latest[stamp[0]][0]:
            latest[stamp[0]] = (moment, score)
    points: list[Point] = []
    for day in sorted(latest):
        stamp = _noon(day)
        if stamp is not None:
            points.append({"external_id": f"readiness:{day}", "type": "training_readiness", "value": latest[day][1], "measured_at": stamp[1]})
    return points


def pressure_points(body: Any) -> list[Point]:
    """Blood pressure readings entered in Garmin Connect or sent by a Garmin cuff."""
    points: list[Point] = []
    for summary in _rows(body, "measurementSummaries"):
        for reading in _rows(summary.get("measurements")):
            measured_at = _gmt_seconds(reading.get("measurementTimestampGMT"))
            key = reading.get("version")
            if not measured_at:
                continue
            if isinstance(key, bool) or not isinstance(key, (int, str)) or key == "":
                key = measured_at
            points.extend(_points(f"pressure:{key}", reading, _PRESSURE_FIELDS, measured_at))
    return points


def hydration_points(body: Any) -> list[Point]:
    """Water intake of a day, in millilitres, as entered by the user."""
    points: list[Point] = []
    for row in _rows(body):
        stamp = _noon(row.get("calendarDate"))
        values = row.get("values") if isinstance(row.get("values"), dict) else row
        intake = _number(values.get("valueInML"))
        if stamp is None or not intake:
            continue
        points.append({"external_id": f"water:{stamp[0]}", "type": "water_intake", "value": round(intake, 3), "measured_at": stamp[1]})
    return points


def workout_points(body: Any) -> list[Point]:
    """Recorded workouts. Stamped at their start. The sport is not kept."""
    points: list[Point] = []
    for workout in _rows(body):
        key = workout.get("activityId")
        measured_at = _gmt_seconds(workout.get("startTimeGMT"))
        if not measured_at or isinstance(key, bool) or not isinstance(key, (int, str)) or key == "":
            continue
        points.extend(_points(f"workout:{key}", workout, _WORKOUT_FIELDS, measured_at))
    return points


def workout_infos(body: Any) -> list[dict[str, Any]]:
    """Sport, name and start of each workout. Same external ids as workout_points."""
    infos: list[dict[str, Any]] = []
    for workout in _rows(body):
        key = workout.get("activityId")
        started_at = _gmt_seconds(workout.get("startTimeGMT"))
        if not started_at or isinstance(key, bool) or not isinstance(key, (int, str)) or key == "":
            continue
        kind = workout.get("activityType")
        sport = kind.get("typeKey") if isinstance(kind, dict) else None
        name = workout.get("activityName")
        infos.append({
            "external_id": f"workout:{key}",
            "sport": sport if isinstance(sport, str) and sport else "other",
            "name": name[:200] if isinstance(name, str) else None,
            "started_at": started_at,
        })
    return infos


def field_names(value: Any) -> list[str]:
    """Names of the fields of an answer, without any value. For the log."""
    return sorted(str(key) for key in value) if isinstance(value, dict) else []


def shape(value: Any, depth: int = 3) -> str:
    """How an answer is built: names of fields and kinds of containers, never a value."""
    if isinstance(value, dict):
        if depth == 0:
            return "{...}"
        return "{" + ", ".join(f"{key}: {shape(value[key], depth - 1)}" if isinstance(value[key], (dict, list)) else str(key) for key in sorted(value, key=str)) + "}"
    if isinstance(value, list):
        return "[" + (shape(value[0], depth) if value else "") + "]"
    return type(value).__name__
