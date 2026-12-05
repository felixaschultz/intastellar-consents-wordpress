# Intastellar Consents API for the WordPress plugin

The plugin's **Account** tab (`trunk/includes/intastellar-account.php`) needs three endpoints from the
Intastellar Consents backend. Until they exist, `dev/mu-plugins/intastellar-mock-api.php` answers them
locally. This document is the contract between the two.

Base URL: `INTASTELLAR_CONSENTS_API_URL` in `intastellar-account.php`. It is **empty** until the API is
live; set it to the real host then. A site can override it in `wp-config.php` with
`define('INTASTELLAR_CONSENTS_API_URL', '...')`, e.g. for staging.

While it is empty (or the API cannot be reached), the plugin runs in **"account" mode**: it verifies the
sign-in token with `apis.intastellaraccounts.com/verify` itself, stores it in `intastellarAccountSignIn`
(not autoloaded) and shows the admin as signed in, without plan or features. On the next plan check
after the API answers (every 12 hours, or when the Account tab is opened after that), the plugin calls
`POST /v1/wordpress/connect` with that stored token and switches to "site" mode. The account token is
kept in both modes: the consent log authenticates with it (see "Consent log" below). So **connect must accept a token that was issued days or weeks earlier**, as long as Intastellar
Accounts still verifies it. If it is rejected as `invalid_token`, the admin is signed out and signs in again.

All requests are server-to-server from WordPress (`wp_remote_request`), never from the browser. They
send `Accept: application/json` and `User-Agent: IntastellarConsents/<plugin version> WordPress/<wp version>`.

## Flow

```
Admin ── clicks "Sign in with Intastellar" (login.js) ──► intastellaraccounts.com popup
login.js ── verifies token at apis.intastellaraccounts.com/verify ──► calls intastellarAccountSignedIn()
Browser ── POST admin-ajax.php action=intastellar_account_connect {token, nonce} ──► WordPress
WordPress ── POST /v1/wordpress/connect (Bearer <account token>) ──► Consents API
WordPress ◄── site_token + plan ── stores site_token, discards the account token
Later: WordPress ── GET /v1/wordpress/site (Bearer <site_token>) ──► plan refresh (every 12 h)
```

## 1. Connect a site

`POST /v1/wordpress/connect`

Headers: `Authorization: Bearer <account token>`. This is the token that login.js received from
the Intastellar Accounts popup, the same one it sends to `apis.intastellaraccounts.com/verify`. The API must
verify it with Intastellar Accounts itself; the plugin does not.

Body:

```json
{
  "site_url": "https://example.com/",
  "domain": "example.com",
  "wp_version": "7.2",
  "plugin_version": "3.8.0",
  "locale": "de_DE"
}
```

`200 OK`:

```json
{
  "site_id": "site_3f9a1c22b0de",
  "site_token": "<opaque, revocable, scoped to this one site>",
  "account": { "name": "Jane Doe", "email": "jane@example.com", "image": "https://.../avatar.png" },
  "plan": { "id": "pro", "name": "Pro" },
  "features": ["consent_records", "cookie_scanner", "consent_analytics", "ab_testing_pro"],
  "manage_url": "https://.../sites/site_3f9a1c22b0de",
  "upgrade_url": "https://.../billing/upgrade?site=site_3f9a1c22b0de"
}
```

Errors (JSON body `{"error": "<code>"}`):

| Status | `error`         | Plugin shows                                                    |
|--------|-----------------|-----------------------------------------------------------------|
| 401    | `invalid_token` | "Your Intastellar sign-in has expired. Please sign in again."   |
| 409    | `domain_taken`  | "This domain is already connected to another Intastellar account." |
| other  | anything        | "Intastellar could not be reached. Please try again in a moment." |

Connecting the same domain again with the same account should return a new `site_token` and
invalidate the old one (the admin may have reinstalled the plugin).

## 2. Get plan and features

