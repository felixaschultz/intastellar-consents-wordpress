=== Intastellar Consents – GDPR Cookie Banner & Google Consent Mode ===
Contributors: intastellar
Tags: gdpr, cookie banner, cookie consent, google consent mode, ccpa
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free GDPR, CCPA, LGPD and POPIA cookie banner. Blocks tracking scripts until consent and supports Google Consent Mode v2.

== Description ==

[Intastellar Consents](https://www.intastellarsolutions.com/solutions/cookie-consents) shows a compliant cookie consent banner on your WordPress site and blocks non-essential scripts until your visitors say yes. Install it, add your privacy policy link, and the banner is live.

The banner adapts to where your visitors are:

* **GDPR and ePrivacy** (EU, UK, Switzerland): nothing non-essential runs before consent.
* **CCPA / CPRA** (California): adds the "Do Not Sell My Personal Information" option.
* **LGPD** (Brazil) and **POPIA** (South Africa).

= Five banner templates =

Pick the look in **Banner Settings** and see a live preview in your brand color:

* **Classic:** a centered card with your logo over a dimmed page.
* **Banner:** a full-width bar at the bottom.
* **Banner V2:** a floating card with category toggles.
* **Nova:** a floating dark card with a color you choose.
* **Premium:** a centered dialog tinted with your brand color.

Add your company name, logo and brand color under **Branding**, and choose the banner language or let it follow each visitor's browser.

= Google Consent Mode v2 =

Google Analytics, Google Ads and Google Tag Manager receive Consent Mode v2 signals that are updated the moment a visitor changes their choice.

= Works with your other plugins =

* **WP Consent API:** the plugin registers as your consent provider and passes every choice on, so plugins that ask the WP Consent API (Site Kit, WooCommerce and others) respect it.
* **WooCommerce:** cart and checkout keep working whatever visitors choose. If order attribution would set its tracking cookies before consent, the plugin tells you and installs the WP Consent API for you in one click.
* Google Analytics, Google Tag Manager, Meta Pixel, Microsoft Clarity and UET, HubSpot, Matomo and more are blocked until consent.

= Cookie table for your privacy policy =

Copy the `[intastellar_cookie_table]` shortcode from the Privacy Policy tab into your privacy policy. It shows the cookies found on your domain, grouped by category, and stays up to date.

= Free, with optional paid features =

The cookie banner, all templates, Google Consent Mode, script blocking, the cookie table and every setting in this plugin are free, with no limit on visitors.

Two features use your Intastellar account and are part of the paid Intastellar Consents plans. Sign in on the **Account** tab to use them:

* **Consent log** (Personal plan and up): every consent decision on your site with date, choice, categories, regulation and country. Filter it and export it as CSV as proof of consent.
* **A/B testing** (Starter plan and up): test a second banner variant against your current one, see which gets more consent, and apply the winner in one click.

Signing in is optional. Without an account the banner works exactly the same. See [plans and prices](https://intastellar.eu/pricing).

= Translated =

The plugin admin is fully translated into Danish, Dutch, French, German, Italian, Polish, Portuguese (Portugal) and Spanish, and follows your WordPress language. The banner itself speaks many more languages.

== Installation ==

1. In your WordPress dashboard, go to **Plugins → Add New**.
2. Search for "Intastellar Consents", click **Install Now**, then **Activate**.
3. Open **Intastellar CMP** in the admin menu.
4. On the **Privacy Policy** tab, add the link to your privacy policy. The banner appears on your site as soon as it is saved.
5. Optional: choose a template in **Banner Settings** and your logo and color in **Branding**.

== Frequently Asked Questions ==

= Does this plugin make my site GDPR compliant? =

It covers the cookie side: consent before non-essential cookies, no pre-ticked boxes, script blocking and consent signals for Google. Full compliance also depends on your privacy policy and how your other tools are set up.

= Is it free? =

Yes. The banner and all its settings are free, with no visitor limit. Only the consent log and A/B testing need a paid Intastellar Consents plan, and you can use the plugin without an Intastellar account.

= Why doesn't the banner show up? =

The banner only appears once a privacy policy URL is set on the **Privacy Policy** tab. Also check that the **Main domain** in Banner Settings matches your site's domain.

= Does it work with WooCommerce? =

Yes. WooCommerce's own cookies for the cart and checkout are treated as necessary, so the shop keeps working. WooCommerce's order attribution only waits for marketing consent when the free WP Consent API plugin is active; the Dashboard tab tells you if it is missing and can install it for you.

= Does it support Google Consent Mode v2? =

Yes, including the ad_user_data and ad_personalization signals. Signals are updated as soon as a visitor changes their choice.

= What about CCPA / CPRA? =

Visitors from California see a "Do Not Sell My Personal Information" option, and consent signals are adjusted when they use it.

= Can I prove that visitors consented? =

Yes, with the consent log (Personal plan and up). It lists every decision for your domain, and you can export it as CSV.

= Where is the consent data stored? =

Consent decisions are stored by Intastellar, hosted in the EU. The plugin itself stores no visitor data in your WordPress database; A/B testing only keeps anonymous counts per variant.

== Privacy & Data Handling ==

The plugin stores no personal data of your visitors in your WordPress database. Consent decisions are handled and stored by Intastellar Consents.

Website owners remain responsible for their overall site configuration, cookie usage and privacy policy.

== External services ==

This plugin relies on the Intastellar Consents service, operated by Intastellar Solutions, International. [Terms of service](https://www.intastellarsolutions.com/about/legal/terms) · [Privacy policy](https://www.intastellarsolutions.com/about/legal/privacy)

**The cookie banner (every visitor, every page):** the banner script is loaded from https://consents.cdn.intastellarsolutions.com and its styles from https://downloads.intastellarsolutions.com. The banner records each visitor's consent decision with Intastellar, which is what makes the consent log possible. No tracking, analytics or marketing cookies are set before consent.

**Cookie table (only on pages with the [intastellar_cookie_table] shortcode):** WordPress asks https://www.intastellarconsents.com/api/cookie-banner for the cookie list of the domain in the shortcode, and caches it for 2 hours.

**Intastellar account (optional, only when you use the Account tab):**

* Opening the Account tab while not signed in loads the "Sign in with Intastellar" script from https://account.api.intastellarsolutions.com. Signing in happens in a window on https://www.intastellaraccounts.com; your password never reaches WordPress.
* After you sign in, WordPress checks the sign-in with https://apis.intastellaraccounts.com and stores the sign-in token (encrypted), your name, email address and profile picture URL in your WordPress database. The sign-in is checked again about every 12 hours.
* Organisation and plan: WordPress asks https://apis.intastellarsolutions.com/analytics/settings/getOrganisation for your organisations (sending your sign-in token and email address) and https://www.intastellarconsents.com/api/billing-subscription for the plan of the selected organisation (sending your sign-in token and the organisation ID). This happens when you open the Account tab and about every 12 hours.
* Consent log: when you open the Consent log tab, WordPress requests your site's consent decisions from https://apis.intastellarsolutions.com/cmp/consent-log, sending your sign-in token, your Intastellar user ID and email address, the selected organisation, your site's domain and the selected date range. The decisions are shown to you and, if you export them, written to a CSV file; they are not stored in WordPress.
* Signing out or deleting the plugin removes all of this from your WordPress database.

== Screenshots ==

1. The Dashboard tab: banner status, domain, language and privacy policy at a glance.
2. Branding: company name, logo and brand color.
3. Banner Settings: template, placement, language and cookie notice text.
4. The Consent Status widget on the WordPress dashboard.

== Changelog ==
= 3.8.0 =
* Tested with WordPress 7.2.
* New banner templates: Nova (floating dark card with a configurable card color) and Premium (centered dialog tinted with your brand color).
* New: A/B testing (Intastellar Consents Starter plan and up; sign in on the Account tab). Test a second banner variant (template, placement, notice text) against your current banner, choose the traffic split, see accept rates per variant with statistical confidence, and apply the winner in one click. Results are anonymous per-session counts; no cookies or personal data are stored.
* Translations: the whole plugin is now fully translated into Danish, German, Spanish, French, Italian, Dutch, Polish and Portuguese (Portugal), including the new A/B testing and banner template screens.
* Fix: Bundled translations were never loaded because the language files used a different name than the plugin's text domain.
* Saving indicator: the clicked button shows a spinner and all buttons are disabled while settings are being saved, preventing double submits.
* New: Consent log tab. See every consent decision on your site as recorded by Intastellar (date, decision, accepted categories, regulation, country, pseudonymous visitor ID), filter by date range and bots, and export it as CSV as proof of consent. Requires signing in with your Intastellar account and an Intastellar Consents plan that includes the consent log (Personal or higher); the banner itself stays free.
* New: Account tab. Sign in with your Intastellar account ("Sign in with Intastellar") to see your organisation and Intastellar Consents plan and to use the consent log and A/B testing. Signing in is optional; the banner works the same without it.
* Fix: Plugin data is now removed when the plugin is deleted (the uninstall routine was in the wrong folder and never ran). It now also removes A/B test results and the account connection.
* WooCommerce: the Dashboard tab and the dashboard widget warn when WooCommerce order attribution would set its tracking cookies (sbjs_) before consent because the WP Consent API plugin is missing, with a button to install or activate it. With the WP Consent API active, order attribution waits for your visitors' marketing consent.
* Security: Intastellar sign-in and site tokens are stored encrypted (AES-256-GCM, keyed from wp-config.php), so a copy of the database alone cannot be used to access your Intastellar account.
* Security: Stricter validation of banner settings (placement, language, notice text, domain and cookie list accept only valid values) and stricter escaping of the banner configuration printed on your pages.
* Security: The activation redirect only runs for administrators, never during AJAX or cron requests.
* Fix: Logo, privacy policy and CCPA links with query strings are no longer changed when saved.
* Fix: The cookie table shortcode no longer slows pages down when the Intastellar API is unreachable (shorter timeout, failures remembered for 5 minutes).
* New Intastellar Consents logo in the admin.
* Redesigned admin: new header and navigation, card-based settings, visual banner template picker with live brand-color previews, sticky save bar.
* Branding: logo can now be removed again; media picker only shows images.
* Fix: Company name and "Open in new window" for the privacy link are now saved correctly.
* Fix: Saving one settings page no longer resets CCPA and other settings managed elsewhere.
* Fix: Broken logo in the admin header and wrong year in the admin footer.
* Fix: Plugin version is read from the main plugin file (assets were cache-busted with an empty version).
* Removed debug logging, console output and an outdated external version check from the admin.
* Admin scripts no longer rely on deprecated jQuery shorthands (clean with jQuery Migrate 3.6 in WordPress 7.2).
= 3.7.2 =
Added cookie disclosure table shortcode [intastellar_cookie_table domain="example.com"]. Copy the shortcode directly from the Privacy Policy admin page to embed a live cookie table in your privacy policy.
= 3.7.1 =
Added support for WP Consent API
= 3.7.0 =
Implemented A/B testing feature. Support for LGPD and POPIA.
= 3.6.0 =
Refactored the admin panel & added a dashboard widget. Refactored all the layout of the plugin.
= 3.5.4 =
Added a dashboard widget to the admin panel & updated the screenshots.
= 3.5.3 =
Fixed a bug where the plugin was not showing up in the admin panel.
= 3.5.2 =
Fixed a bug where the plugin was not showing up in the admin panel.
= 3.5.1 =
Fixed a bug where the plugin was not showing up in the admin panel.
= 3.5.0 =
* Added “Ask for review on WordPress.org” prompt in the plugin admin (shown after 7 days of use).
* Added support for multiple admin languages: Danish, German, French, Spanish, Italian, Dutch, Polish, and Portuguese (Portugal).
* Updated readme with supported WordPress languages.
= 3.4.2 =
Fixed small bugs and updated the plugin's readme file.
= 3.4.1 =
Fixed small styling bugs.
= 3.4.0 =
Added new feature to the plugin, where you can add a company name to the cookie overview list.
= 3.3.9 =
Fixed logo path
= 3.3.8 =
Bug fixes, missing logo
= 3.3.7 =
General bug fixes
= 3.3.6 =
Added support for new languages & banner styles. General bug fixing
= 3.3.2 =
Added a new feature to the plugin, where you can upload or select a logo from the media library.
= 3.3.1 =
Fixed a bug where the cookie banner was not showing up & fixed small styling bugs.
= 3.3.0 =
We've updated the plugin to support the latest WordPress version, added support for Spanish language and added the possibility to choose a banner style.
= 3.2.2 =
Removed the advanced view settings because of a bug.
= 3.2.1 =
Fixed a bug where the cookie banner was not showing up.
= 3.2.0 =
Updated plugin to support root domain feature as well as the new cookie banner script.
= 3.0.1 =
Fixed a bug where the cookie banner was not showing up.
= 3.0.0 =
Updated the plugin to the latest Cookie Consent script.
= 2.1.1 =
Fixed some minor errors
= 2.1.0 =
Added the ability to add a company name for the cookie overview list. Then we updated the cookie banner file link to a new one.
= 2.0.0 =
In this version we've redesigned the admin page for the plugin. We have categorized everything into: branding, intro, settings, and privacy policy.
= 1.1.1 =
Fixed a bug where the main script was loaded inside the admin panel and update page.
= 1.1.0 =
Added on the intro page the possibility to add the Privacy Policy link, and on the settings page the option to start with the cookie settings page directly.
= 1.0.2 =
Added CCPA – California Consumer Privacy Act to the banner. It is currently under development and only shows the user a link to your CCPA policy.
= 1.0.1 =
Added a source parameter to the script to find out, which plugin source the outgoing link is coming from.
= 1.0 =
Created the plugins menu as well as the settings page and the plugin in itself.

== Upgrade Notice ==
= 3.8.0 =
Redesigned admin, Nova and Premium templates, full translations, optional Intastellar account with consent log and A/B testing, WooCommerce check and security hardening. Tested with WordPress 7.2.
= 3.7.2 =
New: Cookie disclosure table shortcode for your privacy policy page.
= 3.6.0 =
New: Refactored the admin panel & added a dashboard widget. Refactored all the layout of the plugin.
= 3.5.0 =
New: “Ask for review” prompt in the admin, plus admin translations for Danish, German, French, Spanish, Italian, Dutch, Polish, and Portuguese.
= 2.0.0 =
In this version we've redesigned the admin page for the plugin. We have categorized everything into: branding, intro, settings, and privacy policy.
= 1.0.2 =
Added CCPA – California Consumer Privacy Act to the banner. It is currently under development and only shows the user a link to your CCPA policy.
= 1.0.1 =
Added a source parameter to the script to find out, which plugin source the outgoing link is coming from.
= 1.0 =
We've updated the settings page: you can now change your color, add a custom logo, add a link to your privacy policy, and more.