# Verification Report — BMTG Content & Social Automation (Section 1)

Status: PRE-FLIGHT COMPLETE. Coding must not begin until the user reviews this report, especially the three blocker items marked NEEDS CONFIRMATION.

---

## 1. Meta Graph API — version + permissions

### Graph API version
- **VERIFIED.** Latest stable version is **v27.0**. Source: https://developers.facebook.com/docs/graph-api/ ("The latest version is: v27.0").
- Pin constant: `BMTG_META_GRAPH_VERSION = 'v27.0'`.

### Facebook Page photo/posts publishing
- **VERIFIED.** Source: https://developers.facebook.com/docs/graph-api/reference/page/feed/ (Publishing section).
- Required permissions: `pages_manage_posts`, `pages_read_engagement`, `pages_show_list`.
- Required task on the Page: `CREATE_CONTENT` (publish content as the Page).
- Person requesting the token must be able to perform CREATE_CONTENT on the Page.
- POST `/{page-id}/feed` with `message` and/or `link`. `published=1` for immediate, `0` for unpublished/scheduled.
- `scheduled_publish_time` must be between 10 minutes and 75 days from request time.
- New Page Experience supported.

### Instagram content publishing (photos/carousels)
- **VERIFIED.** Source: https://developers.facebook.com/docs/instagram-api/guides/content-publishing/.
- Required permissions (Instagram API with Facebook Login / Unified Login): `instagram_basic`, `instagram_content_publish`, plus `pages_read_engagement`.
- If app user granted a Page role via Business Manager, also `ads_management`, `ads_read`.
- Page Publishing Authorization (PPA) may be required; app cannot determine if a Page requires it. Advise users to preemptively complete PPA.
- Flow: POST `/{ig-id}/media` (create container, `image_url` must be publicly accessible), then POST `/{ig-id}/media_publish` (`creation_id` = container ID).
- Media container expires if not published within 24 hours (`EXPIRED` status).
- Instagram rate limit: 100 API-published posts per 24-hour moving period; carousel counts as one post. Check via `/{ig-id}/content_publishing_limit`.
- JPEG only for images.

### Instagram and Messenger DMs (instagram_manage_messages, pages_messaging)
- **NEEDS CONFIRMATION.** Could not retrieve the Messenger/Instagram messaging permission reference pages (404 on attempted URLs). The exact permission set and whether `instagram_manage_messages` + `pages_messaging` are correct for replying to Instagram DMs and Messenger messages via webhook is not confirmed by official docs in this session.
- The existing plugin already has a Meta connector and WhatsApp webhook handling in `class-chatbot.php`, so some DM infrastructure exists; the exact scopes for outbound DM replies need confirmation.

### WhatsApp Cloud (whatsapp_business_messaging, whatsapp_business_management)
- **PARTIALLY VERIFIED.** Source: https://developers.facebook.com/docs/whatsapp/cloud-api/.
- WhatsApp Business Platform Cloud API uses Graph API. Sends text/media/interactive messages via POST `/{phone-number-id}/messages` (example shown used v17.0, but current Graph version is v27.0 — pin to v27.0).
- Customer-service window concept is referenced ("outside of a customer service window" requires templates).
- Template messages require approval before sending; user opt-in required before sending templates.
- Pair rate limit: 1 message every 6 seconds to the same user (~600/hour); 45-message burst.
- Exact permission names `whatsapp_business_messaging` and `whatsapp_business_management` were NOT confirmed from official docs in this session. NEEDS CONFIRMATION.

### WhatsApp 24-hour customer-service window + template rules
- **PARTIALLY VERIFIED.** The customer-service window concept is confirmed to exist, and templates are the only message type allowed outside the window; templates require approval and opt-in. The exact 24-hour window definition (last customer-initiated message opens a 24-hour window for free-form replies; outside it, only templates) is standard WhatsApp policy but was not re-confirmed from a specific official page in this session. Mark as **needs confirmation** for the exact window semantics.

### Instagram equivalent messaging window
- **NEEDS CONFIRMATION.** Not retrieved.

---

## 2. Google Business Profile API access status

- **NEEDS CONFIRMATION / BLOCKER.** All attempts to fetch Google Business Profile documentation returned 404 or transport errors:
  - https://developers.google.com/business-profile → 404
  - https://developers.google.com/business-profiles/business-content/ → 404
  - https://developers.google.com/business-profiles/business-content/reference/rest/v1/accounts.locations.localPosts → 404
- Could not confirm: current API version, access/approval status, required approval, endpoints for posts and review replies.
- **Action:** Build GBP behind a feature flag (`BMTG_GBP_ENABLED`). Do not wire GBP publishing until the user confirms API access and provides the correct endpoints/scopes.

---

## 3. Canva Connect API — designs, Autofill, plan

- **NEEDS CONFIRMATION / BLOCKER.** All attempts to fetch Canva developer documentation returned transport errors:
  - https://developers.canva.com/docs/concepts/api-overview/ → transport error
  - https://developers.canva.com/docs/api-reference/ → transport error
  - https://developers.canva.com/docs/authentication/overview/ → transport error
