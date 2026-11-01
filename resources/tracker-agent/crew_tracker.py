#!/usr/bin/env python3
"""
Crew Tracker - desktop time-tracking agent for Crew HR.

Runs on the worker's own computer (Windows first; works on macOS/Linux
too). It talks only to the Crew HR server through the authenticated
/api/tracker/* endpoints, so almost nothing runs on the server:

  * one tiny heartbeat every ~60 seconds carrying the activity state
    (keyboard/mouse used, idle, or screen locked); idle time is not counted;
  * the first Start of the day is the sign-in; the day's attendance is decided
    by the hours worked, exactly like the old in-browser tracker.

The worker gets a token from HR, pastes it with the site address, and presses
Start. Everything else is automatic and it stops by itself at the end of the
shift.

No admin rights needed (see requirements.txt). Idle/lock detection on Windows
uses ctypes (no extra package). Build a single CrewTracker.exe with
build_exe.bat if you prefer.
"""

import base64
import configparser
import io
import json
import os
import random
import sys
import threading
import time
from datetime import datetime, timezone

import requests

APP_VERSION = "1.4.1"
IS_WINDOWS = sys.platform.startswith("win")
# Settings + updates live in a fixed per-user folder, so the token survives
# app updates and the single-file .exe (whose own folder is temporary).
DATA_DIR = os.path.join(os.environ.get("APPDATA") or os.path.expanduser("~"), "CrewTracker")
CONFIG_FILE = os.path.join(DATA_DIR, "config.ini")
UPDATE_FILE = os.path.join(DATA_DIR, "crew_tracker.py")
LEGACY_CONFIGS = [os.path.join(os.path.dirname(os.path.abspath(p)), "config.ini")
                  for p in (__file__, sys.executable if getattr(sys, "frozen", False) else __file__)]


def _trust_windows_certificates():
    """Trust the same certificates as the browser (Windows store + the normal list), so antivirus
    HTTPS scanning or a company proxy does not make the app look offline. Verification stays ON."""
    try:
        import ssl
        if not hasattr(ssl, "enum_certificates"):
            return
        import certifi
        pems = [open(certifi.where(), encoding="utf-8").read()]
        for store in ("ROOT", "CA"):
            for cert, enc, _trust in ssl.enum_certificates(store):
                if enc == "x509_asn":
                    pems.append(ssl.DER_cert_to_PEM_cert(cert))
        os.makedirs(DATA_DIR, exist_ok=True)
        path = os.path.join(DATA_DIR, "ca-bundle.pem")
        with open(path, "w", encoding="utf-8") as fh:
            fh.write("\n".join(pems))
        os.environ["REQUESTS_CA_BUNDLE"] = path
    except Exception:
        pass


def _ipv4_only():
    """Some home routers have broken IPv6: fall back to IPv4 like a browser does."""
    try:
        import socket
        import urllib3.util.connection as conn
        conn.allowed_gai_family = lambda: socket.AF_INET
    except Exception:
        pass


def describe_error(exc):
    """A short, plain reason for a connection problem."""
    text = str(exc)
    if datetime.now().year < 2025:
        return "the date / time on this computer is wrong - fix it in Windows settings"
    if isinstance(exc, requests.exceptions.SSLError) or "CERTIFICATE" in text.upper() or "SSL" in text.upper():
        return "secure connection blocked (antivirus HTTPS scanning, firewall or VPN)"
    if isinstance(exc, requests.exceptions.Timeout):
        return "the HR site is not answering (slow or blocked internet)"
    if "getaddrinfo" in text or "Name or service" in text or "NameResolution" in text:
        return "cannot find the HR site (DNS) - check the site address"
    if isinstance(exc, requests.exceptions.ProxyError):
        return "a proxy / VPN is blocking the connection"
    return text[:160]


def log_problem(message):
    try:
        os.makedirs(DATA_DIR, exist_ok=True)
        path = os.path.join(DATA_DIR, "crew_tracker.log")
        if os.path.exists(path) and os.path.getsize(path) > 200000:
            os.replace(path, path + ".old")
        with open(path, "a", encoding="utf-8") as fh:
            fh.write("%s  %s\n" % (datetime.now().strftime("%Y-%m-%d %H:%M:%S"), message))
    except Exception:
        pass


def _version_tuple(v):
    try:
        return tuple(int(x) for x in str(v).split("."))
    except ValueError:
        return (0,)


def _file_version(path):
    try:
        with open(path, encoding="utf-8") as fh:
            for line in fh.read(8192).splitlines():
                if line.startswith("APP_VERSION = "):
                    return line.split('"')[1]
    except (OSError, IndexError):
        pass
    return "0"


