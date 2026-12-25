# Changelog

## 0.14.1

- New technical guide for third-party applications (`docs/guide-applications-tierces.md`, in French): authentication, data model, every type with its unit, the REST API with its date rules, the MCP server, the exports, what is stable.
- README: the author is named, and the LLM tool used for development is stated with its model and version.
- MCP: the description of `health_measures` names Gadgetbridge among the sources.

## 0.14.0

- Two sources can be shown as one on the charts page, for when one takes over from another (for example Gadgetbridge after Garmin for the same watch). In the personal settings, "Show two sources as one": choose the first source and the one that takes over. They share one line, one name and one button. On a day that both measured, the first source is kept, so that nothing is counted twice; a workout seen by both is listed once. Only the page changes: what is stored, the exports, the API and the door for assistants still tell the sources apart.
- Gadgetbridge: the file is looked at every quarter of an hour instead of once an hour. While a reading waits, the page says when it was asked, so that "Read now" visibly does something.

## 0.13.1

- Gadgetbridge: the file or its folder can be chosen with the file picker of Nextcloud ("Choose in my files") instead of typing its place. A place that holds nothing is now said next to the field, where it can be seen.

## 0.13.0

- Gadgetbridge: the database that the Gadgetbridge app exports (Android, and SailfishOS with Android support) is read. Give the place of the file, or of its folder, in your Nextcloud files: once an hour, the file is read again if it changed. The first reading brings the whole history, the next ones what is new. The file can also be sent once through "Import a file".
- Read for every brand: heart rate of the day, resting heart rate, stress, blood oxygen, energy reserve, breathing rate, heart rate variability of the night, sleep score, weight, blood pressure, workouts with their figures. Read for Garmin watches only: steps, distance and active calories of the day, nights cut into stages, naps.
- The file is opened read-only, with fixed queries, and nothing is written next to it. The log names the tables left out and their number of lines, never a value or a device.
- Needs the SQLite module of PHP (`pdo_sqlite`); the page says so when it is missing.

## 0.12.1

- Ready for the Nextcloud app store: the description says what leaves the server and which connections are unofficial, the licence is written the current way (`AGPL-3.0-or-later`), and the addresses of the repository and of the bug tracker are the real ones.
- `SECURITY.md` says how to report a vulnerability privately.

## 0.12.0

- The interface is now also in German (informal `de` and formal `de_DE`), Spanish, Italian, Dutch and Portuguese (`pt_PT` and `pt_BR`), beside French and English. These translations were written with the help of a machine and have not been reviewed by native speakers: corrections are welcome.
- A test holds every language against the French one: same texts, same placeholders, same content in the file for the browser. `tests/tools/l10n.py` writes the two files of a language.
- Margins and paddings follow the direction of writing, for languages written from right to left.

## 0.11.2

- Charts: from 90 days on, the axis of dates names months with their year only ("juin 15", "déc. 26"), at both ends and between them. Days are named on the 30-day view only.

## 0.11.1

- Charts: the axis of dates names the first and the last day of the period at its two ends, and as many dates between them as fit without touching (days, the 1st and 15th of months, months or years, by length of the period). A small mark stands under every date, named or not.

## 0.11.0

- Trend view: three strengths instead of one switch. "Medium" is the former trend view; "Light" averages over half as many days.
- "Strong" draws the underlying curve only: at regular dates, a line is fitted to the measures around with a bell-shaped weight an eighth of the period wide. No bump is left, the curve does not flatten near its ends, never goes beyond what was measured, and stops where nothing was measured for long. It is drawn as a curve, not as segments.
- `series?trend=` now takes 1 (light), 2 (medium) or 3 (strong).

## 0.10.1

- Trend view: heart, activity, sleep, stress and training are smoothed over twice as many days (14, 30, 60 or 180) as body and girth measures, which keep 7, 14, 30 or 90.

## 0.10.0

