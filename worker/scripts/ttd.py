#!/usr/bin/env python3
"""TheTrueDefender worker ↔ site client (stdlib only, Windows/macOS/Linux).

Talks to the publish API built into the site (see pulse/PUBLISH_API.md). The
editorial skill calls these subcommands; each prints the JSON response and exits
non-zero on an HTTP error so the agent can react.

Config comes from the environment (a .env next to this repo is loaded if present):
  TTD_SITE_URL   e.g. https://yourdomain.com   (required)
  TTD_TOKEN      the PUBLISH_API_TOKEN bearer   (required)

Usage:
  python ttd.py health
  python ttd.py plan
  python ttd.py recent [--limit 50]
  python ttd.py sources
  python ttd.py quiz-stories
  python ttd.py publish article.json
  python ttd.py quiz quiz.json
"""
import json
import os
import sys
import urllib.error
import urllib.request


def _load_dotenv() -> None:
    """Load KEY=VALUE lines from a .env in this dir or its parents (no deps)."""
    here = os.path.dirname(os.path.abspath(__file__))
    for _ in range(4):
        path = os.path.join(here, ".env")
        if os.path.isfile(path):
            with open(path, encoding="utf-8") as fh:
                for line in fh:
                    line = line.strip()
                    if not line or line.startswith("#") or "=" not in line:
                        continue
                    k, v = line.split("=", 1)
                    os.environ.setdefault(k.strip(), v.strip().strip('"').strip("'"))
            return
        here = os.path.dirname(here)


def _cfg():
    base = os.environ.get("TTD_SITE_URL", "").rstrip("/")
    token = os.environ.get("TTD_TOKEN", "")
    if not base or not token:
        sys.exit("TTD_SITE_URL and TTD_TOKEN must be set (env or worker/.env).")
    return base, token


def _request(method: str, path: str, body=None):
    base, token = _cfg()
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(base + path, data=data, method=method)
    req.add_header("Authorization", f"Bearer {token}")
    req.add_header("Accept", "application/json")
    # Browser-like User-Agent: Cloudflare now returns Error 1010 ("browser
    # signature banned") to both the default Python-urllib UA and the old
    # "TheTrueDefender-Worker/1.0" UA. A real browser UA string gets the worker's
    # API calls through the edge. If Cloudflare ever blocks on TLS/JA3 fingerprint
    # instead, this is not enough and the fix is a WAF allow rule for /api/*.
    req.add_header(
        "User-Agent",
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
        "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36",
    )
    if data is not None:
        req.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(req, timeout=120) as resp:
            return resp.status, json.loads(resp.read().decode() or "{}")
    except urllib.error.HTTPError as e:
        try:
            payload = json.loads(e.read().decode() or "{}")
        except Exception:
            payload = {"error": str(e)}
        return e.code, payload
    except urllib.error.URLError as e:
        sys.exit(f"Cannot reach {base}: {e}")


def _read_json_arg(i: int):
    if len(sys.argv) <= i:
        sys.exit("Expected a JSON file path argument.")
    with open(sys.argv[i], encoding="utf-8") as fh:
        return json.load(fh)


def _opt(flag: str, default):
    if flag in sys.argv:
        return sys.argv[sys.argv.index(flag) + 1]
    return default


def main() -> int:
    _load_dotenv()
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    cmd = sys.argv[1]

    if cmd == "health":
        status, body = _request("GET", "/api/health")
    elif cmd == "plan":
        status, body = _request("GET", "/api/plan")
    elif cmd == "recent":
        status, body = _request("GET", f"/api/recent?limit={_opt('--limit', '50')}")
    elif cmd == "sources":
        status, body = _request("GET", "/api/sources")
    elif cmd == "quiz-stories":
        status, body = _request("GET", "/api/quiz/stories")
    elif cmd == "publish":
        status, body = _request("POST", "/api/publish", _read_json_arg(2))
    elif cmd == "quiz":
        status, body = _request("POST", "/api/quiz", _read_json_arg(2))
    else:
        sys.exit(f"Unknown command: {cmd}\n{__doc__}")

    print(json.dumps(body, indent=2, ensure_ascii=False))
    return 0 if 200 <= status < 300 else 1


if __name__ == "__main__":
    raise SystemExit(main())
