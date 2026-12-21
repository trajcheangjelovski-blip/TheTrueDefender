# External publish API — `/api/publish`

A bridge that lets an **external editorial worker** (a Claude Code agent running
on an always-on machine) deliver finished articles to the site. The worker does
the editorial work off-box — scan sources → research → write under the editorial
policy → fact-check → SEO → generate a local image — then POSTs the finished
article here. **The site keeps the last word:** a story asked to publish still
has to clear the same `PublishGate` the in-house pipeline uses.

This does not replace the in-house OpenAI pipeline; it is a second, independent
way to get a post live. Run whichever you want (or both).

## Auth

Every request needs a bearer token:

```
Authorization: Bearer <PUBLISH_API_TOKEN>
```

Set the token in `.env` as `PUBLISH_API_TOKEN=` (or Admin setting
`publish_api_token`). **If no token is set, the endpoint rejects everything** —
an unset token never means "open". Generate one with:

```bash
php -r "echo bin2hex(random_bytes(32)).PHP_EOL;"
```

## Endpoints

### `GET /api/health`
Liveness + auth probe. Returns `{ "ok": true, ... }` when the token is valid.
Use it from the worker on startup to confirm connectivity before posting.

### `POST /api/publish`
Create an article and publish it if it clears the gate.

**Request body (JSON):**

| Field | Req | Notes |
|---|---|---|
| `title` | ✅ | ≤ 255 chars |
| `body` | ✅ | HTML |
| `category` | ✅ | slug or name (e.g. `us-news`, `world`, `politics`, `story-of-hope`, `opinion`) |
| `status` | | `draft` (default) or `publish` |
| `excerpt` | | ≤ 500 chars |
| `meta_title`, `meta_description`, `focus_keyword` | | SEO metadata |
| `takeaways` | | array of strings |
| `faqs` | | array |
| `sources` | | array of `{name, url, title?, published_at?, kind?}` — distinct hosts are what count toward the min-sources bar |
| `fact_checked` | | `true` marks the story verified (sets `review_status=ready`) |
| `fact_check` | | optional object; a non-empty `unverified` list blocks publication |
| `source_name`, `source_url`, `source_published_at` | | the primary source; a recent `source_published_at` is used for the staleness check |
| `story_type` | | e.g. `breaking`, `crime`, `human_interest` (affects the word floor) |
| `is_breaking` | | uses the breaking min-sources bar |
| `seo_score` | | 0–100; if omitted the server scores it locally (no API key needed) |
| `min_seo` | | 0–100 per-request SEO floor (overrides `publish_api_min_seo`) |
| `image_base64` | | raw image bytes, base64 (a locally generated image) |
| `image_url` | | alternative: a URL to fetch the image from |
| `policy_version` | | records which editorial policy the worker wrote under |

**Responses:**

- `201 Created` — published. `{ id, slug, status:"published", published:true, seo_score, url, failures:{} }`
- `202 Accepted` — accepted but **held as a draft** because it did not clear the gate (or the SEO floor). `failures` is an object of `reason => message`; fix and resubmit.
- `401` — bad/missing token.
- `404` — unknown category.
- `422` — payload validation error.

## What the gate checks (why a story is held)

For a **news** story (non-opinion), to publish it must:
- be marked verified (`fact_checked:true` / `review_status:ready`) with no
  `unverified` claims,
- meet the word floor (`min_publish_words`, lower for breaking/crime/human-interest),
- cite at least `min_sources_to_publish` **distinct** sources,
- contain no "the report says" single-source tells, no fake first-hand outreach,
  no leftover placeholders,
- not be stale (if `source_published_at` is older than `max_publish_age_hours`),
- pass the originality checks.

If `min_seo` (request) or `publish_api_min_seo` (setting/env) is > 0, a story
scoring below it is held as a draft with a `low-seo` reason.

## Example

```bash
curl -sS -X POST https://yourdomain.com/api/publish \
  -H "Authorization: Bearer $PUBLISH_API_TOKEN" \
  -H "Content-Type: application/json" \
  --data @article.json
```

where `article.json` is the finished article in the shape above. A draft that
comes back `202` with failures can be fixed and re-POSTed.
