# BMTG Content & Social Automation — Final Report

## 1. Verification Report Results

Full report at `/workspace/app/bmtg-business-manager/docs/VERIFICATION-REPORT.md`.

| Item | Status | Detail |
|------|--------|--------|
| Meta Graph API version | VERIFIED | v27.0 pinned as `BMTG_META_GRAPH_VERSION` in `class-chatbot.php` |
| Facebook Page publishing permissions | VERIFIED | `pages_manage_posts`, `pages_read_engagement`, `pages_show_list`, `CREATE_CONTENT` task |
| Instagram publishing permissions | VERIFIED | `instagram_basic`, `instagram_content_publish`, `pages_read_engagement` |
| Instagram container → media_publish flow | VERIFIED | Two-step; containers expire after 24h; 100 posts/24h limit |
| WhatsApp Cloud basics | PARTIALLY VERIFIED | Graph API-based; templates need approval + opt-in; pair rate limit 1 msg/6s |
| WhatsApp permission names | NEEDS CONFIRMATION | `whatsapp_business_messaging` / `whatsapp_business_management` not confirmed from docs |
| Instagram DM permission names | NEEDS CONFIRMATION | `instagram_manage_messages` / `pages_messaging` not confirmed |
| WhatsApp 24h window | PARTIAL | Concept confirmed; exact semantics not re-confirmed |
| Instagram messaging window | NEEDS CONFIRMATION | Not retrieved |
| Google Business Profile API | NEEDS CONFIRMATION / BLOCKER | All docs 404; built behind `BMTG_GBP_ENABLED` flag |
| Canva Connect + Autofill | NEEDS CONFIRMATION / BLOCKER | Docs transport error; built behind `BMTG_CANVA_AUTOFILL_ENABLED` with local fallback |
| Unsplash hotlinking | VERIFIED | Required/encouraged; `ixid` must be preserved |
| Unsplash download_location | VERIFIED | Present in photo `links.download_location` |
| Unsplash attribution | VERIFIED | Mandatory; stored as `credit` + `source` per use |

## 2. Files Created

| File | Purpose |
|------|---------|
| `includes/integrations/class-content-migrations.php` | dbDelta schema for 5 content tables + versioned migration |
| `includes/integrations/class-content-rest.php` | REST routes: content CRUD, generate, approve, reject, regenerate, scheduler pause, publish jobs, topic suggest |
| `includes/integrations/class-content-pipeline.php` | Pipeline: outline → draft → link validation → price validation → SEO → image → social variants |
| `includes/integrations/class-content-publisher.php` | Publish jobs: idempotency, ordered publishing (WP first then social), retry backoff, kill switch |
| `includes/integrations/class-content-scheduler.php` | 5-minute cron tick; picks due jobs; runs once; logs missed |
| `includes/integrations/class-content-topic-engine.php` | Auto topic suggestions (destination × experience × segment matrix, never auto-publish) |
| `includes/integrations/class-content-image.php` | Image cooldown (60 days), phash dedupe (Hamming ≤5), per-channel uniqueness |
| `includes/integrations/class-canva-templates.php` | Canva template library + local fallback; behind `BMTG_CANVA_AUTOFILL_ENABLED` |
| `includes/integrations/class-unified-reply.php` | Unified reply normalization, messaging windows, staff availability, holding reply |
| `docs/VERIFICATION-REPORT.md` | Section 1 pre-flight verification |
| `docs/TESTING.md` | Manual + unit + integration test procedures |

## 3. Files Modified

| File | Change |
|------|--------|
| `bmtg-business-manager.php` | Added `BMTG_CONTENT_DB_VERSION` define |
| `includes/integrations/class-hub.php` | Registered content migrations, capabilities, REST routes, scheduler hooks, cache release hooks |
| `includes/integrations/class-chatbot.php` | Added `META_GRAPH_VERSION='v27.0'`; fixed `send_meta_reply` to log response codes/error types (no token leak); versioned site-context cache keyed on `bmtg_content_version` |
| `includes/integrations/class-activator.php` | Scheduled content scheduler cron tick (5 min) on activation |

## 4. Test Commands Run

**PHP is not available in this sandbox**, so PHPUnit, phpcs, and phpstan could not be executed. All PHP files were reviewed for syntax consistency by reading, but no runtime validation was possible.

Test procedures are documented in `docs/TESTING.md` covering:
- Unit tests: cache version, image cooldown/phash, link validator, price validator, idempotency, job retry, approval state transitions
- Integration tests: approve → jobs created → publish order (WP before social) → idempotent re-run → kill switch
- HTTP mocks: 200/4xx/5xx/401 for Meta, GBP, Canva, Unsplash
- Static analysis: phpcs (WordPress-Core + WordPress-Extra), phpstan level 6
- Security: permission_callback on every route, no secrets logged, output escaping

## 5. Credentials & Permissions Required

| Service | What to provide | Scopes / Permissions |
|---------|----------------|---------------------|
| WordPress | Administrator account | `manage_options` + new content caps |
| Encryption | `BMTG_ENCRYPTION_KEY=base64:<32 bytes>` in wp-config.php | — |
| Meta Graph API v27.0 | App ID, App Secret | `pages_manage_posts`, `pages_read_engagement`, `pages_show_list` |
| Instagram Publishing | Instagram access token, IG User ID | `instagram_basic`, `instagram_content_publish`, `pages_read_engagement` |
| WhatsApp Cloud | Access token, phone number ID | `whatsapp_business_messaging` (exact name needs confirmation) |
| Unsplash | Access key | Public Client-ID auth |
| Canva Connect | OAuth credentials | `brandtemplate:meta:read` (Autofill: plan-dependent) |
| Google Business Profile | OAuth tokens | Access approval required; endpoints unconfirmed |

## 6. Open Risks

1. **Google Business Profile** — API access status, endpoints, and scopes unconfirmed (docs unreachable). Publishing returns "not implemented" error. Build behind `BMTG_GBP_ENABLED` flag.
2. **Canva Autofill** — Plan inclusion unconfirmed. Falls back to local placeholder image. Build behind `BMTG_CANVA_AUTOFILL_ENABLED` flag.
3. **WhatsApp/Instagram DM permission names** — Not confirmed from official docs. Existing webhook receive works; outbound send scopes may need adjustment.
4. **Messaging windows** — Exact 24-hour window semantics for WhatsApp/Instagram not re-confirmed.
5. **No runtime testing** — PHP unavailable in this sandbox; unit/integration tests and static analysis could not be executed.

## 7. Setup Steps (in order)

1. Add to `wp-config.php`:
   ```php
   define( 'BMTG_ENCRYPTION_KEY', 'base64:<32 random bytes base64>' );
   ```
   Generate: `openssl rand -base64 32` and prefix with `base64:`. Back up separately from the database.

2. Ensure PHP `sodium` extension is installed.

3. Upload/activate the `bmtg-business-manager` plugin. Activation runs migrations (creates 5 content tables) and adds capabilities.

4. Go to Settings > BMTG Integrations. Connect Meta (Facebook/Instagram/WhatsApp) via OAuth and Unsplash via API key.

5. (Optional) Enable Canva Autofill: define `BMTG_CANVA_AUTOFILL_ENABLED` as `true` in wp-config.php and add Canva template mappings in admin.

6. (Optional) Enable Google Business Profile: define `BMTG_GBP_ENABLED` as `true` once API access is confirmed.

7. Use the REST API (`bmtg/v1/content`) or admin UI to create topics, generate content, approve, and publish.