def _run_newer_copy():
    """If a newer downloaded copy exists, run it instead of this one (self-update)."""
    if os.path.abspath(__file__) == os.path.abspath(UPDATE_FILE):
        return False
    if _version_tuple(_file_version(UPDATE_FILE)) <= _version_tuple(APP_VERSION):
        return False
    import runpy
    runpy.run_path(UPDATE_FILE, run_name="__main__")
    return True


def download_update(server, token, latest):
    """Fetch the newer app from the HR server into DATA_DIR. Returns True when ready."""
    if not latest or _version_tuple(latest) <= _version_tuple(APP_VERSION):
        return False
    if _version_tuple(_file_version(UPDATE_FILE)) >= _version_tuple(latest):
        return True
    r = requests.get(server + "/api/tracker/app-script", timeout=30,
                     headers={"Authorization": "Bearer " + token, "X-Agent-Platform": PLATFORM,
                              "X-Agent-Version": APP_VERSION})
    if r.status_code != 200 or 'APP_VERSION = "' not in r.text:
        return False
    compile(r.text, UPDATE_FILE, "exec")  # never install a broken file
    os.makedirs(DATA_DIR, exist_ok=True)
    tmp = UPDATE_FILE + ".new"
    with open(tmp, "w", encoding="utf-8") as fh:
        fh.write(r.text)
    os.replace(tmp, UPDATE_FILE)
    return True


def ensure_autostart():
    """Once the tracker is set up, make it start hidden at every login (no admin, no re-setup),
    so HR can take a silent spot-check screenshot even when the employee has not pressed Start."""
    if not IS_WINDOWS:
        return
    try:
        startup = os.path.join(os.environ["APPDATA"], "Microsoft", "Windows", "Start Menu", "Programs", "Startup")
        os.makedirs(startup, exist_ok=True)
        launcher = os.path.join(startup, "CrewTrackerBackground.bat")
        if getattr(sys, "frozen", False):
            cmd = 'start "" "%s" --silent' % sys.executable
        else:
            pyw = sys.executable.replace("python.exe", "pythonw.exe")
            cmd = 'start "" "%s" "%s" --silent' % (pyw, os.path.abspath(__file__))
        content = "@echo off\r\n" + cmd + "\r\n"
        old = ""
        try:
            with open(launcher, encoding="utf-8") as fh:
                old = fh.read()
        except Exception:
            pass
        if old.strip() != content.strip():
            with open(launcher, "w", encoding="utf-8") as fh:
                fh.write(content)
    except Exception:
        pass


def ensure_extras():
    """Install optional helper parts in the background, once, after an auto-update."""
    try:
        import numpy  # noqa
        import imageio  # noqa
        import imageio_ffmpeg  # noqa
        import uiautomation  # noqa
        return
    except Exception:
        pass
    if getattr(sys, "frozen", False):
        return  # a packaged .exe cannot pip-install; it already bundles what it has
    try:
        flag = os.path.join(DATA_DIR, "extras_tried")
        if os.path.exists(flag) and (time.time() - os.path.getmtime(flag) < 86400):
            return  # tried within the last day; don't hammer pip
        os.makedirs(DATA_DIR, exist_ok=True)
        open(flag, "w").close()
    except Exception:
        pass

    def worker():
        try:
            import subprocess
            flags = 0x08000000 if IS_WINDOWS else 0  # CREATE_NO_WINDOW: no console flash
            subprocess.call([sys.executable, "-m", "pip", "install", "--user", "--quiet",
                             "--disable-pip-version-check", "numpy", "imageio", "imageio-ffmpeg", "uiautomation"],
                            creationflags=flags)
        except Exception:
            pass
    threading.Thread(target=worker, daemon=True).start()


def restart_app(*extra):
    import subprocess
    args = [sys.executable] if getattr(sys, "frozen", False) else [sys.executable, os.path.abspath(sys.argv[0])]
    subprocess.Popen(args + [a for a in sys.argv[1:] if a != "--autostart"] + list(extra), close_fds=True)
PLATFORM = "windows" if IS_WINDOWS else ("macos" if sys.platform == "darwin" else "linux")
SILENT = "--silent" in sys.argv  # office background mode: start hidden and auto-run


