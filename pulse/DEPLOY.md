# Deploying The Daily Pulse to Hetzner

A complete, containerized deploy: PHP-FPM app, Caddy (automatic HTTPS), PostgreSQL,
Redis, a queue worker, and the scheduler — all via Docker Compose.

## 1. DNS

Point your domain's **A record** at your Hetzner server's IPv4 address (and an
**AAAA** record at its IPv6 if you have one). Wait for it to resolve before step 6
so Caddy can obtain a Let's Encrypt certificate.

## 2. Server (Ubuntu 24.04)

SSH in as root (or a sudo user) and install Docker:

```bash
curl -fsSL https://get.docker.com | sh
```

Open the firewall for web + SSH (Hetzner Cloud Firewall or ufw):

```bash
ufw allow 22 && ufw allow 80 && ufw allow 443 && ufw enable
```

## 3. Get the code

Clone the repo; the Laravel app lives in the `pulse/` subfolder (all Docker
commands run from there):

```bash
git clone https://github.com/trajcheangjelovski-blip/TheTrueDefender.git /opt/ttd
cd /opt/ttd/pulse
```

## 4. Configure

```bash
cp .env.production.example .env
nano .env      # set APP_DOMAIN, TLS_EMAIL, APP_URL, DB_PASSWORD,
               # OPENAI_API_KEY, VAPID_* , mail — everything marked to fill in
```

Generate an app key and paste it into `.env` as `APP_KEY=`:

```bash
docker compose run --rm app php artisan key:generate --show
```

(Generate VAPID keys the same way if you didn't reuse the dev ones — command is in
`.env.production.example`.)

## 5. Build & launch

```bash
docker compose build
docker compose up -d
```

On first boot the app container installs dependencies, waits for Postgres, runs
migrations, links storage, and caches config. Watch it come up:

```bash
docker compose logs -f app
```

## 6. Seed & create your admin

```bash
docker compose exec app php artisan db:seed --force        # categories + demo content (optional)
docker compose exec app php artisan make:filament-user     # your admin login
```

Visit **https://yourdomain.com** (site) and **https://yourdomain.com/admin** (dashboard).
Caddy fetches the TLS certificate automatically on first request.

## 7. What's running

| Service     | Role                                                            |
|-------------|----------------------------------------------------------------|
| `web`       | Caddy — HTTPS, static files, proxies PHP                        |
| `app`       | PHP-FPM — the site + admin                                      |
| `db`        | PostgreSQL (data in the `pgdata` volume)                        |
| `redis`     | cache, queues, sessions                                         |
| `queue`     | processes web-push, social posts, and SEO jobs                  |
| `ingest-worker` | 3 replicas; ingest feeds in parallel (one `IngestSourceJob` per feed) |
| `scheduler` | runs `ingest:run` every minute + `seo:pull-rankings` daily      |

Because `queue`, `ingest-worker` and `scheduler` run as always-on services, **web
push, social auto-posting, and the every-minute AI news ingest all work in
production** with no cron setup needed. `ingest:run --sync` runs every feed in one
process (the old sequential behaviour) for debugging.

## 8. Updating

```bash
cd /opt/dailypulse
git pull
docker compose build
docker compose up -d          # app re-runs pending migrations on boot
```

## 9. Backups

```bash
# Database
docker compose exec db pg_dump -U dailypulse dailypulse > backup_$(date +%F).sql
# Uploaded media lives in ./storage/app/public (part of the repo dir — back it up too)
```

## 10. SEO & Google ranking (optional)

The admin shows an **SEO score** for every post and page, and (once connected) the
**real Google ranking** — average position, clicks, impressions — per URL.

- **AI SEO score** works as soon as `OPENAI_API_KEY` is set (Admin → AI & Ads Settings,
  or `.env`). Without a key it falls back to a local rule-based score. Analyze a post
  from its editor ("Analyze with AI") or bulk-select posts → **Analyze SEO**. Static
  pages are under **Content → Page SEO**.