`GET /v1/wordpress/site`, headers `Authorization: Bearer <site_token>`.

`200 OK`: the same body as connect, without `site_token`.

`401`: the token was revoked (e.g. the site was removed in the Intastellar dashboard). The plugin then
deletes its local connection and asks the admin to connect again.

Any other status or a network error: the plugin keeps the last known plan and retries after 15 minutes.

## 3. Disconnect

`DELETE /v1/wordpress/site`, headers `Authorization: Bearer <site_token>`. Respond `204`. The token
must stop working. Called when the admin clicks Disconnect and when the plugin is deleted. The plugin
removes its local connection whatever the response is.

## Field rules

- `features`: keys the plugin knows are `consent_records`, `cookie_scanner`, `consent_analytics`,
  `ab_testing_pro`, `multi_domain`. Unknown keys are ignored, so new ones can be added
  on the backend first. Labels and descriptions live in `intastellar_account_feature_catalog()`.
- `manage_url`, `upgrade_url`, `account.image`: must be `https`; anything else is dropped.
- `site_id` is public. The plugin prints it into the page as `window.INTA.siteId`, so the runtime
  (`uc.js`) and the CDN can serve paid features to that site. Enforce entitlements on the backend by
  `site_id` and the requesting domain. Nothing in the plugin can be trusted for that.

## Sign-in SDK settings

The Account tab renders the login.js button with:

| Attribute             | Value                                    |
|-----------------------|------------------------------------------|
| `data-app-name`       | "Intastellar Consents for WordPress" (translated) |
| `data-client_id`      | `INTASTELLAR_ACCOUNT_CLIENT_ID`, empty until the app is registered |
| `data-scope`          | `profile`                                |
| `data-login_callback` | `intastellarAccountSignedIn`             |

The SDK is told the WordPress admin page as `continue`/`access_id`, so Intastellar Accounts has to
accept arbitrary customer domains for this client, not a fixed allow-list.

## Consent log

The **Consent log** tab (`trunk/includes/intastellar-consent-log.php`) reads
`GET https://apis.intastellarsolutions.com/cmp/consent-log` from the WordPress server. The endpoint
is `consent-log.php` on the API server; its header comment is the contract.

| Sent as | Value |
|---|---|
| `Authorization` header | `Bearer <sign-in token>` |
| `X-User-Email` header | the signed-in user's email (the token may not carry it) |
| `Organisation` header | the user's Intastellar `user_id`, else `-` (see the quirk below) |
| `?domain=` | the **Main domain** from Banner Settings, else the site's host; `INTASTELLAR_CONSENT_LOG_DOMAIN` overrides it. For local domains (`localhost`, `127.x`, `*.local`, `*.test`, no dot) the plugin sends no request and asks for the live domain instead. |
| `?from=&to=` | `YYYY-MM-DD`, default the last 30 days including today |
| `?offset=&limit=` | 50 per page in the table, 500 per request for the CSV export |
| `?order=` | `desc` |
| `?bots=1` | only when "Exclude bots" is unticked |

The plugin reads `total` and `rows[]`: `timestamp`, `visitor`, `choices` (`necessary`, `functional`,
`analytics`, `marketing`: `accepted` / `declined` / `missing`), `method`, `regulation`, `country`,
`region`, `language`, `page`, `bannerVersion`. The table's decision is worked out from the optional
categories: all accepted → "Accepted all", all declined → "Declined all", mixed → "Custom choice",
none recorded → "—". The CSV has every field.

Errors: `401` or an `Err_Login…`/`Err_Token…` string → "sign out and sign in again"; `403` → "no access
to the consent log for this domain"; `404` → "no site with this domain, check Main domain"; anything
else → "could not be loaded". The API's `error` (or the start of a non-JSON body, e.g. a PHP error)
is shown next to it. A `200` whose body has no `rows` opens "API response (for troubleshooting)" with
the raw text.

### Organisation check