- Charts page: each section shows its main measures first; the others wait behind "Other measures", which the page remembers once unfolded.
- Charts page: one button per source at the top, to show or hide the measures and workouts of a source. Shown only when at least two sources have something in the period.
- Charts page: a "Trend" view. Every measure becomes one value per day, then a moving average over the measured days around each day (7, 14, 30 or 90 days, by length of the period). Charts are lines, and each tells how far the measure moved over the period.

## 0.9.1

- MCP: a caller that sends its own credentials is no longer refused because it names another site as its origin. The check stays for callers signed in by the cookies of a browser.
- MCP: a refused request leaves a warning in the log, and a client that introduces itself an information line: the kind of credentials sent (never the credentials), whether an origin was given, and the name the client gives itself.

## 0.9.0

- A door for assistants: a Model Context Protocol (MCP) server inside the app, at `/apps/healthbridge/mcp` ("streamable HTTP" transport, plain JSON answers, no session). Nothing to install beside Nextcloud.
- Four tools, all read-only: `health_overview` (types, units, dates, sources), `health_summary` (count, lowest, average, highest and sum per day, week, month or year, per source), `health_measures` (values one by one) and `health_workouts`.
- The caller authenticates with a Nextcloud app password, as `Authorization: Bearer` or as Basic authentication. It only sees the measures of that account. Requests coming from a page of another site are refused.
- Dates are understood and given in the time zone of the user. Answers are tables, to keep long histories short.
- An example of a skill for Claude that uses these tools: `examples/skills/analyse-sante`.
- Not done yet: the sign-in by OAuth that claude.ai (web, iPad) asks of a connector.

## 0.8.1

- The charts page tells when a file sent from the settings is being read in the background, shows the new measures by itself once they are in, and recalls for a day how the last import ended.
- The settings give the time at which the reading started.
- Seen on a real instance: a log level of 2 hides the line written after an import. The page is now the place to look.

## 0.8.0

- Renpho as a connected source: the body measurements taken with the smart tape measure (neck, shoulders, chest, waist, abdomen, hips, arms, thighs, calves, waist-to-hip ratio). The scale is not read this way: its history still comes in as a CSV file.
- Renpho is reached directly from Nextcloud, the way the Renpho Health app does: no gateway and nothing for the administrator to set up. This access is unofficial; what is known about it comes from the renpho-api project.
- Renpho allows one session per account. Signing in from Health Bridge signs the app out, and signing in to the app ends the session kept here. The password is therefore kept, encrypted like a token, and Health Bridge signs in again by itself, but only between 2 and 5 at night (time zone of the user) or when the user clicks "Synchronize now". Meanwhile the source reads "on hold" and no request is sent.
- 16 new measure types (`girth_*` in centimetres, `waist_hip_ratio`) and a new group on the charts page: "Body measurements".
- A value given in another unit than the centimetre is left out and counted in the log, rather than guessed.
- For developers: `IGatewayProvider` now carries `checkGateway()`; `ICredentialProvider` gains `keepsPassword()`; `ProviderException::SESSION_ENDED`.

## 0.7.0

- Import of a file, from the personal settings: the export of the Apple Health app (`export.zip` or its XML file) and the CSV file of the Renpho app. The kind of file is recognized by its content.
- The browser sends the file in pieces of 4 MB. A small file is read at once, a large one by a background job. The file is erased once read; only the measures are kept.
- Apple Health is reduced on the way: readings as they are (weight, body fat, blood pressure, temperature, VO2 max, blood glucose), one total per day (steps, distance, floors, energy, exercise time, water), lowest, highest and average heart rate per day, one sleep per night, and workouts with their sport. When the phone and the watch both counted a day, the source that counted the most is kept; the totals Apple computed itself win when the file has them.
- By default, what Withings and Garmin wrote into Apple Health is left out, since it is already read at the source.
- Sending the same file again, or a newer export, adds nothing twice.
- Imported measures can be erased source by source. New sources `apple_health` and `renpho` in the API and the exports, each with its own colour on the charts.
- New measure types: `bmi`, `blood_glucose`, `heart_rate_variability`.
- The log of an import names the kinds of data that were left out, never a value nor a device.

## 0.6.0

