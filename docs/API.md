# Attendance / biometric API

Base URL: `https://hr.crewinnovations.tech/api`. Use HTTPS only. All bodies are JSON.

## Authentication

Create a key under **Biometric → API keys**. The key is shown once, and only a hash is stored.
Send it with every request:

```
Authorization: Bearer chr_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

(or `X-API-Key: chr_…`). Keys have scopes (`attendance:write`, `attendance:sync`) and can
be bound to a device and revoked at any time. Unauthenticated requests get `401`.
Requests are rate-limited to 120 per minute per IP.

## POST /api/biometric/logs — push raw punches (`attendance:write`)

```json
{
  "device_id": "OFFICE-DOOR-1",
  "logs": [
    { "user_id": "102", "timestamp": "2026-09-26 08:57:00", "type": "in" },
    { "user_id": "102", "timestamp": "2026-09-26 17:31:00", "type": "out" }
  ]
}
```

* `device_id` must match a registered device (Biometric → Devices). It is optional when the key is bound to a device.
* `user_id` is the ID enrolled on the machine. Map it on the employee profile (*Biometric employee ID*).
* Up to 5,000 punches per request. Duplicate punches are ignored.

Response `202`: `{"ok":true,"stored":2,"duplicates":0,"unmatched":0,"errors":[]}`

## POST /api/attendance/sync — convert punches to attendance (`attendance:sync`)

Optional body: `{"from":"2026-09-01","to":"2026-09-25"}`. The cron job also does this every 5 minutes.
Punches from the current day are processed after midnight.

Rules:

* The first punch is the check-in and the last punch is the check-out.
* Worked time at or above *Minimum minutes for a full day* (Settings → Attendance, default 360) gives **Present**.
* Half of that threshold or more gives **Half Day Absent**; less gives **Absent**.
* Late minutes are measured from the work start time.
* Manual entries are not overwritten unless the setting allows it.
* Days in a finalized payroll month are rejected.

## POST /api/attendance/import — push daily records (`attendance:write`)

```json
{ "records": [
  { "employee_id": "CI-0001", "date": "2026-09-26", "status": "P", "check_in": "08:57", "check_out": "17:31" },
  { "employee_id": "CI-0002", "date": "2026-09-26", "status": "HDL", "leave_type": "SL", "remarks": "Doctor" },
  { "biometric_id": "104", "date": "2026-09-26", "status": "HDA" }
]}
```

Status codes: `P A L UL HDA HDL H WO`. Response: `{"ok":true,"imported":3,"errors":[]}`

## GET /api/health

Returns `{"ok":true}` and needs no key.

## Connecting a real machine later

Most devices (ZKTeco, Hikvision, Suprema, …) either push to an HTTP endpoint or
expose logs that a small script on an office PC can read. Either:

1. configure the device or its middleware to POST to `/api/biometric/logs`, or
2. run a sync agent (any language) that reads the device SDK and POSTs the same JSON, or
3. if the device serves JSON over HTTP, register it with the **pull** driver and set its URL and key.
   It is expected to answer `GET <url>?from=YYYY-MM-DD HH:MM:SS` with
   `[{"user_id":"102","timestamp":"2026-09-26 08:57:00","type":"in"}]`.

---

# Crew Tracker desktop app API

The remote-worker time tracker is a **desktop app** (Crew Tracker), not an
in-browser screen share. Each worker's computer runs the app and talks to these
endpoints. The server only stores what the app sends, so load stays tiny: one
small heartbeat a minute and a handful of already-compressed screenshots an hour.

Base URL: `https://hr.crewinnovations.tech/api/tracker`.

## Authentication — per-employee agent token

In HR, open **Remote workers → Set up app** next to a remote worker. A token
(`cta_…`) is shown once; only its SHA-256 hash is stored. Issuing a new token
revokes the previous one, so a lost token is rotated instantly. Send it with
every request:

```
Authorization: Bearer cta_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

(or `X-Agent-Token: cta_…`). The server resolves the token to the employee —
the app never sends an employee id. Optional headers `X-Agent-Platform` and
`X-Agent-Version` are recorded for the "last seen" display. Invalid or revoked
tokens, and tokens of deleted/inactive employees, get `401`. Rate limit: 300 per
minute per IP (heartbeats are frequent).

## GET /api/tracker/config — should I capture now?

```json
{ "ok": true, "config": {
  "enabled": true, "can_track": true, "block": null, "work_date": "2026-09-28",
  "shots_per_hour": 6, "idle_minutes": 5, "beat_seconds": 60,
  "ends_at": "2026-09-28T17:00:00+05:00",
  "break_from": "2026-09-28T13:00:00+05:00", "break_to": "2026-09-28T14:00:00+05:00",
  "server_time": "2026-09-28T11:00:00+05:00" } }
```

The app polls this, and only runs while `can_track` is true (inside the shift,
profile approved, not on leave/holiday/weekly-off). `block` explains why not.

## POST /api/tracker/start — begin a session

No body needed. The **first start of the day is the sign-in** (late after the
usual grace, like the office). Returns the session token and cadence:

```json
{ "ok": true, "token": "…", "session_id": 12, "shots_per_hour": 6,
  "idle_minutes": 5, "beat_seconds": 60, "ends_at": "…",
  "break_from": "…", "break_to": "…", "message": "Tracking started at 09:00 AM." }
```

## POST /api/tracker/beat — heartbeat (~every 60 s)

`{"token":"…","state":"active"}` — `state` is `active`, `idle` or `locked`.
Only active time counts; a fixed break is never counted. Returns the running
totals and `stop:true` when the session ended (shift over or replaced elsewhere).

## POST /api/tracker/shot — upload one screenshot

Multipart form: `token`, `activity` (`active`/`idle`/`locked`) and a file field
`screenshot` (JPEG/PNG/WebP, re-encoded to JPEG server-side). A base64 `image`
field is accepted as a fallback. No screenshots during the break. Deleted
automatically after ~48 hours (HR can download a ZIP before then).

## External storage (screenshots off the server)

The config response includes `"storage": "server"` or `"storage": "s3"`. When it
is `s3`, the app uploads screenshots **straight to the storage bucket** instead of
posting them to this server (see docs/REMOTE_STORAGE.md):

- **POST /api/tracker/shot-url** `{token, activity}` → `{ok, id, upload_url, content_type}`.
  The app then does an HTTP **PUT** of the JPEG bytes to `upload_url` (a short-lived
  presigned URL — the agent token is NOT sent to the bucket).
- **POST /api/tracker/shot-done** `{token, id, size}` → `{ok}` to confirm the upload.

With `storage: server` the app uses **POST /api/tracker/shot** (above) as before.

## POST /api/tracker/stop — end the session

`{"token":"…","reason":"stopped"}` (`stopped`, `closed`, `share_stopped`).
After the shift ends the tracked hours decide the day: enough active time =
Present (or Half Day Absent if the sign-in was late), about half = Half Day
Absent, less = Absent.

## Reference agent

A ready-to-run reference app (Python: `mss` screenshots, `GetLastInputInfo`
idle detection, random shots, heartbeats; GUI or headless) ships in
`resources/tracker-agent/` and is downloadable from **Remote workers → Crew
Tracker app**. Build a single `CrewTracker.exe` with `build_exe.bat`.
