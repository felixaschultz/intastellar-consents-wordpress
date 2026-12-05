# Plan: connect sites with a domain key instead of a stored user token

Status: proposal, December 2026. Replaces the "account" mode described in `ACCOUNT-API.md`.

## Why

Today the plugin stores the signing-in admin's **Intastellar user token** (encrypted) and uses it for
everything: consent log, billing, organisations. That token can reach every organisation the person
belongs to, and the site breaks when the person leaves or their token expires.

With a **domain key** (`inta_ck_…`, from `analytics/settings/api-keys.php`) the site holds a credential
that can only read **this one domain**, is revocable in the dashboard, and does not depend on any one
person. The user token is used once, to create the key, and then thrown away.

| | Today (user token) | Domain key |
|---|---|---|
| A leaked credential exposes | every organisation of that user | one domain's consent log |
| Admin leaves the organisation | site keeps their access, or breaks when the token expires | site keeps working; key revocable from the dashboard |
| Plan and organisation checks | plugin asks billing and getOrganisation with the user token | server answers for the key (one endpoint) |
| Which plan unlocks what | hard-coded in plugin and server | decided by the server only |

## Target flow

```
Admin clicks "Sign in with Intastellar" (login.js popup, unchanged)
  → WordPress verifies the token with Intastellar Accounts (unchanged)
  → POST api-keys.php { action: "connect", domain: <Main domain>, label: "WordPress · <site URL>" }
       Authorization: Bearer <user token>, X-User-Email: <email>
    ← 201 { key: "inta_ck_…", id, domain, prefix }
  → WordPress stores the key (encrypted) and DELETES the user token
  → GET /cmp/site  (X-Api-Key: inta_ck_…)
    ← { domain, organisation, plan, features }      ← new endpoint, see backend step 2
Afterwards every call uses only X-Api-Key.
```

## Backend changes (in order)

