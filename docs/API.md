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
