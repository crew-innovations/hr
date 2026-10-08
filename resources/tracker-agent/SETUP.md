# Crew Tracker — desktop time tracker

Crew Tracker records your working time, keyboard/mouse activity and occasional
screenshots **on your own computer** and sends them to Crew HR. It replaces the
old in-browser screen-share tracker and is far lighter on the server.

It only talks to your company's Crew HR site over HTTPS, using a personal token
HR gives you. Nobody else can track as you unless they have that token, so keep
it secret.

## What it does

- Your **first Start of the day is your sign-in** (late after the usual grace
  time, just like the office). Tracking runs only during your shift and stops by
  itself at the end.
- A **heartbeat** every minute reports whether the keyboard/mouse were used.
  Time with no input for a few minutes, or while the screen is locked, does
  **not** count.
- A **screenshot** is taken at a random moment in each block and uploaded. HR can
  see them for a short while; they are deleted automatically after ~48 hours.
- The 1 PM–2 PM break (or your shift's break) is never tracked and has no
  screenshots.
- At the end of the day the hours worked decide your attendance: enough active
  hours = Present, about half = Half Day Absent, too little = Absent.

The app also keeps you informed while it runs:
- If the tracker is **OFF** during your shift, it turns red and pops up to remind
  you to press **Start**.
- If you go **idle** (no keyboard/mouse) or lock the screen, it warns you that the
  time is **not** being counted.
- When you reach your **full day** (e.g. 8 hours), it congratulates you — your
  shift is done. You can stop, or **keep working**; the tracker stays on.

## Install (simple way — needs Python)

1. Install **Python 3.9+** from <https://python.org> and tick **“Add Python to
   PATH”** during setup.
2. Unzip this folder somewhere, e.g. `C:\CrewTracker`.
3. Double-click **install.bat** once (installs three small packages).
4. Double-click **run.bat**. In the window:
   - **Site address**: the Crew HR address HR gave you (e.g.
     `https://hr.yourcompany.com`).
   - **Token**: the token from HR (starts with `cta_`).
   - Press **Start**. Minimise the window and work normally.

Your details are remembered, so next time just run it and press **Start**.

## Install (no Python — single .exe)

On one Windows machine with Python, run **build_exe.bat**. It produces
`dist\CrewTracker.exe`. Share that single file with the team; they just run it,
enter the site address and token, and press Start.

### Start automatically at login (optional)

Press `Win+R`, type `shell:startup`, Enter, and drop a shortcut to
`run.bat` (or `CrewTracker.exe`) into the folder that opens.

## Where do I get my token?

Ask HR. In Crew HR they open **Remote workers → Set up app** next to your name;
the token is shown once. If you ever think it leaked, ask HR for a new one — the
old one stops working immediately.

## Troubleshooting

- **“Token rejected”** — the token is wrong or was replaced. Get a new one from HR.
- **“Not in your shift right now.”** — tracking only runs during your shift hours.
- **Nothing happens / offline** — check your internet and the site address
  (no trailing slash). The app keeps retrying on its own.
- It is safe to close the app at the end of the day; your time is already saved.