- Could not confirm: Connect API endpoints for designs and Autofill, whether the account plan includes Autofill, OAuth flow details.
- **Action:** Build Canva integration behind a feature flag (`BMTG_CANVA_AUTOFILL_ENABLED`). Fall back to local template renderer or raw image with overlay text when Autofill is unavailable (per section 3.6 of the master prompt). State active path in admin status.

---

## 4. Unsplash API terms

- **VERIFIED.** Source: https://unsplash.com/documentation (full API docs retrieved).
- API version: v1 (`Accept-Version: v1` header). Base: `https://api.unsplash.com/`.
- **Hotlinking:** Required/encouraged. "We require the image URLs returned by the API to be directly used or embedded in your applications." Image file requests to `images.unsplash.com` do not count against rate limit. Keep `ixid` param on manipulated URLs for view tracking compliance.
- **download_location:** Present in every photo's `links.download_location` (e.g. `https://api.unsplash.com/photos/{id}/download`). Calling it triggers a download stat for the photographer. The master prompt requires this trigger call per use — confirmed it exists as an endpoint.
- **Attribution:** Required. "properly providing attribution for the photographer and Unsplash" per API Guidelines. Store `credit` (`Photo: {user.name} / Unsplash`) and `source` (`links.html`) per use in `bmtg_media_usage`.
- **Rate limiting:** Demo mode 50 req/hour; production (after approval) 1,000 req/hour. Only JSON API requests count; image file requests do not.
- **Content safety:** `content_filter` default `low`; can set `high`.
- **Search:** paginated, default 10 per page, max 30.

---

## 5. WhatsApp 24-hour window & templates; Instagram equivalent window

- **PARTIALLY VERIFIED (WhatsApp).** Customer-service window exists; templates are the only outbound type outside the window; templates require approval; opt-in required. Exact 24-hour semantics not re-confirmed from a dedicated official page — **needs confirmation**.
- **NEEDS CONFIRMATION (Instagram).** Instagram's equivalent messaging window for DM replies was not retrieved.

---

## 6. Assumptions (verified vs. needs user confirmation)

| # | Assumption | Verified? | Notes |
|---|------------|-----------|-------|
| 1 | Graph API pinned to v27.0 | YES | Confirmed on developers.facebook.com |
| 2 | FB Page publish needs `pages_manage_posts`, `pages_read_engagement`, `pages_show_list` | YES | Confirmed on page/feed reference |
| 3 | IG publish needs `instagram_basic` + `instagram_content_publish` (+ `pages_read_engagement`) | YES | Confirmed on Instagram content-publishing guide |
| 4 | IG media container → media_publish two-step flow | YES | Confirmed |
| 5 | IG containers expire after 24 hours if unpublished | YES | Confirmed (`EXPIRED` status) |
| 6 | IG rate limit 100 posts / 24h | YES | Confirmed |
| 7 | WhatsApp Cloud uses Graph API; templates need approval + opt-in | YES | Confirmed on cloud-api overview |
| 8 | WhatsApp pair rate limit 1 msg / 6 sec to same user | YES | Confirmed |
| 9 | WhatsApp `whatsapp_business_messaging` / `whatsapp_business_management` are the correct scopes | NO | Permission names not confirmed from docs |
| 10 | Instagram DM scopes `instagram_manage_messages` + `pages_messaging` | NO | Docs not retrieved |
| 11 | WhatsApp 24-hour customer-service window semantics | PARTIAL | Window concept confirmed; exact semantics not |
| 12 | Instagram equivalent messaging window | NO | Not retrieved |
| 13 | GBP API access requires approval; endpoints unknown | NO | Docs 404 — blocker |
| 14 | Canva Autofill plan inclusion unknown | NO | Docs transport error — blocker |
| 15 | Unsplash hotlinking allowed/required; attribution mandatory | YES | Confirmed |
| 16 | Unsplash download_location trigger call exists | YES | Confirmed (present in `links`) |
| 17 | `BMTG_ENCRYPTION_KEY` (base64, 32 bytes) required in wp-config | YES | Existing plugin requirement (readme.txt) |
| 18 | PHP sodium extension required | YES | Existing plugin requirement (readme.txt) |
| 19 | Action Scheduler available or bundled fallback | NO | To be confirmed in environment; code will fall back to WP-Cron |
| 20 | dbDelta available for schema | YES | WordPress core |

---

## Conflicts with the master prompt

None found that contradict official docs. Where docs were unreachable, items are marked NEEDS CONFIRMATION rather than assumed.

---

## Readiness for coding

- **Safe to proceed:** Meta (v27.0, FB publish, IG publish, Unsplash), defect fixes (site-context cache versioning), data model, REST routes, scheduler, image cooldown, cache release, security/reliability — all based on verified facts or existing plugin patterns.
- **Blocked until user confirmation:** GBP (access/endpoints), Canva Connect + Autofill (endpoints/plan), WhatsApp + Instagram DM exact permission names, WhatsApp/Instagram messaging-window semantics. Build these behind feature flags and wire them after confirmation.

Next step: user review of this report, then proceed to Section 2 (defect fixes) and Section 3+ coding.
