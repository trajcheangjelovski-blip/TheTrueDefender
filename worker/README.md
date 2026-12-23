# TheTrueDefender desktop worker

The 24/7 "newsroom brain". It runs **Claude Code** on an always-on desktop and,
on a schedule, scans the site's news feeds, researches a fresh story, writes it
under the site's editorial policy, fact-checks it, optimizes SEO, makes a local
image, and **publishes it to the live site through the publish API**
(`pulse/PUBLISH_API.md`). It also writes the daily opinion column and the daily
quiz.

The worker only makes **outbound HTTPS** calls to the site — nothing connects
back into the desktop, so no tunnel or port-forwarding is needed.

```
desktop (Claude Code + ttd-editor skill + local image model)
      │  research + write + fact-check + SEO + image
      ▼  POST https://yourdomain.com/api/publish   (bearer token)
site on Hetzner  ──►  PublishGate re-checks  ──►  live article
```

## Prerequisites (on the desktop)

- **Claude Code** installed and signed in.
- **Python 3** (used by the two helper scripts; standard library only).
- A clone of this repo (the worker reads `pulse/resources/editorial/policy.md`).
- A **local image generator** for article images — Automatic1111 / ComfyUI /
  SD.Next, or an OpenAI-compatible local images server. *Ollama cannot generate
  images; it is a text model server.* Optional — without it, articles use the
  source photo or the category icon.

## Setup

1. **Server side:** set `PUBLISH_API_TOKEN` (and optionally `PUBLISH_API_MIN_SEO=80`)
   in the site's `.env` and restart it. Generate a token with:
   ```bash
   php -r "echo bin2hex(random_bytes(32)).PHP_EOL;"
   ```
2. **Desktop side:** copy the config and fill it in:
   ```bash
   cp worker/config.example.env worker/.env
   # edit worker/.env: TTD_SITE_URL, TTD_TOKEN (same token), image backend
   ```
3. **Install the skill** so Claude Code can run it: copy the skill folder into the
   repo's Claude config on the desktop:
   ```
   worker/skill/  ->  .claude/skills/ttd-editor/
   ```
   (`.claude/` is git-ignored, so this stays local to the desktop.)
4. **Smoke test the link:**
   ```bash
   python worker/scripts/ttd.py health      # expect ok: true
   python worker/scripts/ttd.py plan        # today's slots
   ```

## Running it

One news story (run from the repo root so the paths resolve):

```bash
claude -p "Use the ttd-editor skill in mode: news"
```

Daily opinion column / daily quiz:

```bash
claude -p "Use the ttd-editor skill in mode: opinion"
claude -p "Use the ttd-editor skill in mode: quiz"
```

## Scheduling 24/7

**Windows (Task Scheduler)** — create three tasks (Action → *Start a program*),
each running from the repo folder ("Start in"):

| Task | Trigger | Program / arguments |
|---|---|---|
| News | Every **15 min** | `claude` · `-p "Use the ttd-editor skill in mode: news"` |
| Opinion | Daily **11:00** | `claude` · `-p "Use the ttd-editor skill in mode: opinion"` |
| Quiz | Daily **08:20** | `claude` · `-p "Use the ttd-editor skill in mode: quiz"` |

Tick *"Run whether user is logged on or not"* and *"Wake the computer to run"*.

**macOS/Linux (cron):**
```
*/15 * * * *  cd /path/to/TheTrueDefender && claude -p "Use the ttd-editor skill in mode: news"
0 11 * * *    cd /path/to/TheTrueDefender && claude -p "Use the ttd-editor skill in mode: opinion"
20 8 * * *    cd /path/to/TheTrueDefender && claude -p "Use the ttd-editor skill in mode: quiz"
```

Keep the desktop **awake 24/7**: disable sleep/hibernate (Windows: *Settings →
Power → Screen & sleep → Sleep = Never*) and let the machine start on boot.

## Important: don't run two newsrooms at once

The site has its own in-house OpenAI pipeline (the `scheduler` service +
`OPENAI_API_KEY` / Brave key). If you want **this desktop worker to be the only
brain** (the plan), leave the site's `OPENAI_API_KEY` and web-search key **unset**
— the in-house synthesis/promotion stays idle and only the serving site + publish
API run. Otherwise both would publish and you'd pay for OpenAI too.

Optionally let the site enforce the daily cap on API publishes as a backstop:
set the admin setting `publish_api_respect_cap = 1` (the worker already self-paces
via `/api/plan`).