The plugin sends the organisation selected on the Account tab as `Organisation` (numeric `org_id`;
the user's ID only as a fallback when the organisations could not be loaded, because
`Authentication.php` needs the header to read the token). The log must only be shown when that
organisation owns the domain. A domain belongs to exactly one organisation (`add-domain.php` answers
409 otherwise), so the check is an equality test. In `consent-log.php`, sign-in branch, before
`requireOrganisationMember()`:

```php
$selectedOrg = (int) ($_SERVER['HTTP_ORGANISATION'] ?? 0);
if ($selectedOrg > 0 && $selectedOrg !== (int) $owned['org_id']) {
    consentLogRespond(403, ['error' => 'domain_not_in_organisation', 'domain' => $requested]);
}
requireOrganisationMember((int) $owned['org_id']);
```

Requests without a numeric `Organisation` keep today's behaviour. The plugin shows
"This domain is not in the selected organisation" for any 403 whose `error` mentions
"organisation", with a link to choose another organisation; a plain 403 still means "not a member".

### Plan check

The consent log ("consent audit log and proof of consent, CSV export") is a **Personal** plan feature
and up. The check belongs in `consent-log.php`, not in the plugin: anything in the plugin can be edited
out, and wordpress.org does not allow plugins to lock their own features behind a payment.

When the organisation's plan does not include it, answer **HTTP 402**:

```json
{ "error": "plan_required", "plan": "free", "required_plan": "personal", "upgrade_url": "https://intastellar.eu/pricing" }
```

The plugin then shows "Upgrade to see your consent log" with the current and required plan and an
Upgrade button (`upgrade_url`, https only; default `https://intastellar.eu/pricing`, with
`utm_source=wordpress_plugin`). `plan` and `upgrade_url` are optional; `required_plan` defaults to
`personal`. `"error": "plan_required"` is also recognised with HTTP 200.

Server side, in both branches of `consent-log.php` (after `requireOrganisationMember()` for sign-in,
after the key lookup for API keys; for the key branch select `k.org_id` too):

```php
// Plans that include the consent log. Adjust if Starter/Growth/Agency Pro differ.
const CONSENT_LOG_PLANS = ['personal', 'starter', 'growth', 'agency_pro'];

/** The organisation's Intastellar Consents plan ID, e.g. "free" or "personal". */
function consentLogOrganisationPlan(mysqli $db, int $orgId): string
{
    // TODO: read the plan from wherever subscriptions are stored (prepared statement).
    $q = mysqli_prepare($db, 'SELECT plan FROM organisation_subscriptions WHERE org_id = ? AND product = "consents" AND status IN ("active", "trialing") LIMIT 1');
    mysqli_stmt_bind_param($q, 'i', $orgId);
    mysqli_stmt_execute($q);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($q));
    return $row ? strtolower($row['plan']) : 'free';
}

$plan = consentLogOrganisationPlan($db, $orgId);
if (!in_array($plan, CONSENT_LOG_PLANS, true)) {
    consentLogRespond(402, [
        'error' => 'plan_required',
        'plan' => $plan,
        'required_plan' => 'personal',
        'upgrade_url' => 'https://intastellar.eu/pricing',
    ]);
}
```

Trials count as the plan being trialled (the 30-day free trial includes the consent log).

Not in the API (yet), so not in the tab: the A/B test variant of a decision and a filter by experiment.

## Organisation and plan

`trunk/includes/intastellar-billing.php`, while signed in, cached for 12 hours (15 minutes after a failure):

1. `POST https://apis.intastellarsolutions.com/analytics/settings/getOrganisation`,
   `Authorization: Bearer <sign-in token>`, body `{"organisationMember": "<email>"}` →
   `[{ id, name, access }]`. With several organisations, the Account tab shows a picker
   (`intastellarAccountOrganisation`); otherwise the first one is used.