1. **Read an organisation's plan without a user token.** Today only
   `intastellarconsents.com/api/billing-subscription` knows the plan, and only with a user token. Add a
   server-side way: either a shared secret header on billing-subscription (`X-Internal-Key`, only from
   the API server's IP), or read the subscriptions table directly. Wrap it in one function,
   `organisationPlan(int $orgId): array { plan, status, current_period_end, cancel_at_period_end }`.
   Everything below uses it.

2. **New `GET /cmp/site`**, authenticated by the key (same `consentLogApiKey()` lookup as the consent
   log). Answers:

   ```json
   {
     "domain": "shop.example.com",
     "organisation": { "id": 12, "name": "Shop GmbH" },
     "plan": { "id": "starter", "name": "Starter", "status": "active",
               "current_period_end": 1767225600, "cancel_at_period_end": false },
     "features": { "consent_log": true, "ab_testing": true },
     "manage_url": "https://…/billing"
   }
   ```

   `features` is the single place that maps plans to features. The plugin stops hard-coding plan
   lists and only reads these booleans. Do **not** include `portal_url` here: a Stripe portal link
   manages billing, and a domain key must not grant that. `manage_url` is a plain dashboard link
   that asks the person to sign in. `401` when the key is revoked or unknown.

3. **`api-keys.php`**
   - `connect` exists. Add: if the organisation already has a key labelled for this site URL, revoke it
     first, so reconnecting does not pile up keys against the limit of 10 per domain.
   - New action **`revoke_self`**, authenticated by `X-Api-Key` alone (no `organisationId`, no user
     token): revokes the calling key. The plugin uses it on Disconnect and uninstall, when it no
     longer has a user token.
   - Connecting is allowed on every plan (also Free), so the plugin can show the plan and an upgrade
     hint. Features are gated by `features`, not by refusing keys.

4. **`consent-log.php`, key branch**: check `organisationPlan()` for the key's organisation and answer
   `402 plan_required` like the sign-in branch does. This closes the gap where a Free organisation
   could read the log through a key. (Select `k.org_id` in the key lookup.)

5. **`uc.js` / CDN**: ignore `window.INTA.experiment` unless the domain's organisation has
   `ab_testing` (same mapping as step 2).

6. **Fix before relying on it** (already flagged):
   - `api-keys.php` and `consent-log.php`: database password in the file, `display_errors` on.
   - `getOrganisation.php`: SQL injection, trusts `organisationMember` from the body. The plugin stops
     calling it with this plan, but the dashboard still does.

## Plugin changes

| Area | Change |
|---|---|
| Sign-in (`intastellar-account.php`) | After the token is verified, call `connect` with the Main domain and label `WordPress · <home URL>`. Store `{ key (encrypted), id, prefix, domain }` in `intastellarSiteKey`. Delete the user token. Keep only name/email/avatar from the sign-in to show "Connected by …". New mode `key` replaces `account` and the never-built `site`. |
| Errors at connect | `404` → "Add <domain> to your organisation in Intastellar Consents first" (link); `403` → not a member of the owning organisation; `409` → too many keys, revoke one in the dashboard. |
| Site info (`intastellar-billing.php` → `intastellar-site.php`) | Replace getOrganisation + billing-subscription with one call to `/cmp/site`, cached 12 h, fresh on every Account tab visit (as now). Drop the organisation picker: the key's domain decides the organisation. |
| Feature gates | Consent log and A/B testing read `features.consent_log` / `features.ab_testing`. Remove the hard-coded plan lists. Unknown (site info failed) still never blocks; the server decides. |
| Consent log (`intastellar-consent-log.php`) | Send only `X-Api-Key`. No `Authorization`, `X-User-Email`, `Organisation` or `?domain=` (the key decides the domain). The "wrong organisation" panel goes away; a `401` means the key was revoked → "Connect again". |
| Main domain changed | If `/cmp/site` reports a different domain than the Main domain setting, show "This site is connected for <old domain>" with a Reconnect button (revoke_self, then sign in again). |
| Disconnect / uninstall | `revoke_self` with the key (best effort, 5 s), then delete all local options. |
| Migration from 3.8.0 "account" mode | On the next Account tab visit, if a user token is stored and still valid: run `connect` automatically, store the key, delete the token. If it expired: show "Sign in again to finish connecting this site". Until then everything works as today. |
| Removed | `intastellarAccountSignIn`, `intastellarAccountOrganisations`, `intastellarAccountOrganisation`, the billing parser, and calls to getOrganisation and billing-subscription. |
| Readme | External services: sign-in (once), `api-keys.php` (connect, revoke), `/cmp/site`, consent log, each with what is sent. |

## Rollout

1. Backend steps 1–4 (and 6), deployed and tested with curl:
   - `connect` with a real user token returns a key;
   - `/cmp/site` with that key returns the plan and features;
   - `consent-log` with the key returns rows on a paid plan and `402` on Free;
   - `revoke_self` makes the key fail with `401`.
2. Plugin release with the changes above plus the migration. The plugin checks once whether
   `/cmp/site` exists. If it answers `404`, it stays in "account" mode, so a plugin update before the
   backend is live does not break anything.
3. Backend step 5 (runtime A/B enforcement) any time; it doesn't depend on the plugin.

## Tests to add

- Plugin: connect success / 404 / 403 / 409; token deleted after connect; key stored encrypted;
  site info cache and fresh fetch; feature gates from `features`; 401 → disconnected state; domain
  mismatch → reconnect prompt; migration from account mode (valid and expired token); revoke on
  Disconnect and uninstall.
- Backend: `revoke_self` cannot revoke another key; `/cmp/site` never returns `portal_url`; key branch
  of consent-log answers 402 on Free; reconnect replaces the previous key for the same site.

## Open questions

1. Where does the server read an organisation's plan from (backend step 1): a secret header on
   billing-subscription, or the subscriptions table?
2. Should "Manage subscription" stay in the plugin? With a key it can only be a link to the dashboard,
   where the person signs in, not a direct Stripe portal link.
3. Label format for keys created by the plugin: `WordPress · https://shop.example.com` is suggested so
   people recognise them in the dashboard's key list.
