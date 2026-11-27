# Changelog

## 0.1.3

- Fix: the personal page failed with a server error as soon as a percentage (body fat, SpO2) was stored. The unit "%" was passed to the translator, which reads it as a placeholder.

## 0.1.2

- Personal page: the table of stored measures now shows a translated label, the number of readings, the latest value with its unit, and the dates of the latest and first readings. It used to show internal type names and a bare count.

## 0.1.1

- Fix: the OAuth controller class is now named OauthController, the name Nextcloud derives from the route.

## 0.1.0

- First skeleton: Withings connector (OAuth2, hourly polling), encrypted tokens, per-user storage, read-only OCS API, CSV and JSON export, French translation.