- Workouts keep their sport and their name (gateway 0.3.0 required). New table `healthbridge_workouts`; the figures of a workout stay measures, under the same identifier.
- Charts page: list of the workouts of the period, with sport, name, time, distance, average heart rate and calories. About fifty sports are named and translated; any other reads as its code.
- API: `/api/v1/workouts`. The JSON export gains a `workouts` list; the CSV export still holds the measures only.
- Workouts are erased with the measures: on "delete everything", on disconnecting with deletion, and when the account is removed.
- On upgrade, the Garmin history is read again from today backwards to name the workouts already imported.

## 0.5.0

- Gateway 0.2.1: fitness age for accounts without a VO2 max; an answer the gateway could not read is described in its log (names only).

- Garmin (gateway 0.2.0 required): stress, energy reserve ("Body Battery"), blood oxygen, respiratory rate by day, heart rate variability during sleep, naps, sedentary and active time, VO2 max, fitness age, training readiness, blood pressure and water intake entered in Garmin Connect, and workouts as figures (time, distance, calories, heart rate, training load). The sport, the name and the track of a workout are not kept.
- 36 new measure types, and two new groups on the charts page: "Stress and energy" and "Training".
- On upgrade, the Garmin history is read again from today backwards, so that the days already imported get the new values. Nothing is deleted.
- The gateway logs the names of the fields Garmin provides and of the types it read, never a value.

## 0.4.0

- New page "Health" in the main menu: charts of every kind of measure, grouped as body, heart, activity and sleep, over 30 days, 90 days, 1 year or everything.
- Readings (weight, blood pressure...) are drawn as lines; daily totals (steps, sleep...) as columns, averaged by week or by month over long periods. Two sources for the same measure are drawn as two lines, each source keeping its colour.
- Each chart shows its latest value, a tooltip that follows the pointer or the arrow keys, and the same values as a table.
- No dependency and no build step: plain SVG.

## 0.3.1

- Fix: the verification code of a Garmin sign-in could not be sent. The browser refused to submit the form because of the hidden, emptied password field.
- Fix: the pending sign-in now travels as opaque text between Health Bridge and the gateway (gateway 0.1.1 required). A JSON round trip through PHP could alter it.

## 0.3.0

- Garmin, optional and unofficial: daily activity, sleep and weigh-ins, through a separate gateway (`garmin-gateway/`, version 0.1.0) that keeps nothing. Users sign in from the personal page with e-mail, password and a verification code when Garmin asks for one. The password is never stored; the session is stored encrypted. History is imported backwards, 14 days per run.
- New measure type `resting_heart_rate`.
- Provider contract: `IProvider` is split into `IOAuthProvider` and `ICredentialProvider`; a provider may hand back a renewed session while fetching.

## 0.2.1

- Fix: a measure worth exactly 0 (a day without intense activity, a night without snoring) made the whole import fail with a database error.
- A failed import now logs the kind of database error, still without any stored value.

## 0.2.0

- Withings: daily activity (steps, distance, floors, calories, activity durations, heart rate of the day) and sleep summaries (durations per stage, time in bed, wake-ups, score, snoring, heart and respiratory rate). This needs the extra right `user.activity`: users who connected with an earlier version are invited to authorize it, and the full history is then imported.
- An import is now stored in one database transaction and no longer runs one query per measure.
- Personal page: durations are shown in hours and minutes, measures are listed in a fixed order (body, heart, activity, sleep).
- Provider contract: `IProvider::getScopes()` is new and `fetchMeasures()` receives the rights the user granted.

## 0.1.3

- Fix: the personal page failed with a server error as soon as a percentage (body fat, SpO2) was stored. The unit "%" was passed to the translator, which reads it as a placeholder.

## 0.1.2

- Personal page: the table of stored measures now shows a translated label, the number of readings, the latest value with its unit, and the dates of the latest and first readings. It used to show internal type names and a bare count.

## 0.1.1

- Fix: the OAuth controller class is now named OauthController, the name Nextcloud derives from the route.

## 0.1.0

- First skeleton: Withings connector (OAuth2, hourly polling), encrypted tokens, per-user storage, read-only OCS API, CSV and JSON export, French translation.