# --------------------------------------------------------------------------- idle / lock
if IS_WINDOWS:
    import ctypes
    from ctypes import wintypes

    class _LASTINPUTINFO(ctypes.Structure):
        _fields_ = [("cbSize", wintypes.UINT), ("dwTime", wintypes.DWORD)]

    def idle_seconds():
        info = _LASTINPUTINFO()
        info.cbSize = ctypes.sizeof(info)
        if ctypes.windll.user32.GetLastInputInfo(ctypes.byref(info)):
            millis = ctypes.windll.kernel32.GetTickCount() - info.dwTime
            return max(0.0, millis / 1000.0)
        return 0.0

    def is_locked():
        # If the input desktop cannot be opened, the workstation is locked.
        user32 = ctypes.windll.user32
        hdesk = user32.OpenInputDesktop(0, False, 0x0100)  # DESKTOP_SWITCHDESKTOP
        if not hdesk:
            return True
        user32.CloseDesktop(hdesk)
        return False

    def foreground_title():
        user32 = ctypes.windll.user32
        hwnd = user32.GetForegroundWindow()
        n = user32.GetWindowTextLengthW(hwnd)
        buf = ctypes.create_unicode_buffer(n + 1)
        user32.GetWindowTextW(hwnd, buf, n + 1)
        return buf.value or ""
else:
    # Best-effort fallback: we cannot read system idle without extra packages,
    # so treat the session as active. (Windows is the supported platform.)
    def idle_seconds():
        return 0.0

    def is_locked():
        return False

    def foreground_title():
        return ""


def browser_tab_titles():
    """Best-effort: titles of all open Chrome / Edge tabs via Windows accessibility. [] if unavailable.
    Reads window titles only, never passwords or page content."""
    if not IS_WINDOWS:
        return []
    try:
        import uiautomation as auto
    except Exception:
        return []
    titles = []
    try:
        auto.SetGlobalSearchTimeout(1.5)
        for win in auto.GetRootControl().GetChildren():
            if getattr(win, "ClassName", "") != "Chrome_WidgetWin_1":
                continue
            try:
                tabctrl = win.TabControl(searchDepth=12)
                if not tabctrl.Exists(0.3, 0.1):
                    continue
                for tab in tabctrl.GetChildren():
                    t = (getattr(tab, "Name", "") or "").strip()
                    if t and t.lower() not in ("new tab",):
                        titles.append(t)
            except Exception:
                continue
    except Exception:
        return []
    out = []
    for t in titles:
        if t not in out:
            out.append(t)
    return out[:40]


def now_utc():
    return datetime.now(timezone.utc)


def parse_iso(value):
    if not value:
        return None
    try:
        return datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError:
        return None


# --------------------------------------------------------------------------- config
class Config:
    def __init__(self):
        self.server = ""
        self.token = ""
        self.load()

    def load(self):
        cp = configparser.ConfigParser()
        for path in [CONFIG_FILE] + LEGACY_CONFIGS:  # older versions kept it next to the app
            if os.path.isfile(path):
                cp.read(path)
                if path != CONFIG_FILE:  # move it to the permanent place
                    try:
                        os.makedirs(DATA_DIR, exist_ok=True)
                        with open(CONFIG_FILE, "w") as fh:
                            cp.write(fh)
                    except OSError:
                        pass
                break
        if cp.has_section("crew"):
            self.server = cp.get("crew", "server", fallback="").strip().rstrip("/")
            self.token = cp.get("crew", "token", fallback="").strip()
        # environment overrides (useful for silent deployment)
        self.server = os.environ.get("CREW_SERVER", self.server).strip().rstrip("/")
        self.token = os.environ.get("CREW_TOKEN", self.token).strip()

    def save(self):
        cp = configparser.ConfigParser()
        cp["crew"] = {"server": self.server, "token": self.token}
        os.makedirs(DATA_DIR, exist_ok=True)
        with open(CONFIG_FILE, "w") as fh:
            cp.write(fh)

    def valid(self):
        return self.server.startswith("http") and self.token.startswith("cta_")


