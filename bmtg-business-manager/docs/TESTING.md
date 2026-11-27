# BMTG Content & Social Automation — Testing (TESTING.md)

## Prerequisites
- WordPress 6.0+ with PHP 8.0+
- PHP `sodium` extension installed
- `BMTG_ENCRYPTION_KEY=base64:<32 random bytes>` in `wp-config.php`
- Plugin activated at Settings > BMTG Integrations
- Meta connector configured (App ID/Secret, OAuth redirect URI) for Facebook/Instagram/WhatsApp
- Unsplash connector configured (access key)
- (Optional) Groq / OpenRouter API keys for LLM generation

## 1. Unit tests (run when PHP available)

```
# Cache version bump
phpunit --filter ContentCacheVersionTest

# Image cooldown + phash dedupe
phpunit --filter ContentImageTest

# Link validator
phpunit --filter ContentLinkValidatorTest

# Price validator
phpunit --filter ContentPriceValidatorTest

# Idempotency key generation
phpunit --filter ContentIdempotencyTest

# Job retry schedule
phpunit --filter ContentJobRetryTest

# Approval state transitions (invalid transitions rejected)
phpunit --filter ContentApprovalTransitionTest
```

Expected: all green, no errors.

## 2. Integration tests (WP test suite / wp-env)

```
wp-env start
wp-env run cli wp plugin activate bmtg-business-manager
wp-env run cli wp bmtg content create --topic="7-day Rajasthan heritage journey" --type=blog --source=manual
wp-env run cli wp bmtg content generate --id=<ID>
wp-env run cli wp bmtg content approve --id=<ID> --channels=wordpress,facebook,instagram
wp-env run cli wp bmtg publish-jobs list --content-id=<ID>
```

Verify:
- Approve creates one job per selected channel
- WordPress post published first (capture permalink)
- Facebook/Instagram jobs published after WP post
- Idempotent re-run: no duplicate jobs / external IDs
- Kill switch: pause scheduler, jobs stay pending; resume, jobs run

## 3. HTTP mocks (Meta, GBP, Canva, Unsplash)

Mock each connector to return:
- 200 success → job marked published, external_id stored
- 4xx permanent error → job marked failed immediately, admin notified
- 5xx transient error → retry with backoff (1, 5, 15, 60 min, max 4 attempts)
- 401 token expired → connector status set to expired

## 4. Static analysis

```
phpcs --standard=WordPress-Core --standard=WordPress-Extra includes/integrations/class-content-*.php includes/integrations/class-canva-templates.php includes/integrations/class-unified-reply.php
phpstan analyse -l 6 includes/integrations/class-content-*.php includes/integrations/class-canva-templates.php includes/integrations/class-unified-reply.php
```

Expected: no errors in new code.

## 5. Security checks

```
# Confirm every REST route has permission_callback
grep -rn "permission_callback" includes/integrations/class-content-rest.php

# Confirm no secrets are logged (grep for token/key in audit log calls)
grep -rn "access_token\|secret\|api_key" includes/integrations/class-content-*.php

# Confirm output escaping in admin views
grep -rn "esc_" admin/
```

## 6. Manual test: end-to-end flow

1. **Manual topic entry**: `POST /bmtg/v1/content` with `{"topic":"7-day Kerala backwaters journey","type":"blog","source":"manual"}`. Verify returns `status=draft`.
2. **Generate**: `POST /bmtg/v1/content/{id}/generate`. Verify `status=pending_approval`, version incremented.
3. **Approve**: `POST /bmtg/v1/content/{id}/approve` with `{"channels":["wordpress","facebook","instagram"]}`. Verify jobs created for each channel.
4. **Scheduled publish**: verify WP post created first, permalink captured, then social posts published with permalink.
5. **Verify**: check WordPress post is published; check Facebook/Instagram external IDs stored in bmtg_publish_jobs.

## 7. Expected credentials & permissions

| Service | Credential | Scopes / Permissions |
|---------|-----------|---------------------|
| Meta Graph API v27.0 | App ID + Secret | `pages_manage_posts`, `pages_read_engagement`, `pages_show_list` |
| Instagram Publishing | Instagram access token | `instagram_basic`, `instagram_content_publish`, `pages_read_engagement` |
| WhatsApp Cloud | Access token + phone number ID | `whatsapp_business_messaging` (confirm exact scope) |
| Unsplash | Access key | Public auth (Client-ID) |
| Canva Connect | OAuth | `brandtemplate:meta:read`, `design:content:read` (Autofill: plan-dependent) |
| Google Business Profile | OAuth | `https://www.googleapis.com/auth/business.manage` (access approval required) |
| Encryption | `BMTG_ENCRYPTION_KEY` | 32 random bytes base64, prefixed `base64:` |

## 8. Open risks

- Google Business Profile API: access status unconfirmed (docs unreachable). Built behind `BMTG_GBP_ENABLED` flag.
- Canva Autofill: plan inclusion unconfirmed. Built behind `BMTG_CANVA_AUTOFILL_ENABLED` flag with local fallback.
- WhatsApp/Instagram DM permission names not confirmed from docs.
- PHP not available in this sandbox: unit/integration tests could not be executed.
