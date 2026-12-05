# Local development

Tooling for testing the plugin locally. This folder is not part of the SVN-published
`trunk/`, `tags/` or `assets/` folders, so nothing here ships to wordpress.org.

## Run the plugin in WordPress Playground

Requires Node 20 or newer. From the repository root:

```sh
npx @wp-playground/cli@latest server \
  --wp=beta \
  --php=8.3 \
  --port=9400 \
  --mount=./trunk:/wordpress/wp-content/plugins/intastellar-gdpr-cookie-banner \
  --mount=./dev/mu-plugins:/wordpress/wp-content/mu-plugins \
  --blueprint=./dev/playground-blueprint.json
```

Then open http://127.0.0.1:9400. You are logged in as admin and land on the plugin dashboard.

- `--wp` picks the WordPress version: `latest`, `beta`, `nightly`, or a version number such as `7.2`.
- `trunk/` is mounted, not copied, so edits show up after a page refresh.
- The site is in memory and resets each time the server restarts.
- `dev/mu-plugins` holds the mock account API (see below). Leave out that `--mount` line to test against the real API.

## What the blueprint sets up

`playground-blueprint.json`:

- logs in as admin and activates the plugin;
- sets a privacy policy URL, so the banner shows on the front end;
- sets the brand color to the default Intastellar gold (`#c09f53`);
- sets `intastellarCCPA` to `keepme`, so you can confirm settings managed elsewhere survive saving the other pages;
- sets the activation date in the future, which hides the "leave a review" banner.

This is separate from `assets/blueprints/blueprint.json`, which is the wordpress.org live preview.

## Test with WooCommerce

`playground-woocommerce.json` installs WooCommerce (setup wizard skipped, "coming soon" mode off,
order attribution on) and creates one product. It deliberately does **not** install the WP Consent
API, so you can see the warning and test the install button. Run it like the main blueprint, with the
blueprint swapped:

```sh
npx @wp-playground/cli@latest server \
  --wp=beta \
  --php=8.3 \
  --port=9400 \
  --mount=./trunk:/wordpress/wp-content/plugins/intastellar-gdpr-cookie-banner \
  --blueprint=./dev/playground-woocommerce.json
```

The first start takes longer because WooCommerce is downloaded.

Checklist (use a private window for the shop, so you visit it as a logged-out customer):

1. **Warning:** the plugin's Dashboard tab shows "WooCommerce sets tracking cookies before consent" with
   **Install WP Consent API**, and the WordPress dashboard widget shows a one-line warning.
2. **The problem, before the fix:** open the shop in a private window and do not touch the banner.
   DevTools → Application → Cookies shows `sbjs_*` cookies already. That is what the warning is about.
3. **Install:** click **Install WP Consent API**, then activate it on the screen WordPress shows. The
   Dashboard tab now shows the green line "WooCommerce order attribution waits for your visitors'
   marketing consent".
4. **Consent is respected:** new private window, open the shop.
   - Before deciding: no `sbjs_*` cookies.
   - **Decline all**, then browse a few pages: still no `sbjs_*` cookies.
   - New private window, **Accept all**, browse a page: `sbjs_*` cookies appear.
   - In the console, `wp_has_consent('marketing')` returns `true` after accepting and `false` after declining.
5. **Shop still works** after both decisions: add the test product to the cart, open the cart and
   checkout pages. The WooCommerce cookies (`woocommerce_cart_hash`, `woocommerce_items_in_cart`,
   `wp_woocommerce_session_*`) are set in both cases; they are needed for the cart.
6. **Attribution off:** WooCommerce → Settings → Advanced → Features, turn off order attribution.
   Deactivate the WP Consent API: no warning, because nothing is tracked.

## Mock account API

The Account tab connects the site to an Intastellar account. The backend endpoints it needs are
described in [`ACCOUNT-API.md`](ACCOUNT-API.md). Until they are live,
`mu-plugins/intastellar-mock-api.php` answers them inside WordPress:

- The real **Sign in with Intastellar** button works: the mock checks the token with
  `apis.intastellaraccounts.com/verify`, like the real backend will, and shows your real name and email.
  Only the plan comes from the mock.
- **Simulate sign-in (mock API)** skips the popup and connects as "Mock User". Use it offline or to
  test without an Intastellar account.
- A blue notice on the plugin pages shows the current scenario and links to switch it:

  | Scenario       | What the mock API does                                     |
  |----------------|------------------------------------------------------------|
  | `pro`          | Pro plan, 4 features (default)                              |
  | `free`         | Free plan, no features                                      |
  | `business`     | Business plan, all 5 features                               |
  | `revoke`       | Plan check answers 401, as if the site was removed in the account |
  | `down`         | Every request fails, as if the API were unreachable        |
  | `domain_taken` | Connect fails with "already connected to another account"  |
  | `reset`        | Back to `pro`                                               |

After switching plans, click **Refresh plan** on the Account tab (the plugin otherwise checks every 12 hours).

Without the mock, the plugin has no Consents API to talk to (`INTASTELLAR_CONSENTS_API_URL` is empty)
and runs in "account" mode: signing in verifies the token with Intastellar Accounts, saves it and shows
you as signed in, with plan features marked "coming soon". See `ACCOUNT-API.md`.

The real "Sign in with Intastellar" button also renders, but on `127.0.0.1` the SDK loads its
stylesheet from the local site, so it looks unstyled there.

## Manual test checklist

1. **Banner Settings:** select each template and save, then check the banner on the site in a private window. For Nova, change the card color and confirm the banner uses it.
2. **Branding:** change the company name, brand color and logo, save, and reload. All three should persist.
3. **Privacy Policy:** tick "Open in new window" and save. It should stay ticked.
4. **Settings carried between pages:** after saving each page, open `/wp-admin/options.php` and confirm `intastellarCCPA` is still `keepme`.
5. **Console:** keep the browser console open in wp-admin. There should be no errors and no jQuery Migrate warnings.
6. **WordPress Dashboard:** the layout should not be shifted, and the Consent Status widget should show its icon.
7. **A/B testing:** set variant B to a different template and start the test. Open the site in private windows until both variants have appeared (the assigned variant is in `window.INTA.experimentVariant`), accept or decline, then check the counts on the A/B Testing page. Try "Apply variant B" and confirm Banner Settings now shows variant B's template.
8. **Account:** with the mock API, click Simulate sign-in. The tab should show Mock User, the Pro plan and 4 included features, and the topbar a "Pro" badge. Check the page source of the front end for `"siteId":"site_…"`. Switch to `business` and click Refresh plan; then `down` and Refresh plan (connection stays, warning shown); then `revoke` and Refresh plan (connection removed). Connect again and click Disconnect.
9. **Consent log:** signed in with a real Intastellar account, open the Consent log tab. If it shows an error, the text after it is the API's own answer. If the table is empty but "API response (for troubleshooting)" is open, the response format needs mapping (see `ACCOUNT-API.md`). Try paging, the date filter and Export CSV.
10. **Mobile:** narrow the window below 782px. The tabs scroll, and the template cards show two per row.