2. `GET https://www.intastellarconsents.com/api/billing-subscription`,
   `Authorization: Bearer <sign-in token>`, `Organisation: <organisation id>`.

The billing response format is not documented yet, so `intastellar_billing_parse()` reads the plan from
`plan` / `planName` / `planId` / `tier` / `product` / `name` (also inside `data`, `subscription`, or a
list, preferring the Consents subscription) and the `status`. No subscription → Free;
`canceled`/`unpaid`/`expired` → Free; `trialing` shows a Trial badge, `past_due` a "Payment due" note.
If the response can't be read, the Account tab shows "Could not be checked" with the field names
(never values) so the mapping can be fixed.

**The plan only changes what the plugin shows.** The consent log shows the upgrade panel up front only
when the plan is known to be Free. When the plan is unknown or the check failed, nothing is blocked
and `consent-log.php` decides. It should still enforce the plan itself (see "Plan check").

**Fix `getOrganisation.php` before relying on it:** it builds its SQL from `organisationMember` in the
request body (SQL injection), it does not check that `organisationMember` is the signed-in user, and it
has the database password in the file. Use a prepared statement, take the email from the verified
token, and read credentials from environment variables like `consent-log.php`.

## A/B testing plan

A/B testing is included from the **Starter** plan (`starter`, `growth`, `agency_pro`;
`intastellar_ab_testing_plans()`). This is a service feature: **the Intastellar runtime has to enforce
it** — `uc.js` / the CDN should ignore `window.INTA.experiment` for domains whose organisation is on
Free or Personal. Without that, the plugin's check is the only lock, which wordpress.org's guideline 5
does not allow for plugin code.

What the plugin does:

- A/B tab: not signed in → "A/B testing is included from the Starter plan" with a link to sign in;
  signed in on Free/Personal → upgrade panel; otherwise the normal page.
- Front end: with a cached plan known to be Free/Personal, `window.INTA.experiment` is not printed and
  the result tracker is not loaded (reads the cache only, never calls billing during a visit).
- Unknown plan, failed check or an unnamed paid subscription (`paid`) never blocks.

## Consent log authentication

The consent log needs only the domain and the signed-in user. (It also accepts a per-domain API key,
`inta_ck_…`, which the plugin does not use.)

**Quirk** (in `functions/Authentication.php`, shared with other endpoints): the bearer token is only
read when an `Organisation` header is present. Any value
works, even an empty one. Without it, a valid token gets `"Err_Token_Not_Found"`, as if no token was sent.
Tested in December 2026 with a JWT-shaped token: with `Organisation` → `"Err_Login_Expired"` (token read),
without → `"Err_Token_Not_Found"`. The plugin always sends `Organisation`. If that header is meant to
carry something specific, tell the plugin what. Otherwise the auth code should read the token
regardless of `Organisation`.

The endpoint accepts only `GET` (`POST` → 405 `{"error":"Method not allowed"}`).

### Backend issues seen on apis.intastellarsolutions.com (December 2026)

- PHP warnings are printed into the response, including server file paths
  (`/customers/…/apis/functions/Authentication.php`). Turn off `display_errors` in production.
- Errors are sent as HTTP 200 with a JSON string body (`"Err_Token_Not_Found"`,
  `"Err_Login_Expired"`) and `Content-Type: text/html`. Because output has already started, the
  `http_response_code()` call fails. Send 401 with `{"error": "..."}` as JSON instead.
- Requests without an `Authorization` header trigger "Undefined array key 1": check that the header
  is present before splitting it.
- `consent-log.php` sets `ini_set('display_errors', 1)`, so any warning or fatal error goes into the
  response (with server paths) and turns it into non-JSON. With output already sent, PHP cannot set
  the 500 status either, so a crash can arrive as HTTP 200. Log errors instead of displaying them.
- `consent-log.php` uses `array_is_list()`, which needs PHP 8.1 or newer.

The plugin works around these (`intastellar_api_decode()`), but other clients will not.