- **Real Google ranking (Search Console):**
  1. Verify your domain in [Google Search Console](https://search.google.com/search-console).
  2. In [Google Cloud Console](https://console.cloud.google.com): enable the
     **Search Console API**, create a **service account**, and download its **JSON key**.
  3. In Search Console → *Settings → Users and permissions*, add the service account's
     email (e.g. `name@project.iam.gserviceaccount.com`) as a **Full/Restricted** user.
  4. In Admin → **AI & Ads Settings → Google Search Console**, set the **Property**
     (`sc-domain:yourdomain.com` for a domain property) and paste the **service-account
     JSON key**.
  5. Data pulls automatically once a day. To sync immediately:
     `docker compose exec app php artisan seo:pull-rankings`.

  Search Console only has data for pages that have been indexed and received Google
  impressions, so rankings appear a few days after launch.

## Notes & troubleshooting

- **No domain yet?** Set `APP_DOMAIN=:80` in `.env` to serve over plain HTTP on the
  server IP for testing (web push needs HTTPS, so switch to a real domain before launch).
- **Logs:** `docker compose logs -f queue` / `scheduler` / `web`.
- **Run a command:** `docker compose exec app php artisan <cmd>`.
- **Immutable-image alternative:** for CI/CD you can bake code into the image
  (add `COPY . .` + `composer install` to the Dockerfile and drop the code bind
  mounts) instead of the git-pull flow above.

### OpenAI editor (optional; Ollama stays the writer)

Everything is set in **Admin → Settings → OpenAI Editor** (admins with `manage_settings` only) and
takes effect on the next article: no SSH, restart or `.env` edit. The page holds the on/off switch,
the editor's own API key (stored encrypted with APP_KEY, shown only as `sk-…abcd`, replaceable or
removable, separate from the Ollama/AI-engine settings), a free **Test API connection** button
(asks OpenAI for the model's details; no completion, no charge), the model, the monthly limit
(default $9) with this month's spend and what remains, SearXNG research, the article priority
mode, the fallback and the pause after a failure. **Admin → Settings → OpenAI Editorial Monitor**
lists every review: local draft vs corrected text (highlighted), reasons, evidence quotes,
sources, searches, tokens, cost, time, and why anything was skipped, sent back or held.

`.env` values are only the fallback when nothing is saved in the admin page:

```dotenv
PULSE_OPENAI_EDITOR_ENABLED=false
PULSE_OPENAI_EDITOR_KEY=                   # used only when no key is saved in the admin page
PULSE_OPENAI_EDITOR_MODEL=gpt-5.4
PULSE_OPENAI_EDITOR_MONTHLY_USD=9
PULSE_OPENAI_EDITOR_RESEARCH=false
PULSE_OPENAI_EDITOR_FLEX=false
PULSE_OPENAI_EDITOR_REASONING=low
PULSE_OPENAI_EDITOR_MAX_TOKENS=3000
```

Flow, after Ollama has written the draft and the local fact-check passed it:

1. gpt-5.4 reviews the draft against the source passages, with the current date and time
   (America/New_York) and every source's dates, and answers **approved**, **corrected**,
   **needs_research** or **hold**.
2. needs_research (only if research is on): Laravel runs up to 2 searches on the self-hosted
   SearXNG (never Brave/Google, never OpenAI web search), fetches only public pages (no private
   or internal addresses, no redirects to them), drops copies and sources already used, keeps
   the most relevant paragraphs of readable articles (search snippets never count), removes
   text that tries to instruct the model, and asks gpt-5.4 for one final review.
3. Every factual correction must quote its source word for word; "style" corrections (headline,
   grammar, clarity, SEO/social text) may not add a number, name or quotation. Anything else is
   rejected. The corrected draft is fact-checked locally again, then the usual publication gates.

At most 2 OpenAI calls and 2 searches per article attempt. Outcomes:

- OpenAI unavailable **before** raising a concern (no key, budget, outage, rate limit, no
  balance, timeout, unusable reply, not a priority article): the local result stands (or is held
  if the fallback is set to "Hold"). After a failed call the editor pauses (default 15 minutes,
  at least an hour for a rejected key or no balance) and resumes by itself.
- A concern it raised but could not settle (research unavailable, budget gone before the final
  call, the final call failed, no evidence, a rejected correction): never published as is. It
  goes back to Ollama as fact-check findings for one re-researched rewrite; if that still fails,
  manual review.
- Central claim unsupported or credible sources conflict: manual review.

Budget: every call first reserves its worst case (input size + full output cap) in the
`openai_editor_ledger` table under a lock, and goes ahead only if this month's charges plus all
open reservations still fit the limit, so parallel workers cannot overshoot it. It is then settled
at the billed price (Flex at half), released if OpenAI refused it, or charged in full if no answer
came (it may have been billed). The limit and the model are never changed automatically. When the
projected month would exceed the limit, "Automatic" priority mode reviews only priority articles
(breaking, politics, courts, elections, money, allegations, conflicting evidence, a shaky local
fact-check, many dates/figures).

Deploy: `php artisan migrate --force` (two new tables), `php artisan config:cache`, reload the app
(`kill -USR2 1`) and `php artisan queue:restart`. Preview one article without saving anything:

- `php artisan posts:preview-editor ID --mock --research`: free (fake OpenAI replies), real SearXNG.
- `php artisan posts:preview-editor ID --research`: REAL, PAID call(s), counted in the monthly limit.
