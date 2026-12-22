# Security

Health Bridge keeps health measures and the means to fetch them. A weakness in it matters: thank you for reporting it.

## Reporting a vulnerability

Please do not open a public issue. Use the private form of GitHub instead:

https://github.com/solboki/healthbridge/security/advisories/new

Say which version you use, what you did, and what happened. No personal measure is needed to describe a problem: please send none.

You will get an answer within a week. A fix is published as a new version, and the report is credited to you unless you prefer otherwise.

## Supported versions

Only the latest version receives fixes.

## What the app is meant to guarantee

- A signed-in user only ever sees their own measures.
- Tokens, and the session of an unofficial connection, are stored encrypted. A password is used once to sign in and is never stored, except where the user explicitly asks for automatic reconnection; it is then stored encrypted.
- Nothing is sent anywhere but to the manufacturers the user connected.
- The API and the MCP server are read-only.
- Logs carry no token, no secret and no measure.

Anything that breaks one of these is a vulnerability.