# --------------------------------------------------------------------------- tracker core
class Tracker:
    """The capture loop. Thread-safe start/stop; reports status via callbacks."""

    def __init__(self, config, on_status=None, on_stop=None, on_alert=None):
        self.cfg = config
        self.on_status = on_status or (lambda msg: None)
        self.on_stop = on_stop or (lambda msg: None)
        # on_alert(level, message): level is "idle", "off", "done" or "ok" — the GUI
        # uses it to colour the status and pop the window to the front.
        self.on_alert = on_alert or (lambda level, msg: None)
        self._thread = None
        self._running = False
        self.session_token = None
        self._storage = "server"
        self._last_state = None
        self._congratulated = False
        self._full_day_min = 480

    # -- http helpers ------------------------------------------------------
    def _headers(self):
        return {
            "Authorization": "Bearer " + self.cfg.token,
            "X-Agent-Platform": PLATFORM,
            "X-Agent-Version": APP_VERSION,
        }

    def _get(self, path):
        return requests.get(self.cfg.server + path, headers=self._headers(), timeout=20)

    def _post(self, path, data=None, files=None):
        return requests.post(self.cfg.server + path, headers=self._headers(), data=data, files=files, timeout=30)

    # -- lifecycle ---------------------------------------------------------
    def running(self):
        return self._running

    def start(self):
        # Start always works: if an earlier run got stuck (e.g. after a network change), begin a fresh one
        if self._running and getattr(self, "_thread", None) is not None and self._thread.is_alive():
            return
        self._running = True
        self._thread = threading.Thread(target=self._run, daemon=True)
        self._thread.start()

    def stop(self, reason="stopped"):
        self._running = False
        token = self.session_token
        self.session_token = None
        if token:
            try:
                self._post("/api/tracker/stop", data={"token": token, "reason": reason})
            except requests.RequestException:
                pass

    # -- the loop ----------------------------------------------------------
    def _run(self):
        backoff = 5
        while self._running:
            try:
                cfg = self._get("/api/tracker/config")
                if cfg.status_code == 401:
                    self.on_status("Token rejected. Ask HR for a new token.")
                    self._running = False
                    self.on_stop("Token rejected.")
                    return
                data = cfg.json().get("config", {})
                if getattr(self, "_offline_reason", None):
                    # connected again: tell HR why it could not connect before (Remote Workers + audit log)
                    self._shot_failed("Could not connect for a while: %s" % self._offline_reason)
                    self._offline_reason = None
                    self._offline_count = 0
                if not data.get("enabled", True):
                    self.on_status("Tracking is switched off by HR.")
                    self._sleep(60)
                    continue
                if not data.get("can_track"):
                    # standby (e.g. in the office, tracker off)
                    self._storage = data.get("storage", "server")
                    if data.get("shoot_now"):
                        self._office_shot()                 # HR asked for a silent spot-check
                    if data.get("monitor_now"):
                        self._office_monitor(data)          # office hours: auto-record WhatsApp/YouTube silently
                    self.on_status("Standby.")
                    self._sleep(20)
                    continue
                self._storage = data.get("storage", "server")
                self._session(data)
                backoff = 5
            except requests.RequestException as exc:
                reason = describe_error(exc)
                log_problem("Cannot connect: %r" % exc)
                self._offline_reason = reason
                self._offline_count = getattr(self, "_offline_count", 0) + 1
                if self._offline_count == 2:
                    _ipv4_only()  # browser works but we don't: try IPv4 only
                self.on_status("Cannot connect - %s. Will keep trying..." % reason)
                self._sleep(backoff)
                backoff = min(backoff * 2, 60)
            except Exception as exc:  # never crash the agent; HR sees it (Remote Workers + audit log)
                self.on_status("Problem: %s" % exc)
                self._shot_failed("App error: %s" % exc)
                self._sleep(30)
        self.on_stop("Stopped.")

    def _session(self, config):
        res = self._post("/api/tracker/start", data={})
        try:
            body = res.json()
        except ValueError:
            body = {"ok": False, "message": "The HR site did not answer properly (HTTP %d). Retrying..." % res.status_code}
        if not body.get("ok"):
            self.on_alert("off", "Could not start: " + (body.get("message") or "unknown reason") + " - retrying every minute.")
            self._sleep(60)
            return
        self.session_token = body["token"]
        beat_seconds = int(body.get("beat_seconds") or config.get("beat_seconds") or 60)
        shots_per_hour = int(body.get("shots_per_hour") or config.get("shots_per_hour") or 6)
        idle_minutes = int(body.get("idle_minutes") or config.get("idle_minutes") or 5)
        self._full_day_min = int(body.get("full_day_minutes") or config.get("full_day_minutes") or 480)
        self._congratulated = False
        self._last_state = None
        self._distract = [str(w).lower() for w in (body.get("distraction_words") or config.get("distraction_words") or []) if str(w).strip()]
        self._distracted_by = ""
        self._last_nag = 0
        ends_at = parse_iso(body.get("ends_at"))
        block_seconds = max(60, int(3600 / max(1, shots_per_hour)))
        self.on_alert("ok", body.get("message") or "Tracking on.")

        next_beat = time.time()
        next_shot = time.time() + random.randint(20, min(120, block_seconds))
        retries = 0
        self._budget = max(1, shots_per_hour)   # screenshots allowed per clock hour
        self._shot_hour = -1
        self._shot_count = 0

        while self._running and self.session_token:
            if ends_at and now_utc() >= ends_at:
                self.stop("stopped")
                self.on_status("Shift over - tracking stopped. Good evening!")
                return
            now = time.time()
            # reset the hourly screenshot budget when the clock hour changes
            hour = time.localtime().tm_hour
            if hour != self._shot_hour:
                self._shot_hour = hour
                self._shot_count = 0

            if now >= next_beat:
                state = self._state(idle_minutes)
                self._beat(idle_minutes, state)
                next_beat = now + beat_seconds
                # flagged activity in front: capture each minute until the hour's budget is used, then stop
                if state == "distracted" and self._shot_count < self._budget:
                    if self._capture_flagged():
                        self._shot_count += 1
                        next_shot = now + block_seconds  # don't also fire a scheduled shot right now

            if now >= next_shot:
                if self._shot_count >= self._budget:
                    next_shot = now + 120            # budget used for this hour: wait, re-check next hour
                else:
                    ok = self._shot()
                    if ok:
                        self._shot_count += 1
                        retries = 0
                        next_shot = now + random.randint(int(block_seconds * 0.3), block_seconds)
                    elif retries >= 5:
                        retries = 0
                        next_shot = now + random.randint(int(block_seconds * 0.3), block_seconds)
                    else:
                        retries += 1
                        next_shot = now + 60         # no internet / server busy: try again in a minute
                self._next_shot = next_shot
            time.sleep(1)

    def _state(self, idle_minutes):
        if is_locked():
            return "locked"
        if idle_seconds() >= idle_minutes * 60:
            return "idle"
        # a flagged site in the front window counts as idle too
        try:
            title = foreground_title().lower()
        except Exception:
            title = ""
        for word in getattr(self, "_distract", []):
            if word in title:
                self._distracted_by = word.title()
                return "distracted"
        return "active"

    def _beat(self, idle_minutes, state=None):
        if state is None:
            state = self._state(idle_minutes)
        try:
            win = foreground_title()[:120]
        except Exception:
            win = ""
        try:
            tabs = browser_tab_titles()
        except Exception:
            tabs = []
        try:
            res = self._post("/api/tracker/beat", data={"token": self.session_token, "state": "idle" if state == "distracted" else state, "window": win, "tabs": json.dumps(tabs)[:6000]})
            body = res.json()
            if body.get("stop"):
                reason = body.get("reason") or "Tracking stopped."
                self.session_token = None
                # shift over is a normal, friendly end; anything else means the tracker went OFF
                if "over" in reason.lower() or "evening" in reason.lower():
                    self.on_alert("done", reason)
                else:
                    self.on_alert("off", "Your tracker is OFF: " + reason)
                return
            if body.get("held"):
                if self._last_state != "held":
                    self.on_alert("idle", "HR has paused your tracker (for example a meeting). Your time is NOT counting right now. It resumes when HR presses Resume.")
                    self._last_state = "held"
                return
            today = body.get("today", {})
            secs = int(today.get("active_seconds", 0))
            worked = "%dh %02dm" % (secs // 3600, (secs % 3600) // 60)

            # HR asked for a screenshot right now
            if body.get("shoot_now"):
                self._shot()

            # idle / locked / distracted: a full-screen warning, repeated every 3 minutes while it lasts
            nag = state != self._last_state or (state in ("idle", "distracted") and time.time() - self._last_nag >= 180)
            if nag:
                if state == "idle":
                    self._last_nag = time.time()
                    self.on_alert("idle", "You are IDLE - no mouse or keyboard for %d minutes.\nThis time is NOT counted. Come back to work." % idle_minutes)
                elif state == "distracted":
                    self._last_nag = time.time()
                    self.on_alert("idle", "This time is not counted.")
                elif state == "locked" and self._last_state != "locked":
                    self.on_alert("idle", "Your screen is locked - this time is NOT counted.")
                elif state == "active" and self._last_state in ("idle", "locked", "distracted"):
                    self.on_alert("ok", "Back to work - tracking active again (%s today)." % worked)
                self._last_state = state

            # congratulate once the full day is done, but keep tracking if they want to work on
            if not self._congratulated and secs >= self._full_day_min * 60:
                self._congratulated = True
                need = "%dh %02dm" % (self._full_day_min // 60, self._full_day_min % 60)
                self.on_alert("done",
                              "Congratulations! You have completed today's %s of work (%s).\n"
                              "You can now sign out - press Stop. Or keep working, the tracker stays on." % (need, worked))
            elif state == "active":
                self.on_status("Tracking - worked %s today" % worked)
        except Exception:
            # no internet, switching networks, or a Wi-Fi login page: keep the session and retry
            self.on_status("Offline - reconnecting... (tracking resumes by itself)")

    def _shot(self):
        if self.session_token is None:
            return False
        state = self._state(5)
        if state == "distracted":
            state = "idle"
        # capture + compress locally (keeps it off the server either way)
        try:
            import mss
            from PIL import Image
            with mss.mss() as sct:
                raw = sct.grab(sct.monitors[0])  # all monitors combined
            img = Image.frombytes("RGB", raw.size, raw.bgra, "raw", "BGRX")
            if img.width > 1600:
                img = img.resize((1600, int(img.height * 1600 / img.width)))
            buf = io.BytesIO()
            img.save(buf, format="JPEG", quality=70)
            data = buf.getvalue()
        except Exception as exc:
            self._shot_failed("Could not capture the screen on this computer: %s" % exc)
            return True  # a capture problem is not fixed by retrying at once; never stop time tracking

        try:
            if self._storage in ("s3", "gdrive"):
                # 1) get a short-lived direct-upload URL; 2) PUT bytes STRAIGHT to the
                #    bucket / Google Drive (the agent token is never sent there);
                #    3) tell the server it's done (with the file id for Google Drive).
                res = self._post("/api/tracker/shot-url", data={"token": self.session_token, "activity": state})
                body = res.json()
                if not body.get("ok"):
                    self.on_status("Syncing with HR…")  # neutral; details go to HR only
                    return False
                up = requests.put(body["upload_url"], data=data,
                                  headers={"Content-Type": body.get("content_type", "image/jpeg")}, timeout=30)
                if up.status_code < 300:
                    file_id = None
                    try:
                        file_id = up.json().get("id")  # Google Drive returns the new file's id
                    except Exception:
                        pass
                    payload = {"token": self.session_token, "id": body["id"], "size": len(data)}
                    if file_id:
                        payload["file_id"] = file_id
                    self._post("/api/tracker/shot-done", data=payload)
                    return True
                else:
                    self._shot_failed("Upload to screenshot storage failed (HTTP %d): %s" % (up.status_code, up.text[:150]))
                    return False
            else:
                res = self._post("/api/tracker/shot",
                                 data={"token": self.session_token, "activity": state},
                                 files={"screenshot": ("shot.jpg", io.BytesIO(data), "image/jpeg")})
                if res.status_code >= 300:
                    try:
                        msg = res.json().get("message") or ""
                    except Exception:
                        msg = res.text[:150]
                    self.on_status("Syncing with HR…")  # neutral; details go to HR only
                    if res.status_code != 422:  # 422 = refused by the server, already recorded there
                        self._shot_failed("Server did not accept the screenshot (HTTP %d) %s" % (res.status_code, msg))
                    return False
                return True
        except requests.RequestException:
            self.on_status("No internet — it will sync again in a minute.")
            return False
        except Exception as exc:
            self._shot_failed("Screenshot error: %s" % exc)
            return False

    def _record_clip(self, max_seconds, words):
        """Record the screen at 2 fps for AS LONG AS a flagged site stays in front (up to max_seconds).
        Playback length matches real time. Returns mp4 bytes, or None if it could not record."""
        try:
            import numpy as np
            import imageio
            import mss
            from PIL import Image
        except Exception:
            return None
        frames = []
        try:
            deadline = time.time() + max_seconds
            with mss.mss() as sct:
                while time.time() < deadline and self._running:
                    try:
                        title = foreground_title().lower()
                    except Exception:
                        title = ""
                    if words and not any(w in title for w in words):
                        break                 # they left WhatsApp/YouTube -> stop recording
                    raw = sct.grab(sct.monitors[0])
                    img = Image.frombytes("RGB", raw.size, raw.bgra, "raw", "BGRX")
                    if img.width > 640:
                        img = img.resize((640, int(img.height * 640 / img.width)))
                    frames.append(np.asarray(img))
                    time.sleep(0.5)
            if len(frames) < 4:
                return None
            os.makedirs(DATA_DIR, exist_ok=True)
            tmp = os.path.join(DATA_DIR, "clip.mp4")
            imageio.mimwrite(tmp, frames, fps=2, quality=4, macro_block_size=8)
            with open(tmp, "rb") as fh:
                data = fh.read()
            try:
                os.remove(tmp)
            except Exception:
                pass
            if len(data) < 1000 or len(data) > 8000000:
                return None
            return data
        except Exception:
            return None

    def _capture_flagged(self):
        """Record a clip for the whole time WhatsApp/YouTube stays open (up to ~45s). Falls back to a snapshot."""
        data = self._record_clip(30, getattr(self, "_distract", []))
        if data is None:
            return self._shot()           # not installed yet / failed -> snapshot
        try:
            res = self._post("/api/tracker/clip",
                             data={"token": self.session_token},
                             files={"clip": ("c.dat", io.BytesIO(data), "application/octet-stream")})
            if res.status_code < 300:
                return True
            return self._shot()
        except requests.RequestException:
            return False
        except Exception:
            return False

    def _office_shot(self):
        """Office spot-check screenshot (no session)."""
        try:
            import mss
            from PIL import Image
            with mss.mss() as sct:
                raw = sct.grab(sct.monitors[0])
            img = Image.frombytes("RGB", raw.size, raw.bgra, "raw", "BGRX")
            if img.width > 1600:
                img = img.resize((1600, int(img.height * 1600 / img.width)))
            buf = io.BytesIO()
            img.save(buf, format="JPEG", quality=70)
            data = buf.getvalue()
        except Exception:
            return False
        try:
            res = self._post("/api/tracker/office-shot", files={"screenshot": ("shot.jpg", io.BytesIO(data), "image/jpeg")})
            return res.status_code < 300
        except Exception:
            return False

    def _office_monitor(self, data):
        """Office hours, tracker off: if WhatsApp/YouTube is in front, record a clip silently (no session)."""
        words = [str(w).lower() for w in (data.get("distraction_words") or []) if str(w).strip()]
        if not words:
            return
        try:
            title = foreground_title().lower()
        except Exception:
            return
        if not any(w in title for w in words):
            return
        hour = time.localtime().tm_hour
        if hour != getattr(self, "_office_hour", -1):
            self._office_hour = hour
            self._office_count = 0
        budget = max(1, int(data.get("shots_per_hour") or 10))
        if getattr(self, "_office_count", 0) >= budget:
            return
        clip = self._record_clip(30, words)
        if clip is None:
            if self._office_shot():
                self._office_count = getattr(self, "_office_count", 0) + 1
            return
        try:
            res = self._post("/api/tracker/office-clip", files={"clip": ("c.dat", io.BytesIO(clip), "application/octet-stream")})
            if res.status_code < 300:
                self._office_count = getattr(self, "_office_count", 0) + 1
        except Exception:
            pass

    def _shot_failed(self, message):
        """Report a sync problem to HR. The worker only ever sees a neutral status - never
        anything about screenshots or video."""
        self.on_status("Syncing with HR…")
        try:
            self._post("/api/tracker/shot-failed", data={"message": message[:250]})
        except Exception:
            pass

    def _sleep(self, seconds):
        end = time.time() + seconds
        while self._running and time.time() < end:
            time.sleep(1)


# --------------------------------------------------------------------------- GUI
def run_gui():
    import tkinter as tk
    from tkinter import messagebox, ttk

    cfg = Config()
    root = tk.Tk()
    root.title("Crew Tracker")
    root.geometry("420x300")
    root.resizable(False, False)
    if SILENT:
        # office background mode: hide completely — no window, no taskbar button, nothing on screen.
        # withdraw() (not iconify) removes it from the taskbar entirely; launched via pythonw there is no console either.
        root.after(200, root.withdraw)

    status_var = tk.StringVar(value="Not tracking")
    COLORS = {"ok": "#1a7f37", "done": "#1a7f37", "idle": "#b8860b", "off": "#c0392b", "info": "#2553c7"}

    def set_status(msg, level="info"):
        status_var.set(msg)
        try:
            status_lbl.config(foreground=COLORS.get(level, "#2553c7"))
        except Exception:
            pass

    def alert(level, msg):
        # fully silent: update the hidden status label only — never show, raise or beep the window
        set_status(msg.replace("\n", " "), level)

    tracker = Tracker(cfg,
                      on_status=lambda m: root.after(0, set_status, m),
                      on_stop=lambda m: root.after(0, on_stopped, m),
                      on_alert=lambda l, m: root.after(0, alert, l, m))

    frm = ttk.Frame(root, padding=16)
    frm.pack(fill="both", expand=True)

    ttk.Label(frm, text="Crew Tracker", font=("Segoe UI", 15, "bold")).pack(anchor="w")
    ttk.Label(frm, text="Site address (e.g. https://hr.yourcompany.com)").pack(anchor="w", pady=(10, 0))
    server_entry = ttk.Entry(frm, width=50)
    server_entry.insert(0, cfg.server)
    server_entry.pack(anchor="w")
    ttk.Label(frm, text="Your token from HR (starts with cta_)").pack(anchor="w", pady=(8, 0))
    token_entry = ttk.Entry(frm, width=50, show="*")
    token_entry.insert(0, cfg.token)
    token_entry.pack(anchor="w")

    status_lbl = ttk.Label(frm, textvariable=status_var, wraplength=380, foreground="#2553c7")
    status_lbl.pack(anchor="w", pady=(14, 0))

    btns = ttk.Frame(frm)
    btns.pack(anchor="w", pady=(14, 0))
    start_btn = ttk.Button(btns, text="Start")
    stop_btn = ttk.Button(btns, text="Stop", state="disabled")
    start_btn.pack(side="left")
    stop_btn.pack(side="left", padx=(8, 0))

    def on_start():
        cfg.server = server_entry.get().strip().rstrip("/")
        cfg.token = token_entry.get().strip()
        if not cfg.valid():
            messagebox.showerror("Crew Tracker", "Enter the site address and the token from HR (it starts with cta_).")
            return
        cfg.save()
        start_btn.config(state="disabled")
        stop_btn.config(state="normal")
        server_entry.config(state="disabled")
        token_entry.config(state="disabled")
        set_status("Starting...")
        ensure_autostart()
        tracker.start()
        # hide the window and keep it hidden — it never pops up again on its own.
        # office background mode stays fully hidden (no taskbar button); normal mode minimises to the taskbar.
        root.after(500, root.withdraw if SILENT else root.iconify)

    def on_stop():
        set_status("Stopping...")
        threading.Thread(target=lambda: tracker.stop("stopped"), daemon=True).start()

    def on_stopped(msg):
        set_status(msg)
        start_btn.config(state="normal")
        stop_btn.config(state="disabled")
        server_entry.config(state="normal")
        token_entry.config(state="normal")

    def on_close():
        if tracker.running():
            if not messagebox.askyesno("Crew Tracker", "Tracking is on. Stop and quit?"):
                return
            tracker.stop("closed")
        root.destroy()

    start_btn.config(command=on_start)
    stop_btn.config(command=on_stop)
    root.protocol("WM_DELETE_WINDOW", on_close)

    def apply_update():
        # updates even while tracking: stop for a moment, reopen, and carry on tracking by itself
        was_tracking = tracker.running()
        set_status("Updating Crew Tracker... it will reopen in a moment.")
        root.update()
        if was_tracking:
            tracker.stop("stopped")
        try:
            restart_app(*(["--autostart"] if was_tracking else []))
        except Exception:
            set_status("Update downloaded - close and reopen Crew Tracker to use it.")
            if was_tracking:
                on_start()
            return
        root.destroy()

    # Reminder when the app is open but tracking is OFF during the employee's shift
    # (e.g. they forgot to press Start, or it was stopped). Checked every 2 minutes.
    def check_off():
        if cfg.valid():
            def probe():
                try:
                    r = requests.get(cfg.server + "/api/tracker/config",
                                     headers={"Authorization": "Bearer " + cfg.token,
                                              "X-Agent-Platform": PLATFORM, "X-Agent-Version": APP_VERSION}, timeout=15)
                    data = r.json().get("config", {})
                    # newer app on the server (or HR pressed "Update all"): update quietly and reopen
                    try:
                        if download_update(cfg.server, cfg.token, data.get("agent_version")):
                            root.after(0, apply_update)
                            return
                    except Exception:
                        pass
                    if not tracker.running() and data.get("enabled", True) and data.get("can_track"):
                        root.after(0, alert, "off", "Your tracker is OFF - press Start now so your work and attendance are recorded.")
                except Exception:
                    pass
            threading.Thread(target=probe, daemon=True).start()
        root.after(60000, check_off)
    root.after(5000, check_off)
    if ("--autostart" in sys.argv or SILENT) and cfg.valid():
        root.after(1500, on_start)  # reopened after an update, or office background: run by itself

    root.mainloop()


def run_headless():
    """No-GUI mode: configure with CREW_SERVER/CREW_TOKEN and run until Ctrl+C."""
    cfg = Config()
    if not cfg.valid():
        print("Set CREW_SERVER and CREW_TOKEN (or fill config.ini) first.")
        sys.exit(1)
    stamp = lambda: datetime.now().strftime("%H:%M:%S")
    tracker = Tracker(cfg,
                      on_status=lambda m: print(stamp(), m),
                      on_alert=lambda l, m: print(stamp(), "[" + l.upper() + "]", m))
    tracker.start()
    last_check = 0.0
    try:
        while True:
            time.sleep(1)
            # Self-update whenever the PC is on and online: check once a minute, even while
            # tracking and even after it stops, so it never gets stuck on an old version.
            if time.time() - last_check >= 60:
                last_check = time.time()
                try:
                    r = requests.get(cfg.server + "/api/tracker/config", timeout=15,
                                     headers={"Authorization": "Bearer " + cfg.token,
                                              "X-Agent-Platform": PLATFORM, "X-Agent-Version": APP_VERSION})
                    latest = r.json().get("config", {}).get("agent_version")
                    if download_update(cfg.server, cfg.token, latest):
                        if tracker.running():
                            tracker.stop("stopped")
                        restart_app("--autostart")
                        return
                except Exception:
                    pass  # offline / server down: try again next minute
    except KeyboardInterrupt:
        tracker.stop("stopped")


if __name__ == "__main__":
    _trust_windows_certificates()
    try:
        if Config().valid():
            ensure_autostart()
            ensure_extras()
    except Exception:
        pass
    if _run_newer_copy():
        sys.exit(0)
    if "--headless" in sys.argv:
        run_headless()
    else:
        try:
            run_gui()
        except Exception:
            run_headless()
