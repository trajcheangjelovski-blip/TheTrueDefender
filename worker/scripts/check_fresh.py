#!/usr/bin/env python3
"""Cheap pre-check for the news poller: is there a fresh, non-duplicate source
story waiting? Exits 0 if yes (worth launching the Claude writer), 1 if not.

Uses only the publish API (ttd.py sources/recent) + the RSS feeds — NO Claude,
so it is cheap to run every few minutes. Deliberately conservative: when in
doubt it reports fresh, because a wasted writer run is cheaper than missing news.
"""
import html
import json
import re
import subprocess
import sys
import urllib.request
from datetime import datetime, timedelta, timezone
from email.utils import parsedate_to_datetime

REPO = r"C:\Users\Angjelovski\TheTrueDefender"
TTD = r"worker\scripts\ttd.py"
UA = "TheTrueDefender-Worker/1.0 (+https://thetruedefender.news)"
MAX_ITEMS_PER_FEED = 10
MAX_AGE_DAYS = 2
COOLDOWN_MINUTES = 15  # at most one new post per this many minutes (rate throttle)
DAILY_POST_CAP = 0     # no daily ceiling: post once per COOLDOWN_MINUTES whenever news is fresh (0 = no cap)


def run_ttd(args):
    out = subprocess.run(
        [sys.executable, TTD, *args],
        cwd=REPO, capture_output=True, text=True, timeout=90,
    )
    return json.loads(out.stdout)


def norm(url):
    if not url:
        return ""
    u = url.strip().lower()
    u = re.sub(r"^https?://", "", u)
    u = re.sub(r"^www\.", "", u)
    u = u.split("?")[0].split("#")[0].rstrip("/")
    return u


def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=20) as r:
        return r.read().decode("utf-8", "replace")


def feed_items(xml):
    out = []
    for it in re.findall(r"<item>(.*?)</item>", xml, re.S):
        link = re.search(r"<link>(.*?)</link>", it, re.S)
        guid = re.search(r"<guid[^>]*>(.*?)</guid>", it, re.S)
        url = (link.group(1) if link else (guid.group(1) if guid else "")).strip()
        pub = re.search(r"<pubDate>(.*?)</pubDate>", it, re.S)
        out.append((html.unescape(url), pub.group(1).strip() if pub else None))
    return out


def parse_iso(s):
    if not s:
        return None
    try:
        dt = datetime.fromisoformat(str(s).replace("Z", "+00:00"))
        return dt if dt.tzinfo else dt.replace(tzinfo=timezone.utc)
    except Exception:
        return None


def is_recent(pubdate):
    if not pubdate:
        return True  # undated -> don't exclude
    try:
        dt = parsedate_to_datetime(pubdate)
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return (datetime.now(timezone.utc) - dt) <= timedelta(days=MAX_AGE_DAYS)
    except Exception:
        return True


def main():
    try:
        sources = run_ttd(["sources"]).get("sources", [])
        recent_posts = run_ttd(["recent", "--limit", "200"]).get("posts", [])
    except Exception as e:
        print(f"CHECK_ERROR {e}")
        return 1  # fail closed: skip the cycle rather than spam the writer

    # Daily cap: stop spending the writer once the day's news quota is met. Uses
    # the site's own count (/api/plan published_today), which is the New York
    # editorial day — the same window the site's daily cap uses. This is the main
    # control against burning through the account; the writer never launches once
    # the cap is reached, so no credits are spent until the next editorial day.
    if DAILY_POST_CAP > 0:
        try:
            published_today = run_ttd(["plan"]).get("published_today")
        except Exception:
            published_today = None
        if isinstance(published_today, int) and published_today >= DAILY_POST_CAP:
            print(f"DAILYCAP {published_today}/{DAILY_POST_CAP} posts today - done")
            return 1

    # Throttle: at most one new post per COOLDOWN_MINUTES. The poller still runs
    # every few minutes so breaking news is found fast, but we do NOT launch the
    # (expensive) Claude writer until the gap since the most recent published post
    # has passed. This is the main cost + volume control.
    newest = max(
        (dt for p in recent_posts if (dt := parse_iso(p.get("published_at")))),
        default=None,
    )
    if newest is not None:
        age_min = (datetime.now(timezone.utc) - newest).total_seconds() / 60
        if age_min < COOLDOWN_MINUTES:
            print(f"COOLDOWN last post {age_min:.1f}m ago (limit {COOLDOWN_MINUTES}m)")
            return 1

    published = {norm(p.get("source_url")) for p in recent_posts}

    for s in sources:
        try:
            items = feed_items(fetch(s["feed_url"]))
        except Exception:
            continue
        for url, pub in items[:MAX_ITEMS_PER_FEED]:
            if not url or not is_recent(pub):
                continue
            if norm(url) not in published:
                print(f"FRESH {s.get('category', '?')} {url}")
                return 0
    print("NONE")
    return 1


if __name__ == "__main__":
    sys.exit(main())
