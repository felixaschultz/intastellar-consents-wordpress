<?php
if (! defined('ABSPATH')) exit;

/** Main plugin bootstrap path (WordPress identifies the plugin by this file). */
if (! defined('INTASTELLAR_CONSENTS_PLUGIN_FILE')) {
    define('INTASTELLAR_CONSENTS_PLUGIN_FILE', dirname(__DIR__) . '/intastellar-consents.php');
}

/**
 * WP Consent API: register as a consent management provider (CMP).
 *
 * Requires the WP Consent API plugin (https://wordpress.org/plugins/wp-consent-api/)
 * to be active for Site Kit and other integrations to detect consent state.
 * uc.js should call wp_set_consent() and may override window.wp_consent_type.
 *
 * @see https://wordpress.org/plugins/wp-consent-api/
 */
add_filter(
    'wp_consent_api_registered_' . plugin_basename(INTASTELLAR_CONSENTS_PLUGIN_FILE),
    '__return_true'
);

add_filter('wp_get_consent_type', 'intastellar_wp_consent_type');

/**
 * Default consent model for this CMP (opt-in). uc.js may override window.wp_consent_type
 * on the client when the visitor region uses opt-out (e.g. CCPA).
 *
 * @param string $consent_type Existing consent type from other filters.
 */
function intastellar_wp_consent_type($consent_type)
{
    if ($consent_type !== '') {
        return $consent_type;
    }

    return 'optin';
}

require_once(ABSPATH . 'wp-admin/includes/plugin.php');

/**
 * Plugin version, read from the main plugin file header (cached per request).
 */
function intastellar_plugin_version()
{
    static $version = null;
    if ($version === null) {
        $plugin_data = get_plugin_data(INTASTELLAR_CONSENTS_PLUGIN_FILE, false, false);
        $version = isset($plugin_data['Version']) ? $plugin_data['Version'] : '';
    }
    return $version;
}

/**
 * Banner templates supported by the Intastellar Consents runtime (uc.js / cb.js).
 * Keys are the values passed to window.INTA.settings.design.
 */
function intastellar_banner_templates()
{
    return array(
        'overlay'  => array(
            'label'       => __('Classic', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Centered card in your brand color with your logo, over a dimmed page.', 'intastellar-gdpr-cookie-banner'),
        ),
        'banner'   => array(
            'label'       => __('Banner', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Full-width bottom bar with the buttons in a white column.', 'intastellar-gdpr-cookie-banner'),
        ),
        'bannerV2' => array(
            'label'       => __('Banner V2', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Floating card with your logo, buttons and category toggles.', 'intastellar-gdpr-cookie-banner'),
        ),
        'nova'     => array(
            'label'       => __('Nova', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Floating dark card with a bold, modern look.', 'intastellar-gdpr-cookie-banner'),
            'badge'       => __('New', 'intastellar-gdpr-cookie-banner'),
        ),
        'premium'  => array(
            'label'       => __('Premium', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Centered dialog with tinted brand colors.', 'intastellar-gdpr-cookie-banner'),
            'badge'       => __('New', 'intastellar-gdpr-cookie-banner'),
        ),
    );
}

/** Banner placement: "ltr" (left) or "rtl" (right). */
function intastellar_sanitize_position($value)
{
    return $value === 'rtl' ? 'rtl' : 'ltr';
}

/** Banner language: one of intastellar_banner_languages(), else "auto". */
function intastellar_sanitize_language($value)
{
    $value = is_string($value) ? $value : '';
    return array_key_exists($value, intastellar_banner_languages()) ? $value : 'auto';
}

/** Yes/no setting stored as "true" / "false". */
function intastellar_sanitize_true_false($value)
{
    return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
}

/** Checkbox stored as "true", or "" when unticked. */
function intastellar_sanitize_checkbox($value)
{
    return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : '';
}

/** Domain such as "example.com": no scheme, path or characters a host name cannot contain. */
function intastellar_sanitize_domain($value)
{
    $value = strtolower(trim(preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', (string) $value)));
    $value = preg_replace('#[/?\#].*$#', '', $value);
    return preg_replace('/[^a-z0-9.\-:]/', '', $value);
}

/**
 * Only accept known template keys; fall back to the default "overlay" template.
 */
function intastellar_sanitize_banner_style($value)
{
    $value = sanitize_text_field((string) $value);
    return array_key_exists($value, intastellar_banner_templates()) ? $value : 'overlay';
}

/**
 * Every option in the shared settings group. options.php resets any registered option
 * that is missing from a submitted form, so each settings form re-posts the ones it
 * does not edit (see intastellar_render_hidden_option_fields()).
 */
function intastellar_registered_option_names()
{
    return array(
        'intastellarCustomIcon',
        'intastellarCookieBannerColor',
        'intastellarCookieBanner-brandName',
        'intastellarPrivacyLink',
        'intastellarPrivacyLink-checkbox',
        'intastellarSetCookiePosition',
        'intastellarDisplayCookieNoticeText',
        'intastellarSelectLanguage',
        'intastellarCCPA',
        'intastellarCCPAUrl',
        'intastellarDisplayCookieAdvenced',
        'intastellarCCPAcollection',
        'intastellarCookieList',
        'intastellarSiteRoot',
        'intastellarBannerStyle',
        'intastellarNovaBackgroundColor',
        'intastellarPluginVersion',
    );
}

/**
 * Output hidden inputs for all registered options except those edited on the current page.
 *
 * @param string[] $edited Option names rendered as visible fields by the page.
 */
function intastellar_render_hidden_option_fields($edited)
{
    foreach (array_diff(intastellar_registered_option_names(), $edited) as $option) {
        printf(
            '<input type="hidden" name="%s" value="%s">',
            esc_attr($option),
            esc_attr((string) get_option($option, ''))
        );
    }
}

function intastellarSettingsRegistration()
{
    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCustomIcon', array(
        'type' => 'string',
        'sanitize_callback' => 'esc_url_raw',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCookieBannerColor', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_hex_color',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCookieBanner-brandName', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarPrivacyLink', array(
        'type' => 'string',
        'sanitize_callback' => 'esc_url_raw',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarPrivacyLink-checkbox', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_checkbox',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarSetCookiePosition', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_position',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarDisplayCookieNoticeText', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_true_false',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarSelectLanguage', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_language',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCCPA', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCCPAUrl', array(
        'type' => 'string',
        'sanitize_callback' => 'esc_url_raw',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarDisplayCookieAdvenced', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCCPAcollection', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarCookieList', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_textarea_field',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarSiteRoot', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_domain',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarBannerStyle', array(
        'type' => 'string',
        'sanitize_callback' => 'intastellar_sanitize_banner_style',
        'default' => 'overlay',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarNovaBackgroundColor', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_hex_color',
    ));

    register_setting('intastellar-gdpr-cookie-banner_plugin_options-group', 'intastellarPluginVersion', array(
        'type' => 'string',
        'sanitize_callback' => 'sanitize_text_field',
        'default' => '3.3.7'
    ));
}

/**
 * One-time migration: set activation timestamp for sites that were updated
 * (activation hook does not run on update, so the option was never set).
 */
function intastellar_maybe_set_activation_timestamp()
{
    if (get_option('intastellar_plugin_activated_at')) {
        return;
    }
    // Set to 8 days ago so the review prompt shows immediately for existing installs.
    update_option('intastellar_plugin_activated_at', time() - (8 * DAY_IN_SECONDS));
}
add_action('admin_init', 'intastellar_maybe_set_activation_timestamp', 0);

/**
 * Redirect to plugin Dashboard page after activation and show success message.
 */
function intastellar_activation_redirect()
{
    if (! get_transient('intastellar_activation_redirect')) {
        return;
    }
    // Only an administrator's next page load, never AJAX, cron or another user's request.
    if (wp_doing_ajax() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI) || ! current_user_can('manage_options')) {
        return;
    }
    if (isset($_GET['activate-multi'])) {
        delete_transient('intastellar_activation_redirect');
        return;
    }
    delete_transient('intastellar_activation_redirect');
    wp_safe_redirect(admin_url('admin.php?page=intastellar-gdpr-cookie-banner&intastellar_activated=1'));
    exit;
}
add_action('admin_init', 'intastellar_activation_redirect', 1);

/**
 * Show success notice after activation: "Successful activation. Please add your privacy policy."
 */
function intastellar_activation_success_notice()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (! $screen || strpos($screen->id, 'intastellar-gdpr-cookie-banner') === false) {
        return;
    }
    if (! isset($_GET['intastellar_activated']) || $_GET['intastellar_activated'] !== '1') {
        return;
    }
    $message = __('Successful activation. Please add your privacy policy.', 'intastellar-gdpr-cookie-banner');
    printf(
        '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
        esc_html($message)
    );
}
add_action('admin_notices', 'intastellar_activation_success_notice');

/**
 * Whether a valid privacy policy URL is configured.
 * The banner is only shown on the front-end when this returns true.
 */
function intastellar_has_valid_privacy_policy()
{
    $url = get_option('intastellarPrivacyLink');
    if (! is_string($url) || trim($url) === '') {
        return false;
    }
    $url = trim($url);
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    return esc_url_raw($url) !== '';
}

/**
 * Show "Your site is now GDPR compliant" when a valid privacy policy is set.
 * Shown across the admin (including dashboard) when the user is logged in.
 */
function intastellar_gdpr_compliant_notice()
{
    if (! is_user_logged_in()) {
        return;
    }
    if (! intastellar_has_valid_privacy_policy()) {
        return;
    }
    $site_url = home_url('/');
    $link_text = __('View your site', 'intastellar-gdpr-cookie-banner');
    $link = sprintf(
        '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
        esc_url($site_url),
        esc_html($link_text)
    );
    $message = sprintf(
        /* translators: %s: link to the front-end of the site */
        __('Your site is now GDPR compliant. %s to see the banner.', 'intastellar-gdpr-cookie-banner'),
        $link
    );
    printf(
        '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
        wp_kses($message, array('a' => array('href' => array(), 'target' => array(), 'rel' => array())))
    );
}
//add_action('admin_notices', 'intastellar_gdpr_compliant_notice');

/**
 * Build the GDPR compliant message HTML (shared by notice and dashboard widget).
 */
function intastellar_gdpr_compliant_message_html()
{
    $site_url = home_url('/');
    $link_text = __('View your site', 'intastellar-gdpr-cookie-banner');
    $link = sprintf(
        '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
        esc_url($site_url),
        esc_html($link_text)
    );
    return sprintf(
        /* translators: %s: link to the front-end of the site */
        __('Consent setup complete. Banner is active on the front-end.', 'intastellar-gdpr-cookie-banner'),
        $link
    );
}

/**
 * Dashboard widget: show Intastellar Consents status, privacy link, and link to plugin settings.
 */
function intastellar_dashboard_widget_render()
{
    if (! is_user_logged_in() || ! current_user_can('manage_options')) {
        return;
    }

    $settings_url = admin_url('admin.php?page=intastellar-gdpr-cookie-banner');
    $privacy_url  = admin_url('admin.php?page=intastellar-gdpr-cookie-banner/privacy');
    if (! function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $main_file    = dirname(dirname(__FILE__)) . '/intastellar-consents.php';
    $privacy_set   = intastellar_has_valid_privacy_policy();
    $plugin_active = file_exists($main_file) && is_plugin_active(plugin_basename($main_file)) && $privacy_set;
    $allowed_a    = array('a' => array('href' => array(), 'target' => array(), 'rel' => array()));

    // Domain (compute early for grid)
    $detected_domain   = wp_parse_url(home_url(), PHP_URL_HOST);
    $configured_domain = is_string(get_option('intastellarSiteRoot')) ? trim(get_option('intastellarSiteRoot')) : '';
    if ($configured_domain !== '') {
        $configured_domain = preg_replace('#^https?://#i', '', $configured_domain);
        $configured_domain = trim($configured_domain, "/ \t\n\r");
    }
    $detected_normalized   = $detected_domain ? strtolower($detected_domain) : '';
    $configured_normalized = $configured_domain !== '' ? strtolower($configured_domain) : $detected_normalized;
    $domains_match         = ($detected_normalized === $configured_normalized);
    $display_configured    = $configured_domain !== '' ? $configured_domain : ($detected_domain ? $detected_domain : '—');

    // Language / locale
    $locale_to_key = array(
        'da_DK' => 'danish',
        'da' => 'danish',
        'en_US' => 'english',
        'en_GB' => 'english',
        'en' => 'english',
        'de_DE' => 'german',
        'de' => 'german',
        'fr_FR' => 'french',
        'fr' => 'french',
        'nl_NL' => 'dutch',
        'nl' => 'dutch',
        'fi_FI' => 'finnish',
        'fi' => 'finnish',
        'it_IT' => 'italian',
        'it' => 'italian',
        'nb_NO' => 'norwegian',
        'nn_NO' => 'norwegian',
        'no' => 'norwegian',
        'ru_RU' => 'russian',
        'ru' => 'russian',
        'es_ES' => 'spanish',
        'es' => 'spanish',
        'sv_SE' => 'swedish',
        'sv' => 'swedish',
    );
    $key_to_label = array(
        'danish' => __('Danish', 'intastellar-gdpr-cookie-banner'),
        'dutch' => __('Dutch', 'intastellar-gdpr-cookie-banner'),
        'english' => __('English', 'intastellar-gdpr-cookie-banner'),
        'finnish' => __('Finnish', 'intastellar-gdpr-cookie-banner'),
        'french' => __('French', 'intastellar-gdpr-cookie-banner'),
        'german' => __('German', 'intastellar-gdpr-cookie-banner'),
        'italian' => __('Italian', 'intastellar-gdpr-cookie-banner'),
        'norwegian' => __('Norwegian', 'intastellar-gdpr-cookie-banner'),
        'russian' => __('Russian', 'intastellar-gdpr-cookie-banner'),
        'spanish' => __('Spanish', 'intastellar-gdpr-cookie-banner'),
        'swedish' => __('Swedish', 'intastellar-gdpr-cookie-banner'),
    );
    $site_locale   = get_locale();
    $site_lang_key = isset($locale_to_key[$site_locale]) ? $locale_to_key[$site_locale] : (isset($locale_to_key[substr($site_locale, 0, 2)]) ? $locale_to_key[substr($site_locale, 0, 2)] : '');
    $site_lang_label = isset($key_to_label[$site_lang_key]) ? $key_to_label[$site_lang_key] : $site_locale;
    $banner_lang   = is_string(get_option('intastellarSelectLanguage')) ? trim(strtolower(get_option('intastellarSelectLanguage'))) : 'auto';
    $banner_label  = $banner_lang === 'auto' ? $site_lang_label . ' (' . __('auto', 'intastellar-gdpr-cookie-banner') . ')' : (isset($key_to_label[$banner_lang]) ? $key_to_label[$banner_lang] : $banner_lang);
    $langs_match   = ($banner_lang === 'auto') || ($site_lang_key !== '' && $banner_lang === $site_lang_key);

    echo '<div class="intastellar-dashboard-widget">';

    // Highlighted grid: Privacy policy link, Banner on front-end, Detected domain
    echo '<div class="intastellar-dashboard-widget__grid">';
    $privacy_value = $privacy_set ? __('Set', 'intastellar-gdpr-cookie-banner') : __('Missing', 'intastellar-gdpr-cookie-banner');
    $privacy_state = $privacy_set ? 'intastellar-dashboard-widget__card--ok' : 'intastellar-dashboard-widget__card--warning';
    echo '<div class="intastellar-dashboard-widget__card ' . esc_attr($privacy_state) . '">';
    echo '<span class="intastellar-dashboard-widget__card-label">' . esc_html__('Privacy policy link', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-dashboard-widget__card-value">' . esc_html($privacy_value) . '</span>';
    echo '</div>';
    $banner_value = $plugin_active ? __('Active', 'intastellar-gdpr-cookie-banner') : __('Inactive', 'intastellar-gdpr-cookie-banner');
    $banner_state = $plugin_active ? 'intastellar-dashboard-widget__card--ok' : 'intastellar-dashboard-widget__card--warning';
    echo '<div class="intastellar-dashboard-widget__card ' . esc_attr($banner_state) . '">';
    echo '<span class="intastellar-dashboard-widget__card-label">' . esc_html__('Banner Status', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-dashboard-widget__card-value">' . esc_html($banner_value) . '</span>';
    echo '</div>';
    $domain_mismatch = ($detected_normalized !== '' && $configured_domain !== '' && ! $domains_match);
    $domain_value = $detected_domain ? $detected_domain : '—';
    $domain_state = $domain_mismatch ? 'intastellar-dashboard-widget__card--error' : 'intastellar-dashboard-widget__card--ok';
    echo '<div class="intastellar-dashboard-widget__card ' . esc_attr($domain_state) . '">';
    echo '<span class="intastellar-dashboard-widget__card-label">' . esc_html__('Detected domain', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-dashboard-widget__card-value">' . esc_html($domain_value) . '</span>';
    echo '</div>';
    echo '</div>';

    // Domain match verdict (the big one for GDPR)
    if ($domain_mismatch) {
        echo '<p class="intastellar-dashboard-widget__verdict intastellar-dashboard-widget__verdict--error">';
        echo '&#x26A0;&#xFE0F; ' . esc_html__('Domain mismatch detected', 'intastellar-gdpr-cookie-banner');
        echo '</p>';
        echo '<p class="intastellar-dashboard-widget__verdict-note">' . esc_html__('Banner may not load or consent may be invalid.', 'intastellar-gdpr-cookie-banner') . '</p>';
    } else {
        echo '<p class="intastellar-dashboard-widget__verdict intastellar-dashboard-widget__verdict--ok">';
        echo '&#x2705; ' . esc_html__('Domain match: OK', 'intastellar-gdpr-cookie-banner');
        echo '</p>';
    }

    // Consent signal (e.g. Google Consent Mode v2)
    $consent_signal_label = __('Consent signal: Google Consent Mode v2 (Active)', 'intastellar-gdpr-cookie-banner');
    echo '<p class="intastellar-dashboard-widget__meta-line">' . esc_html($consent_signal_label) . '</p>';

    echo '<div class="intastellar-dashboard-widget__meta">';
    echo '<p class="intastellar-dashboard-widget__meta-line">' . esc_html__('Configured domain:', 'intastellar-gdpr-cookie-banner') . ' <code>' . esc_html($display_configured) . '</code></p>';
    echo '<p class="intastellar-dashboard-widget__meta-note">' . esc_html__('CMPs quietly fail when domains mismatch.', 'intastellar-gdpr-cookie-banner') . '</p>';
    echo '<p class="intastellar-dashboard-widget__meta-note">' . esc_html__('This matters in the EU more than people admit.', 'intastellar-gdpr-cookie-banner') . '</p>';
    echo '<p class="intastellar-dashboard-widget__meta-line">' . esc_html__('Banner language:', 'intastellar-gdpr-cookie-banner') . ' <code>' . esc_html($banner_label) . '</code> · ' . esc_html__('Site language:', 'intastellar-gdpr-cookie-banner') . ' <code>' . esc_html($site_lang_label) . '</code></p>';
    echo '</div>';

    if ($domain_mismatch) {
        echo '<p class="intastellar-widget-warning">' . esc_html__('Update the configured domain in Settings. Regulators treat domain mismatches as a serious compliance issue.', 'intastellar-gdpr-cookie-banner') . '</p>';
    }
    if (! $langs_match && $banner_lang !== 'auto' && $site_lang_key !== '') {
        echo '<p class="intastellar-widget-warning">' . esc_html__('Banner and site language differ — consider matching them for EU compliance.', 'intastellar-gdpr-cookie-banner') . '</p>';
    }
    if (function_exists('intastellar_wc_render_widget_notice')) {
        intastellar_wc_render_widget_notice();
    }

    if (!$privacy_set) {
        echo '<p class="intastellar-dashboard-widget__message">' . esc_html__('Add a privacy policy URL in the Privacy tab to improve compliance.', 'intastellar-gdpr-cookie-banner') . '</p>';
    }

    echo '<p class="intastellar-dashboard-widget__actions">';
    printf('<a href="%s" class="button button-primary">%s</a> ', esc_url($settings_url), esc_html__('Open plugin settings', 'intastellar-gdpr-cookie-banner'));
    if (! $privacy_set) {
        printf('<a href="%s">%s</a>', esc_url($privacy_url), esc_html__('Add privacy link', 'intastellar-gdpr-cookie-banner'));
    }
    echo '</p>';

    echo '<div class="intastellar-dashboard-widget__footer">';
    echo '<a href="https://developers.intastellarsolutions.com/cookie-solutions/docs" target="_blank" rel="noopener noreferrer">' . esc_html__('Documentation', 'intastellar-gdpr-cookie-banner') . '</a>';
    echo ' <span class="intastellar-dashboard-widget__footer-sep">·</span> ';
    echo '<a href="https://www.intastellarsolutions.com/solutions/cookie-consents" target="_blank" rel="noopener noreferrer">' . esc_html__('Intastellar Solutions', 'intastellar-gdpr-cookie-banner') . '</a>';
    echo '</div>';

    echo '</div>';
}

function intastellar_dashboard_render()
{
    if (! is_user_logged_in() || ! current_user_can('manage_options')) {
        return;
    }

    $branding_url   = admin_url('admin.php?page=intastellar-gdpr-cookie-banner/branding');
    $cookie_settings_url = admin_url('admin.php?page=intastellar-gdpr-cookie-banner/settings');
    $privacy_url    = admin_url('admin.php?page=intastellar-gdpr-cookie-banner/privacy');
    if (! function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $main_file    = dirname(dirname(__FILE__)) . '/intastellar-consents.php';
    $privacy_set   = intastellar_has_valid_privacy_policy();
    $plugin_active = file_exists($main_file) && is_plugin_active(plugin_basename($main_file)) && $privacy_set;

    // Branding data
    $brand_color = get_option('intastellarCookieBannerColor');
    if (empty($brand_color)) {
        $brand_color = get_theme_mod('background_color');
        $brand_color = $brand_color ? '#' . ltrim($brand_color, '#') : '#c09f53';
    }
    if (strpos($brand_color, '#') !== 0) {
        $brand_color = '#' . ltrim($brand_color, '#');
    }
    $logo_url = get_option('intastellarCustomIcon');

    // Language
    $key_to_label = array(
        'danish' => __('Danish', 'intastellar-gdpr-cookie-banner'),
        'dutch' => __('Dutch', 'intastellar-gdpr-cookie-banner'),
        'english' => __('English', 'intastellar-gdpr-cookie-banner'),
        'finnish' => __('Finnish', 'intastellar-gdpr-cookie-banner'),
        'french' => __('French', 'intastellar-gdpr-cookie-banner'),
        'german' => __('German', 'intastellar-gdpr-cookie-banner'),
        'italian' => __('Italian', 'intastellar-gdpr-cookie-banner'),
        'norwegian' => __('Norwegian', 'intastellar-gdpr-cookie-banner'),
        'russian' => __('Russian', 'intastellar-gdpr-cookie-banner'),
        'spanish' => __('Spanish', 'intastellar-gdpr-cookie-banner'),
        'swedish' => __('Swedish', 'intastellar-gdpr-cookie-banner'),
        'japanese' => __('Japanese', 'intastellar-gdpr-cookie-banner'),
    );
    $locale_to_key = array(
        'da_DK' => 'danish',
        'da' => 'danish',
        'en_US' => 'english',
        'en_GB' => 'english',
        'en' => 'english',
        'de_DE' => 'german',
        'de' => 'german',
        'fr_FR' => 'french',
        'fr' => 'french',
        'nl_NL' => 'dutch',
        'nl' => 'dutch',
        'fi_FI' => 'finnish',
        'fi' => 'finnish',
        'it_IT' => 'italian',
        'it' => 'italian',
        'nb_NO' => 'norwegian',
        'nn_NO' => 'norwegian',
        'no' => 'norwegian',
        'ru_RU' => 'russian',
        'ru' => 'russian',
        'es_ES' => 'spanish',
        'es' => 'spanish',
        'sv_SE' => 'swedish',
        'sv' => 'swedish',
        'ja_JP' => 'japanese',
        'ja' => 'japanese',
    );
    $site_locale   = get_locale();
    $site_lang_key = isset($locale_to_key[$site_locale]) ? $locale_to_key[$site_locale] : (isset($locale_to_key[substr($site_locale, 0, 2)]) ? $locale_to_key[substr($site_locale, 0, 2)] : '');
    $site_lang_label = isset($key_to_label[$site_lang_key]) ? $key_to_label[$site_lang_key] : $site_locale;
    $banner_lang   = is_string(get_option('intastellarSelectLanguage')) ? trim(strtolower(get_option('intastellarSelectLanguage'))) : 'auto';
    $banner_label  = $banner_lang === 'auto' ? $site_lang_label . ' (' . __('auto', 'intastellar-gdpr-cookie-banner') . ')' : (isset($key_to_label[$banner_lang]) ? $key_to_label[$banner_lang] : $banner_lang);

    // Domain
    $detected_domain   = wp_parse_url(home_url(), PHP_URL_HOST);
    $configured_domain = is_string(get_option('intastellarSiteRoot')) ? trim(get_option('intastellarSiteRoot')) : '';
    if ($configured_domain !== '') {
        $configured_domain = preg_replace('#^https?://#i', '', $configured_domain);
        $configured_domain = trim($configured_domain, "/ \t\n\r");
    }
    $detected_normalized   = $detected_domain ? strtolower($detected_domain) : '';
    $configured_normalized = $configured_domain !== '' ? strtolower($configured_domain) : $detected_normalized;
    $domains_match         = ($detected_normalized === $configured_normalized);
    $domain_mismatch = ($detected_normalized !== '' && $configured_domain !== '' && ! $domains_match);

    echo '<div class="intastellar-settings-dashboard">';

    // Compliance status section
    echo '<div class="intastellar-dashboard-widget__grid cols-2">';
    $banner_value = $plugin_active ? __('Active', 'intastellar-gdpr-cookie-banner') : __('Inactive', 'intastellar-gdpr-cookie-banner');
    $banner_state = $plugin_active ? 'intastellar-dashboard-widget__card--ok' : 'intastellar-dashboard-widget__card--warning';
    echo '<div class="intastellar-dashboard-widget__card ' . esc_attr($banner_state) . '">';
    echo '<span class="intastellar-dashboard-widget__card-label">' . esc_html__('Banner Status', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-dashboard-widget__card-value">' . esc_html($banner_value) . '</span>';
    echo '</div>';
    $domain_value = $detected_domain ? $detected_domain : '—';
    $domain_state = $domain_mismatch ? 'intastellar-dashboard-widget__card--error' : 'intastellar-dashboard-widget__card--ok';
    echo '<div class="intastellar-dashboard-widget__card ' . esc_attr($domain_state) . '">';
    echo '<span class="intastellar-dashboard-widget__card-label">' . esc_html__('Detected domain', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-dashboard-widget__card-value">' . esc_html($domain_value) . '</span>';
    echo '</div>';
    echo '</div>';

    // Clickable cards: Branding, Language, Privacy, Banner Settings
    echo '<div class="intastellar-settings-dashboard__cards">';

    // Branding card
    echo '<a href="' . esc_url($branding_url) . '" class="intastellar-settings-dashboard__card intastellar-settings-dashboard__card--link">';
    echo '<span class="intastellar-settings-dashboard__card-label">' . esc_html__('Branding', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<div class="intastellar-settings-dashboard__preview">';
    echo '<span class="intastellar-settings-dashboard__color-swatch" style="background-color:' . esc_attr($brand_color) . '"></span>';
    if ($logo_url) {
        echo '<img src="' . esc_url($logo_url) . '" alt="" class="intastellar-settings-dashboard__logo-preview">';
    } else {
        echo '<span class="intastellar-settings-dashboard__no-logo">' . esc_html__('No logo', 'intastellar-gdpr-cookie-banner') . '</span>';
    }
    echo '</div>';
    echo '<span class="intastellar-settings-dashboard__card-action">' . esc_html__('Configure branding', 'intastellar-gdpr-cookie-banner') . ' &rarr;</span>';
    echo '</a>';

    // Language card
    echo '<a href="' . esc_url($cookie_settings_url) . '" class="intastellar-settings-dashboard__card intastellar-settings-dashboard__card--link">';
    echo '<span class="intastellar-settings-dashboard__card-label">' . esc_html__('Language', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-value">' . esc_html($banner_label) . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-action">' . esc_html__('Change language', 'intastellar-gdpr-cookie-banner') . ' &rarr;</span>';
    echo '</a>';

    // Banner Settings card
    echo '<a href="' . esc_url($cookie_settings_url) . '" class="intastellar-settings-dashboard__card intastellar-settings-dashboard__card--link">';
    $templates = intastellar_banner_templates();
    $template  = $templates[intastellar_sanitize_banner_style(get_option('intastellarBannerStyle', 'overlay'))];
    echo '<span class="intastellar-settings-dashboard__card-label">' . esc_html__('Banner template', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-value">' . esc_html($template['label']) . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-action">' . esc_html__('Template, placement, domain', 'intastellar-gdpr-cookie-banner') . ' &rarr;</span>';
    echo '</a>';

    // Privacy card
    $privacy_value = $privacy_set ? __('Set', 'intastellar-gdpr-cookie-banner') : __('Missing', 'intastellar-gdpr-cookie-banner');
    $privacy_state = $privacy_set ? 'intastellar-dashboard-widget__card--ok' : 'intastellar-dashboard-widget__card--warning';
    echo '<a href="' . esc_url($privacy_url) . '" class="intastellar-settings-dashboard__card intastellar-settings-dashboard__card--link">';
    echo '<span class="intastellar-settings-dashboard__card-label">' . esc_html__('Privacy policy', 'intastellar-gdpr-cookie-banner') . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-value">' . esc_html($privacy_value) . '</span>';
    echo '<span class="intastellar-settings-dashboard__card-action">' . esc_html__('Configure privacy', 'intastellar-gdpr-cookie-banner') . ' &rarr;</span>';
    echo '</a>';

    echo '</div>';

    // 

    echo '</div>';
}

function intastellar_add_dashboard_widget()
{
    if (! current_user_can('manage_options')) {
        return;
    }
    wp_add_dashboard_widget(
        'intastellar_gdpr_compliant',
        __('Consent Status', 'intastellar-gdpr-cookie-banner'),
        'intastellar_dashboard_widget_render',
        null,
        null,
        'side'
    );
}
add_action('wp_dashboard_setup', 'intastellar_add_dashboard_widget');

/**
 * Inline SVG icon for the dashboard widget (unique gradient IDs to avoid clashes).
 */
function intastellar_get_widget_icon_svg()
{
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:serif="http://www.serif.com/" width="100%" height="100%" viewBox="0 0 3563 1949" version="1.1" xml:space="preserve" style="fill-rule:evenodd;clip-rule:evenodd;stroke-linejoin:round;stroke-miterlimit:2;"><g id="Layer_4"><path d="M2684.92,519.042c-0,124.125 -93.125,226.5 -213.292,241.083c-51.917,-127.708 -146.042,-233.75 -265,-300.792c26.583,-105.25 121.917,-183.125 235.458,-183.125c134.125,0 242.875,108.709 242.875,242.875l-0.041,-0.041Z" style="fill:#798085;fill-rule:nonzero;"/><path d="M1792.17,1351.62c-175.334,-60.667 -350.167,-126.417 -516.5,-193.833c59.291,273.25 302.416,477.958 593.416,477.958c148.792,0 285.042,-53.542 390.625,-142.333c-138.666,-35.125 -292.208,-81.125 -467.541,-141.792Z" style="fill:url(#intastellar_widget_linear1);fill-rule:nonzero;"/><path d="M1324.88,776.125c228.75,111.25 788.25,301.375 1139.54,372.583c7.791,-38.875 11.916,-79.083 11.916,-120.25c0,-335.375 -271.875,-607.291 -607.291,-607.291c-244.084,-0 -454.459,144 -550.959,351.666c2.25,1.084 4.5,2.209 6.792,3.334l0,-0.042Z" style="fill:url(#intastellar_widget_linear2);fill-rule:nonzero;"/><path d="M2812.04,1406.25c-97.125,-11.542 -552.042,-107.625 -996.084,-256.5c-304,-101.917 -622.083,-244.167 -828.75,-338.958c-371.416,-170.375 -486.541,-322.709 -189.291,-271.209c209.916,36.375 373.708,82.292 373.708,82.292c-0,0 -381.958,-82.792 -37.583,117.958c257.833,150.292 1249.83,447.125 1557.04,485.75c189.167,23.75 -53.333,-115.625 -53.333,-115.625c0,0 959.125,389.417 174.375,296.25l-0.083,0.042Z" style="fill:url(#intastellar_widget_linear3);fill-rule:nonzero;"/><path d="M115.333,424.5c189.167,-28.417 902.667,133.708 902.667,133.708c0,0 -844.167,-166.416 -303.75,148.917c215.833,125.958 665.833,332.458 1121.71,475.25c621.792,194.75 1094.38,298.792 1284.75,287.708c292.75,-17 -355.041,-314.5 -355.041,-314.5c-0,0 1494.17,549.042 389.625,472.917c-337.375,-23.25 -793.5,-109.375 -1356.58,-309.417c-1022,-363.041 -2170.12,-821.5 -1683.38,-894.583Z" style="fill:url(#intastellar_widget_linear4);fill-rule:nonzero;"/></g><defs><linearGradient id="intastellar_widget_linear1" x1="0" y1="0" x2="1" y2="0" gradientUnits="userSpaceOnUse" gradientTransform="matrix(1962.29,291.5,-291.5,1962.29,1241,1350.92)"><stop offset="0" style="stop-color:#bf9d4f;stop-opacity:1"/><stop offset="0.65" style="stop-color:#8c7230;stop-opacity:1"/><stop offset="1" style="stop-color:#766023;stop-opacity:1"/></linearGradient><linearGradient id="intastellar_widget_linear2" x1="0" y1="0" x2="1" y2="0" gradientUnits="userSpaceOnUse" gradientTransform="matrix(634663,59229.2,-59229.2,634663,370580,115140)"><stop offset="0" style="stop-color:#bf9d4f;stop-opacity:1"/><stop offset="0.65" style="stop-color:#8c7230;stop-opacity:1"/><stop offset="1" style="stop-color:#766023;stop-opacity:1"/></linearGradient><linearGradient id="intastellar_widget_linear3" x1="0" y1="0" x2="1" y2="0" gradientUnits="userSpaceOnUse" gradientTransform="matrix(2941.12,1124.68,-1124.68,2941.12,391.077,430.965)"><stop offset="0" style="stop-color:#bb994c;stop-opacity:1"/><stop offset="0.32" style="stop-color:#b8964a;stop-opacity:1"/><stop offset="0.52" style="stop-color:#af8f44;stop-opacity:1"/><stop offset="0.69" style="stop-color:#a0833b;stop-opacity:1"/><stop offset="0.84" style="stop-color:#8c722d;stop-opacity:1"/><stop offset="0.91" style="stop-color:#806826;stop-opacity:1"/><stop offset="1" style="stop-color:#7a6424;stop-opacity:1"/></linearGradient><linearGradient id="intastellar_widget_linear4" x1="0" y1="0" x2="1" y2="0" gradientUnits="userSpaceOnUse" gradientTransform="matrix(2823.25,1150.89,-1150.89,2823.25,392.979,481.144)"><stop offset="0" style="stop-color:#b7974a;stop-opacity:1"/><stop offset="0.13" style="stop-color:#b19144;stop-opacity:1"/><stop offset="0.64" style="stop-color:#a07e32;stop-opacity:1"/><stop offset="1" style="stop-color:#9a782c;stop-opacity:1"/></linearGradient></defs></svg>';
    return $svg;
}

/**
 * Enqueue script on dashboard to show the icon beside the widget title.
 */
function intastellar_dashboard_widget_icon_script()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (! $screen || $screen->id !== 'dashboard' || ! current_user_can('manage_options')) {
        return;
    }
    wp_register_script('intastellar-dashboard-widget', false, array(), intastellar_plugin_version(), true);
    wp_enqueue_script('intastellar-dashboard-widget');
    wp_localize_script('intastellar-dashboard-widget', 'intastellarDashboardWidget', array(
        'iconSvg' => intastellar_get_widget_icon_svg(),
    ));
    $script = "document.addEventListener('DOMContentLoaded', function() {\n"
        . "  var h = document.querySelector('#intastellar_gdpr_compliant .hndle');\n"
        . "  if (h && typeof intastellarDashboardWidget !== 'undefined' && intastellarDashboardWidget.iconSvg) {\n"
        . "    var wrap = document.createElement('span');\n"
        . "    wrap.style.display = 'inline-block';\n"
        . "    wrap.style.width = '20px';\n"
        . "    wrap.style.height = '20px';\n"
        . "    wrap.style.marginRight = '6px';\n"
        . "    wrap.style.verticalAlign = 'middle';\n"
        . "    wrap.style.overflow = 'hidden';\n"
        . "    wrap.innerHTML = intastellarDashboardWidget.iconSvg;\n"
        . "    h.insertBefore(wrap, h.firstChild);\n"
        . "  }\n"
        . "});\n";
    wp_add_inline_script('intastellar-dashboard-widget', $script, 'after');
}
add_action('admin_enqueue_scripts', 'intastellar_dashboard_widget_icon_script');

/**
 * SVG icon used in the admin menu and dashboard widget (base64 data URL).
 */
function intastellar_get_menu_icon_url()
{
    return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbG5zOnhsaW5rPSJodHRwOi8vd3d3LnczLm9yZy8xOTk5L3hsaW5rIiB4bWxuczpzZXJpZj0iaHR0cDovL3d3dy5zZXJpZi5jb20vIiB3aWR0aD0iMTAwJSIgaGVpZ2h0PSIxMDAlIiB2aWV3Qm94PSIwIDAgMzU2MyAxOTQ5IiB2ZXJzaW9uPSIxLjEiIHhtbDpzcGFjZT0icHJlc2VydmUiIHN0eWxlPSJmaWxsLXJ1bGU6ZXZlbm9kZDtjbGlwLXJ1bGU6ZXZlbm9kZDtzdHJva2UtbGluZWpvaW46cm91bmQ7c3Ryb2tlLW1pdGVybGltaXQ6MjsiPjxnIGlkPSJMYXllcl80Ij48cGF0aCBkPSJNMjY4NC45Miw1MTkuMDQyYy0wLDEyNC4xMjUgLTkzLjEyNSwyMjYuNSAtMjEzLjI5MiwyNDEuMDgzYy01MS45MTcsLTEyNy43MDggLTE0Ni4wNDIsLTIzMy43NSAtMjY1LC0zMDAuNzkyYzI2LjU4MywtMTA1LjI1IDEyMS45MTcsLTE4My4xMjUgMjM1LjQ1OCwtMTgzLjEyNWMxMzQuMTI1LDAgMjQyLjg3NSwxMDguNzA5IDI0Mi44NzUsMjQyLjg3NWwtMC4wNDEsLTAuMDQxWiIgc3R5bGU9ImZpbGw6Izc5ODA4NTtmaWxsLXJ1bGU6bm9uemVybzsiLz48cGF0aCBkPSJNMTc5Mi4xNywxMzUxLjYyYy0xNzUuMzM0LC02MC42NjcgLTM1MC4xNjcsLTEyNi40MTcgLTUxNi41LC0xOTMuODMzYzU5LjI5MSwyNzMuMjUgMzAyLjQxNiw0NzcuOTU4IDU5My40MTYsNDc3Ljk1OGMxNDguNzkyLDAgMjg1LjA0MiwtNTMuNTQyIDM5MC42MjUsLTE0Mi4zMzNjLTEzOC42NjYsLTM1LjEyNSAtMjkyLjIwOCwtODEuMTI1IC00NjcuNTQxLC0xNDEuNzkyWiIgc3R5bGU9ImZpbGw6dXJsKCNfTGluZWFyMSk7ZmlsbC1ydWxlOm5vbnplcm87Ii8+PHBhdGggZD0iTTEzMjQuODgsNzc2LjEyNWMyMjguNzUsMTExLjI1IDc4OC4yNSwzMDEuMzc1IDExMzkuNTQsMzcyLjU4M2M3Ljc5MSwtMzguODc1IDExLjkxNiwtNzkuMDgzIDExLjkxNiwtMTIwLjI1YzAsLTMzNS4zNzUgLTI3MS44NzUsLTYwNy4yOTEgLTYwNy4yOTEsLTYwNy4yOTFjLTI0NC4wODQsLTAgLTQ1NC40NTksMTQ0IC01NTAuOTU5LDM1MS42NjZjMi4yNSwxLjA4NCA0LjUsMi4yMDkgNi43OTIsMy4zMzRsMCwtMC4wNDJaIiBzdHlsZT0iZmlsbDp1cmwoI19MaW5lYXI0KTtmaWxsLXJ1bGU6bm9uemVybzsiLz48cGF0aCBkPSJNMjgxMi4wNCwxNDA2LjI1Yy05Ny4xMjUsLTExLjU0MiAtNTUyLjA0MiwtMTA3LjYyNSAtOTk2LjA4NCwtMjU2LjVjLTMwNCwtMTAxLjkxNyAtNjIyLjA4MywtMjQ0LjE2NyAtODI4Ljc1LC0zMzguOTU4Yy0zNzEuNDE2LC0xNzAuMzc1IC00ODYuNTQxLC0zMjIuNzA5IC0xODkuMjkxLC0yNzEuMjA5YzIwOS45MTYsMzYuMzc1IDM3My43MDgsODIuMjkyIDM3My43MDgsODIuMjkyYy0wLDAgLTM4MS45NTgsLTgyLjc5MiAtMzcuNTgzLDExNy45NThjMjU3LjgzMywxNTAuMjkyIDEyNDkuODMsNDQ3LjEyNSAxNTU3LjA0LDQ4NS43NWMxODkuMTY3LDIzLjc1IC01My4zMzMsLTExNS42MjUgLTUzLjMzMywtMTE1LjYyNWMwLDAgOTU5LjEyNSwzODkuNDE3IDE3NC4zNzUsMjk2LjI1bC0wLjA4MywwLjA0MloiIHN0eWxlPSJmaWxsOnVybCgjX0xpbmVhcjMpO2ZpbGwtcnVsZTpub256ZXJvOyIvPjxwYXRoIGQ9Ik0xMTUuMzMzLDQyNC41YzE4OS4xNjcsLTI4LjQxNyA5MDIuNjY3LDEzMy43MDggOTAyLjY2NywxMzMuNzA4YzAsMCAtODQ0LjE2NywtMTY2LjQxNiAtMzAzLjc1LDE0OC45MTdjMjE1LjgzMywxMjUuOTU4IDY2NS44MzMsMzMyLjQ1OCAxMTIxLjcxLDQ3NS4yNWM2MjEuNzkyLDE5NC43NSAxMDk0LjM4LDI5OC43OTIgMTI4NC43NSwyODcuNzA4YzI5Mi43NSwtMTcgLTM1NS4wNDEsLTMxNC41IC0zNTUuMDQxLC0zMTQuNWMtMCwwIDE0OTQuMTcsNTQ5LjA0MiAzODkuNjI1LDQ3Mi45MTdjLTMzNy4zNzUsLTIzLjI1IC03OTMuNSwtMTA5LjM3NSAtMTM1Ni41OCwtMzA5LjQxN2MtMTAyMiwtMzYzLjA0MSAtMjE3MC4xMiwtODIxLjUgLTE2ODMuMzgsLTg5NC41ODNaIiBzdHlsZT0iZmlsbDp1cmwoI19MaW5lYXI0KTtmaWxsLXJ1bGU6bm9uemVybzsiLz48L2c+PGRlZnM+PGxpbmVhckdyYWRpZW50IGlkPSJfTGluZWFyMSIgeDE9IjAiIHkxPSIwIiB4Mj0iMSIgeTI9IjAiIGdyYWRpZW50VW5pdHM9InVzZXJTcGFjZU9uVXNlIiBncmFkaWVudFRyYW5zZm9ybT0ibWF0cml4KDE5NjIuMjksMjkxLjUsLTI5MS41LDE5NjIuMjksMTI0MSwxMzUwLjkyKSI+PHN0b3Agb2Zmc2V0PSIwIiBzdHlsZT0ic3RvcC1jb2xvcjojYmY5ZDRmO3N0b3Atb3BhY2l0eToxIi8+PHN0b3Agb2Zmc2V0PSIwLjY1IiBzdHlsZT0ic3RvcC1jb2xvcjojOGM3MjMwO3N0b3Atb3BhY2l0eToxIi8+PHN0b3Agb2Zmc2V0PSIxIiBzdHlsZT0ic3RvcC1jb2xvcjojNzY2MDIzO3N0b3Atb3BhY2l0eToxIi8+PC9saW5lYXJHcmFkaWVudD48bGluZWFyR3JhZGllbnQgaWQ9Il9MaW5lYXIyIiB4MT0iMCIgeTE9IjAiIHgyPSIxIiB5Mj0iMCIgZ3JhZGllbnRVbml0cz0idXNlclNwYWNlT25Vc2UiIGdyYWRpZW50VHJhbnNmb3JtPSJtYXRyaXgoNjM0NjYzLDU5MjI5LjIsLTU5MjI5LjIsNjM0NjYzLDM3MDU4MCwxMTUxNDApIj48c3RvcCBvZmZzZXQ9IjAiIHN0eWxlPSJzdG9wLWNvbG9yOiNiZjlkNGY7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuNjUiIHN0eWxlPSJzdG9wLWNvbG9yOiM4YzcyMzA7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjEiIHN0eWxlPSJzdG9wLWNvbG9yOiM3NjYwMjM7c3RvcC1vcGFjaXR5OjEiLz48L2xpbmVhckdyYWRpZW50PjxsaW5lYXJHcmFkaWVudCBpZD0iX0xpbmVhcjMiIHgxPSIwIiB5MT0iMCIgeDI9IjEiIHkyPSIwIiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSIgZ3JhZGllbnRUcmFuc2Zvcm09Im1hdHJpeCgyOTQxLjEyLDExMjQuNjgsLTExMjQuNjgsMjk0MS4xMiwzOTEuMDc3LDQzMC45NjUpIj48c3RvcCBvZmZzZXQ9IjAiIHN0eWxlPSJzdG9wLWNvbG9yOiNiYjk5NGM7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuMzIiIHN0eWxlPSJzdG9wLWNvbG9yOiNiODk2NGE7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuNTIiIHN0eWxlPSJzdG9wLWNvbG9yOiNhZjhmNDQ7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuNjkiIHN0eWxlPSJzdG9wLWNvbG9yOiNhMDgzM2I7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuODQiIHN0eWxlPSJzdG9wLWNvbG9yOiM4YzcyMmQ7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuOTEiIHN0eWxlPSJzdG9wLWNvbG9yOiM4MDY4MjY7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjEiIHN0eWxlPSJzdG9wLWNvbG9yOiM3YTY0MjQ7c3RvcC1vcGFjaXR5OjEiLz48L2xpbmVhckdyYWRpZW50PjxsaW5lYXJHcmFkaWVudCBpZD0iX0xpbmVhcjQiIHgxPSIwIiB5MT0iMCIgeDI9IjEiIHkyPSIwIiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSIgZ3JhZGllbnRUcmFuc2Zvcm09Im1hdHJpeCgyODIzLjI1LDExNTAuODksLTExNTAuODksMjgyMy4yNSwzOTIuOTc5LDQ4MS4xNDQpIj48c3RvcCBvZmZzZXQ9IjAiIHN0eWxlPSJzdG9wLWNvbG9yOiNiNzk3NGE7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuMTMiIHN0eWxlPSJzdG9wLWNvbG9yOiNiMTkxNDQ7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjAuNjQiIHN0eWxlPSJzdG9wLWNvbG9yOiNhMDdlMzI7c3RvcC1vcGFjaXR5OjEiLz48c3RvcCBvZmZzZXQ9IjEiIHN0eWxlPSJzdG9wLWNvbG9yOiM5YTc4MmM7c3RvcC1vcGFjaXR5OjEiLz48L2xpbmVhckdyYWRpZW50PjwvZGVmcz48L3N2Zz4=';
}


/**
 * Whether to show the "Ask for review (On WordPress)" prompt.
 * Shown only after 7 days since activation and if not dismissed.
 */
function intastellar_should_show_review_prompt()
{
    $activated_at = get_option('intastellar_plugin_activated_at');
    if (! $activated_at) {
        return false;
    }
    if (get_option('intastellar_review_prompt_dismissed')) {
        return false;
    }
    $seven_days_ago = time() - (7 * DAY_IN_SECONDS);
    return $activated_at <= $seven_days_ago;
}

/**
 * WordPress.org review URL for this plugin.
 */
function intastellar_get_review_url()
{
    $slug = 'intastellar-gdpr-cookie-banner';
    return 'https://wordpress.org/support/plugin/' . $slug . '/reviews/#new-post';
}

add_action('wp_ajax_intastellar_dismiss_review', function () {
    if (! current_user_can('manage_options')) {
        wp_send_json_error();
    }
    if (! isset($_REQUEST['nonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['nonce'])), 'intastellar_dismiss_review')) {
        wp_send_json_error();
    }
    update_option('intastellar_review_prompt_dismissed', true);
    wp_send_json_success();
});

add_action('admin_init', 'intastellarSettingsRegistration', 1);
add_action('admin_enqueue_scripts', 'initIntastellarAdminStyles', 1);

function initIntastellarAdminStyles($hook)
{
    $is_plugin_page = (strpos($hook, 'intastellar-gdpr-cookie-banner') !== false);
    $is_dashboard  = ($hook === 'index.php');
    if (! $is_plugin_page && ! $is_dashboard) {
        return;
    }

    $plugin_version = intastellar_plugin_version();
    wp_register_style('intastellarStyle', plugin_dir_url(__FILE__) . 'intastellarAdminStyle.css', false, $plugin_version, 'all');
    wp_enqueue_style('intastellarStyle');

    if ($is_plugin_page) {
        wp_enqueue_script('intastellarScript', plugin_dir_url(__FILE__) . 'intastellarAdminScript.js', array(), $plugin_version, true);
        wp_localize_script('intastellarScript', 'intastellarReview', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'reviewUrl' => intastellar_get_review_url(),
            'nonce' => wp_create_nonce('intastellar_dismiss_review'),
        ));
        wp_localize_script('intastellarScript', 'intastellarAdmin', array(
            'saving' => __('Saving…', 'intastellar-gdpr-cookie-banner'),
        ));
    }
}

function intastellar_enqueue_media_uploader($hook)
{
    // Only load on plugin pages to prevent conflicts with media library
    if (strpos($hook, 'intastellar-gdpr-cookie-banner') === false) {
        return;
    }

    $plugin_version = intastellar_plugin_version();
    wp_enqueue_media();
    wp_enqueue_script('intastellar-media-uploader', plugin_dir_url(__FILE__) . 'media-uploader.js', array('jquery'), $plugin_version, true);
    wp_localize_script('intastellar-media-uploader', 'intastellarMediaUploader', array(
        'title'  => __('Choose Logo', 'intastellar-gdpr-cookie-banner'),
        'button' => __('Use this logo', 'intastellar-gdpr-cookie-banner'),
    ));
}

add_action('admin_enqueue_scripts', 'intastellar_enqueue_media_uploader');

function initIntastellarSettingsPage()
{
    // Position after control panel
    $menu_position = 2;
    add_menu_page('Intastellar CMP', 'Intastellar CMP', 'manage_options', 'intastellar-gdpr-cookie-banner', 'intastellarGDPRSettingsForm', intastellar_get_menu_icon_url(), $menu_position);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Dashboard', 'intastellar-gdpr-cookie-banner'), __('Dashboard', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner", "intastellarGDPRSettingsForm", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Branding', 'intastellar-gdpr-cookie-banner'), __('Branding', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/branding", "intastellarCookieBranding", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Banner Settings', 'intastellar-gdpr-cookie-banner'), __('Banner Settings', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/settings", "intastellarCookieSettings", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Privacy Policy', 'intastellar-gdpr-cookie-banner'), __('Privacy Policy', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/privacy", "intastellarGDPRPrivacyPage", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('A/B Testing', 'intastellar-gdpr-cookie-banner'), __('A/B Testing', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/ab-testing", "intastellarABTesting", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Consent log', 'intastellar-gdpr-cookie-banner'), __('Consent log', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/consent-log", "intastellarConsentLogPage", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Account', 'intastellar-gdpr-cookie-banner'), __('Account', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/account", "intastellarAccountPage", null);
    add_submenu_page("intastellar-gdpr-cookie-banner", __('Help', 'intastellar-gdpr-cookie-banner'), __('Help', 'intastellar-gdpr-cookie-banner'), "manage_options", "intastellar-gdpr-cookie-banner/help", "intastellarCookieHelp", null);
}
add_action('admin_menu', 'initIntastellarSettingsPage');

if (isset($_SERVER["REQUEST_URI"]) && strpos(sanitize_url(wp_unslash($_SERVER["REQUEST_URI"])), "wp-login.php") === false && !is_admin()) {
    // Load the cookie banner
    add_action('init', 'loadIntastellarCookieBanner');
}

function loadIntastellarCookieBanner()
{
    if (get_option('intastellarCustomIcon')) {
        $logo = get_option('intastellarCustomIcon');
    } else {
        $logo = "";
    }

    if (get_option("intastellarDisplayCookieAdvenced")) {
        $advanced = filter_var(get_option('intastellarDisplayCookieAdvenced'), FILTER_VALIDATE_BOOLEAN);
    } else {
        $advanced = false;
    }

    if (get_option("intastellarCookieBannerColor")) {
        $color = get_option("intastellarCookieBannerColor");
    } else {
        $color = get_theme_mod('background_color');
    }

    if (get_option("intastellarCookieBanner-brandName")) {
        $brandName = get_option("intastellarCookieBanner-brandName");
    } else {
        $brandName = get_bloginfo("name");
    }

    if (get_option('intastellarPrivacyLink-checkbox')) {
        $link = array(
            "url" => get_option('intastellarPrivacyLink'),
            "target" => "_blank"
        );
    } else {
        $link = get_option('intastellarPrivacyLink');
    }
    $collection = explode("\n", get_option('intastellarCCPAcollection'));
    $collection = array_map('trim', $collection);

    $rootDomain = get_option('intastellarSiteRoot');

    $requiredCookies = (str_contains(get_option('intastellarCookieList'), "\n")) ? explode("\n", get_option('intastellarCookieList')) : explode(",", get_option('intastellarCookieList'));

    wp_add_inline_script(
        'intastellar-gdpr-settings',
        'window.INTA = ' . wp_json_encode(array(
            'policy_link' => $link,
            'settings' => array(
                'language' => get_option("intastellarSelectLanguage"),
                'arrange' => get_option("intastellarSetCookiePosition"),
                'logo' => $logo,
                'color' => $color,
                'company' => $brandName,
                'design' => intastellar_sanitize_banner_style(get_option('intastellarBannerStyle', 'overlay')),
                'novaBackgroundColor' => get_option('intastellarNovaBackgroundColor') ?: null,
                'text' => filter_var(get_option('intastellarDisplayCookieNoticeText'), FILTER_VALIDATE_BOOLEAN),
                'requiredCookies' => $requiredCookies,
                'advanced' => $advanced,
                'rootDomain' => $rootDomain
            ),
            'experiment' => function_exists('intastellar_ab_frontend_experiment') ? intastellar_ab_frontend_experiment() : null,
            'siteId' => function_exists('intastellar_account_site_id') ? intastellar_account_site_id() : null,
        // Escape < > & ' " so no saved value can change how the inline script is parsed.
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        'before'
    );
}


/**
 * Banner languages offered in the settings (value => label).
 */
function intastellar_banner_languages()
{
    return array(
        'auto'      => __('Auto detect', 'intastellar-gdpr-cookie-banner'),
        'danish'    => __('Danish', 'intastellar-gdpr-cookie-banner'),
        'dutch'     => __('Dutch', 'intastellar-gdpr-cookie-banner'),
        'english'   => __('English', 'intastellar-gdpr-cookie-banner'),
        'french'    => __('French', 'intastellar-gdpr-cookie-banner'),
        'finnish'   => __('Finnish', 'intastellar-gdpr-cookie-banner'),
        'german'    => __('German', 'intastellar-gdpr-cookie-banner'),
        'italian'   => __('Italian', 'intastellar-gdpr-cookie-banner'),
        'norwegian' => __('Norwegian', 'intastellar-gdpr-cookie-banner'),
        'russian'   => __('Russian', 'intastellar-gdpr-cookie-banner'),
        'spanish'   => __('Spanish', 'intastellar-gdpr-cookie-banner'),
        'swedish'   => __('Swedish', 'intastellar-gdpr-cookie-banner'),
        'japanese'  => __('Japanese', 'intastellar-gdpr-cookie-banner'),
        'korean'    => __('Korean', 'intastellar-gdpr-cookie-banner'),
    );
}

/**
 * Brand color as a #rrggbb string (falls back to the theme background, then Intastellar gold).
 */
function intastellar_get_brand_color()
{
    $brand_color = get_option('intastellarCookieBannerColor');
    if (empty($brand_color)) {
        $hex = get_theme_mod('background_color');
        $brand_color = $hex ? $hex : '#c09f53';
    }
    return '#' . ltrim($brand_color, '#');
}

/**
 * Opening markup shared by all plugin admin pages.
 *
 * @param string $title       Page title.
 * @param string $description Optional one-line description below the title.
 */
function intastellar_admin_page_open($title, $description = '')
{
?>
    <div class="intastellar-admin">
        <?php include __DIR__ . '/intastellarGDPRAdminPanelHeader.php'; ?>
        <main class="intastellar-admin__main">
            <header class="intastellar-admin__page-header">
                <h1 class="intastellar-admin__title"><?php echo esc_html($title); ?></h1>
                <?php if ($description) : ?>
                    <p class="intastellar-admin__description"><?php echo esc_html($description); ?></p>
                <?php endif; ?>
            </header>
            <?php settings_errors(); ?>
<?php
}

/**
 * Closing markup shared by all plugin admin pages.
 */
function intastellar_admin_page_close()
{
    ?>
        </main>
        <?php include __DIR__ . '/intastellarGDPRAdminPanelFooter.php'; ?>
    </div>
<?php
}

/**
 * Sticky save bar for settings forms.
 */
function intastellar_render_save_bar()
{
?>
    <div class="intastellar-savebar">
        <span class="intastellar-savebar__hint"><?php esc_html_e('Changes apply to your live banner after saving.', 'intastellar-gdpr-cookie-banner'); ?></span>
        <button type="submit" class="intastellar-button intastellar-button--primary"><?php esc_html_e('Save changes', 'intastellar-gdpr-cookie-banner'); ?></button>
    </div>
<?php
}

/**
 * Docs link shown at the bottom of settings pages.
 */
function intastellar_render_docs_note()
{
    $docs_url = add_query_arg(
        array(
            'utm_medium' => 'wordpress_plugin',
            'utm_source' => wp_parse_url(home_url(), PHP_URL_HOST),
        ),
        'https://developers.intastellarsolutions.com/cookie-solutions/docs/wordpress-docs'
    );
?>
    <p class="intastellar-admin__note">
        <?php esc_html_e('Need more control? Read the documentation:', 'intastellar-gdpr-cookie-banner'); ?>
        <a href="<?php echo esc_url($docs_url); ?>" target="_blank" rel="noopener"><?php esc_html_e('Intastellar Consents for WordPress', 'intastellar-gdpr-cookie-banner'); ?></a>
    </p>
<?php
}

function intastellarCookieSettings()
{
    $notice_text  = get_option('intastellarDisplayCookieNoticeText');
    $placement    = get_option('intastellarSetCookiePosition');
    $language     = get_option('intastellarSelectLanguage') ?: 'auto';
    $banner_style = intastellar_sanitize_banner_style(get_option('intastellarBannerStyle', 'overlay'));
    $cookie_list  = get_option('intastellarCookieList');
    $nova_bg      = get_option('intastellarNovaBackgroundColor') ?: '#2b2a42';

    intastellar_admin_page_open(
        __('Banner Settings', 'intastellar-gdpr-cookie-banner'),
        __('Choose how your consent banner looks and behaves for visitors.', 'intastellar-gdpr-cookie-banner')
    );
?>
    <form method="post" action="options.php" class="intastellar-form">
        <?php settings_fields('intastellar-gdpr-cookie-banner_plugin_options-group'); ?>

        <section class="intastellar-panel">
            <header class="intastellar-panel__header">
                <h2 class="intastellar-panel__title"><?php esc_html_e('Banner template', 'intastellar-gdpr-cookie-banner'); ?></h2>
                <p class="intastellar-panel__description"><?php esc_html_e('Previews use your brand color. The live banner adapts to the visitor\'s screen size.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </header>

            <div class="intastellar-templates" role="radiogroup" aria-label="<?php esc_attr_e('Banner template', 'intastellar-gdpr-cookie-banner'); ?>" style="--intastellar-brand: <?php echo esc_attr(intastellar_get_brand_color()); ?>; --intastellar-nova-bg: <?php echo esc_attr($nova_bg); ?>;">
                <?php foreach (intastellar_banner_templates() as $key => $template) : ?>
                    <label class="intastellar-template" for="intastellarBannerStyle-<?php echo esc_attr($key); ?>">
                        <input type="radio" class="intastellar-template__input" name="intastellarBannerStyle" id="intastellarBannerStyle-<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($key); ?>" <?php checked($banner_style, $key); ?>>
                        <span class="intastellar-template__preview intastellar-template__preview--<?php echo esc_attr(strtolower($key)); ?>" aria-hidden="true">
                            <span class="intastellar-template__ui">
                                <span class="intastellar-template__line"></span>
                                <span class="intastellar-template__line intastellar-template__line--short"></span>
                                <span class="intastellar-template__buttons">
                                    <span class="intastellar-template__btn"></span>
                                    <span class="intastellar-template__btn intastellar-template__btn--primary"></span>
                                </span>
                            </span>
                        </span>
                        <span class="intastellar-template__meta">
                            <span class="intastellar-template__name">
                                <?php echo esc_html($template['label']); ?>
                                <?php if (! empty($template['badge'])) : ?>
                                    <span class="intastellar-badge intastellar-badge--accent"><?php echo esc_html($template['badge']); ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="intastellar-template__description"><?php echo esc_html($template['description']); ?></span>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>

            <div class="intastellar-field intastellar-field--inline" data-intastellar-template-option="nova" <?php echo $banner_style === 'nova' ? '' : 'hidden'; ?>>
                <label for="intastellarNovaBackgroundColor_id" class="intastellar-field__label"><?php esc_html_e('Nova card color', 'intastellar-gdpr-cookie-banner'); ?></label>
                <div class="intastellar-color">
                    <input type="color" class="intastellar-color__swatch" id="intastellarNovaBackgroundColor_id" name="intastellarNovaBackgroundColor" value="<?php echo esc_attr($nova_bg); ?>">
                    <input type="text" class="intastellar-input intastellar-color__hex" value="<?php echo esc_attr($nova_bg); ?>" maxlength="7" aria-label="<?php esc_attr_e('Nova card color hex value', 'intastellar-gdpr-cookie-banner'); ?>" data-intastellar-color-for="intastellarNovaBackgroundColor_id">
                </div>
                <p class="intastellar-field__hint"><?php esc_html_e('Background of the Nova card. Text color switches automatically for contrast.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </div>
        </section>

        <section class="intastellar-panel">
            <header class="intastellar-panel__header">
                <h2 class="intastellar-panel__title"><?php esc_html_e('Behavior', 'intastellar-gdpr-cookie-banner'); ?></h2>
            </header>
            <div class="intastellar-fields">
                <div class="intastellar-field">
                    <label for="intastellarSetCookiePosition_id" class="intastellar-field__label"><?php esc_html_e('Placement', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <select name="intastellarSetCookiePosition" class="intastellar-input" id="intastellarSetCookiePosition_id">
                        <option value="ltr" <?php selected($placement, 'ltr'); ?>><?php esc_html_e('Left', 'intastellar-gdpr-cookie-banner'); ?></option>
                        <option value="rtl" <?php selected($placement, 'rtl'); ?>><?php esc_html_e('Right', 'intastellar-gdpr-cookie-banner'); ?></option>
                    </select>
                </div>

                <div class="intastellar-field">
                    <label for="intastellarSelectLanguage_id" class="intastellar-field__label"><?php esc_html_e('Language', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <select id="intastellarSelectLanguage_id" class="intastellar-input" name="intastellarSelectLanguage">
                        <?php foreach (intastellar_banner_languages() as $value => $label) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($language, $value); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="intastellar-field">
                    <label for="rootDomain" class="intastellar-field__label"><?php esc_html_e('Main domain', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <input type="text" name="intastellarSiteRoot" class="intastellar-input" id="rootDomain" value="<?php echo esc_attr(get_option('intastellarSiteRoot') ?: wp_parse_url(home_url(), PHP_URL_HOST)); ?>" placeholder="example.com">
                </div>

                <fieldset class="intastellar-field">
                    <legend class="intastellar-field__label"><?php esc_html_e('Display cookie notice text', 'intastellar-gdpr-cookie-banner'); ?></legend>
                    <div class="intastellar-segmented">
                        <label class="intastellar-segmented__option">
                            <input type="radio" name="intastellarDisplayCookieNoticeText" value="true" <?php checked($notice_text, 'true'); ?>>
                            <span><?php esc_html_e('Yes', 'intastellar-gdpr-cookie-banner'); ?></span>
                        </label>
                        <label class="intastellar-segmented__option">
                            <input type="radio" name="intastellarDisplayCookieNoticeText" value="false" <?php checked($notice_text !== 'true'); ?>>
                            <span><?php esc_html_e('No', 'intastellar-gdpr-cookie-banner'); ?></span>
                        </label>
                    </div>
                </fieldset>
            </div>
        </section>

        <section class="intastellar-panel">
            <header class="intastellar-panel__header">
                <h2 class="intastellar-panel__title"><label for="cookieList"><?php esc_html_e('Strictly Necessary Cookies', 'intastellar-gdpr-cookie-banner'); ?></label></h2>
                <p class="intastellar-panel__description"><?php esc_html_e('These cookies are always set and cannot be disabled because they are required for core functionality. Comma-separated or one per line.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </header>
            <textarea name="intastellarCookieList" id="cookieList" class="intastellar-input intastellar-input--textarea" rows="5" placeholder="cookie1, cookie2, cookie3"><?php echo esc_textarea($cookie_list); ?></textarea>
        </section>

        <?php
    intastellar_render_hidden_option_fields(array(
        'intastellarBannerStyle',
        'intastellarNovaBackgroundColor',
        'intastellarSetCookiePosition',
        'intastellarSelectLanguage',
        'intastellarSiteRoot',
        'intastellarDisplayCookieNoticeText',
        'intastellarCookieList',
    ));
    intastellar_render_save_bar();
    ?>
    </form>
<?php
    intastellar_render_docs_note();
    intastellar_admin_page_close();
}

function intastellarGDPRSettingsForm()
{
    $plugin_version = intastellar_plugin_version();
    if ($plugin_version && $plugin_version !== get_option('intastellarPluginVersion')) {
        update_option('intastellarPluginVersion', $plugin_version);
    }

    intastellar_admin_page_open(
        __('Dashboard', 'intastellar-gdpr-cookie-banner'),
        __('An overview of your consent banner and compliance setup.', 'intastellar-gdpr-cookie-banner')
    );
    if (function_exists('intastellar_wc_render_dashboard_notice')) {
        intastellar_wc_render_dashboard_notice();
    }
    intastellar_dashboard_render();
    intastellar_admin_page_close();
}

function intastellarGDPRPrivacyPage()
{
    $checkbox = get_option('intastellarPrivacyLink-checkbox');

    $ics_domain = get_option('intastellarSiteRoot');
    if (! $ics_domain) {
        $ics_domain = wp_parse_url(home_url(), PHP_URL_HOST);
    }
    $ics_domain = preg_replace('#^https?://#i', '', (string) $ics_domain);
    $ics_domain = trim($ics_domain, "/ \t\n\r");
    $ics_shortcode = '[intastellar_cookie_table domain="' . esc_attr($ics_domain) . '"]';

    intastellar_admin_page_open(
        __('Privacy Policy', 'intastellar-gdpr-cookie-banner'),
        __('The banner only appears once a valid privacy policy URL is set.', 'intastellar-gdpr-cookie-banner')
    );
?>
    <form method="post" action="options.php" class="intastellar-form">
        <?php settings_fields('intastellar-gdpr-cookie-banner_plugin_options-group'); ?>
        <section class="intastellar-panel">
            <header class="intastellar-panel__header">
                <h2 class="intastellar-panel__title"><?php esc_html_e('Privacy policy link', 'intastellar-gdpr-cookie-banner'); ?></h2>
            </header>
            <div class="intastellar-field">
                <label for="intastellarPrivacyLink_id" class="intastellar-field__label"><?php esc_html_e('URL to your Privacy Policy page', 'intastellar-gdpr-cookie-banner'); ?> <span aria-hidden="true">*</span></label>
                <input type="url" class="intastellar-input" id="intastellarPrivacyLink_id" name="intastellarPrivacyLink" required placeholder="https://example.com/privacy-policy" value="<?php echo esc_attr(get_option('intastellarPrivacyLink')); ?>">
                <p class="intastellar-field__hint" id="intastellarPrivacyLinkHint" hidden><?php esc_html_e('This doesn\'t look like a privacy or cookie policy URL. Double-check the link.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </div>
            <label class="intastellar-check">
                <input type="checkbox" id="intastellarPrivacyLink-checkbox" name="intastellarPrivacyLink-checkbox" value="true" <?php checked($checkbox, 'true'); ?>>
                <span><?php esc_html_e('Open in new window', 'intastellar-gdpr-cookie-banner'); ?></span>
            </label>
        </section>
        <?php
    intastellar_render_hidden_option_fields(array('intastellarPrivacyLink', 'intastellarPrivacyLink-checkbox'));
    intastellar_render_save_bar();
    ?>
    </form>

    <section class="intastellar-panel">
        <header class="intastellar-panel__header">
            <h2 class="intastellar-panel__title"><?php esc_html_e('Cookie Disclosure Table', 'intastellar-gdpr-cookie-banner'); ?></h2>
            <p class="intastellar-panel__description"><?php esc_html_e('Paste this shortcode into your privacy policy page to display a live cookie table for your domain.', 'intastellar-gdpr-cookie-banner'); ?></p>
        </header>
        <div class="intastellar-copy">
            <input type="text" class="intastellar-input intastellar-input--code" id="icsShortcodeField" value="<?php echo esc_attr($ics_shortcode); ?>" readonly aria-label="<?php esc_attr_e('Cookie table shortcode', 'intastellar-gdpr-cookie-banner'); ?>">
            <button type="button" class="intastellar-button" id="icsShortcodeCopy" data-copied-label="<?php esc_attr_e('Copied!', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Copy shortcode', 'intastellar-gdpr-cookie-banner'); ?></button>
        </div>
    </section>
<?php
    intastellar_render_docs_note();
    intastellar_admin_page_close();
}

function intastellarCookieBranding()
{
    $brand_color = intastellar_get_brand_color();
    $logo_url = get_option('intastellarCustomIcon');
    $brand_name = get_option('intastellarCookieBanner-brandName') ?: get_bloginfo('name');

    intastellar_admin_page_open(
        __('Branding', 'intastellar-gdpr-cookie-banner'),
        __('Make the banner feel like part of your site.', 'intastellar-gdpr-cookie-banner')
    );
?>
    <form method="post" action="options.php" class="intastellar-form">
        <?php settings_fields('intastellar-gdpr-cookie-banner_plugin_options-group'); ?>
        <section class="intastellar-panel">
            <div class="intastellar-fields">
                <div class="intastellar-field">
                    <label for="intastellarCookieBanner-brandName" class="intastellar-field__label"><?php esc_html_e('Company name', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <input type="text" class="intastellar-input" id="intastellarCookieBanner-brandName" name="intastellarCookieBanner-brandName" value="<?php echo esc_attr($brand_name); ?>" placeholder="<?php esc_attr_e('Your company name', 'intastellar-gdpr-cookie-banner'); ?>">
                </div>

                <div class="intastellar-field">
                    <label for="intastellarCookieBannerColor_id" class="intastellar-field__label"><?php esc_html_e('Brand color', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <div class="intastellar-color">
                        <input type="color" class="intastellar-color__swatch" id="intastellarCookieBannerColor_id" name="intastellarCookieBannerColor" value="<?php echo esc_attr($brand_color); ?>">
                        <input type="text" class="intastellar-input intastellar-color__hex" value="<?php echo esc_attr($brand_color); ?>" maxlength="7" aria-label="<?php esc_attr_e('Brand color hex value', 'intastellar-gdpr-cookie-banner'); ?>" data-intastellar-color-for="intastellarCookieBannerColor_id">
                    </div>
                </div>

                <div class="intastellar-field intastellar-field--wide">
                    <span class="intastellar-field__label" id="intastellarLogoLabel"><?php esc_html_e('Company logo', 'intastellar-gdpr-cookie-banner'); ?></span>
                    <div class="intastellar-logo">
                        <div class="intastellar-logo__preview">
                            <img src="<?php echo esc_url($logo_url); ?>" alt="" id="intastellarCustomIconPreview" <?php echo $logo_url ? '' : 'hidden'; ?>>
                            <span class="intastellar-logo__empty" id="intastellarBrandingPreviewPlaceholder" <?php echo $logo_url ? 'hidden' : ''; ?>><?php esc_html_e('No logo', 'intastellar-gdpr-cookie-banner'); ?></span>
                        </div>
                        <div class="intastellar-logo__actions">
                            <button type="button" class="intastellar-button" id="intastellarCustomIconButton" aria-describedby="intastellarLogoLabel"><?php esc_html_e('Select or Upload Logo', 'intastellar-gdpr-cookie-banner'); ?></button>
                            <button type="button" class="intastellar-button intastellar-button--ghost" id="intastellarCustomIconRemove" <?php echo $logo_url ? '' : 'hidden'; ?>><?php esc_html_e('Remove', 'intastellar-gdpr-cookie-banner'); ?></button>
                            <p class="intastellar-field__hint"><?php esc_html_e('Recommended: max-width 200px, min-width 100px for near-square logos.', 'intastellar-gdpr-cookie-banner'); ?></p>
                        </div>
                    </div>
                    <input type="hidden" id="intastellarCustomIcon_id" name="intastellarCustomIcon" value="<?php echo esc_attr($logo_url); ?>">
                </div>
            </div>
        </section>
        <?php
    intastellar_render_hidden_option_fields(array('intastellarCookieBanner-brandName', 'intastellarCookieBannerColor', 'intastellarCustomIcon'));
    intastellar_render_save_bar();
    ?>
    </form>
<?php
    intastellar_render_docs_note();
    intastellar_admin_page_close();
}

function intastellarCookieHelp()
{
    $links = array(
        array(
            'url'         => 'https://developers.intastellarsolutions.com/cookie-solutions/docs/wordpress-docs',
            'title'       => __('Official Documentation', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Setup guides, script blocking and Google Consent Mode.', 'intastellar-gdpr-cookie-banner'),
        ),
        array(
            'url'         => 'https://support.intastellarsolutions.com/cookie-solutions/faq',
            'title'       => __('Official FAQs', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Answers to the most common questions.', 'intastellar-gdpr-cookie-banner'),
        ),
        array(
            'url'         => 'https://developers.intastellarsolutions.com/feedback?plugin=GDPR%20Cookiebanner%20for%20Wordpress',
            'title'       => __('Send Feedback', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Report a bug or suggest a feature.', 'intastellar-gdpr-cookie-banner'),
        ),
    );

    intastellar_admin_page_open(
        __('Help', 'intastellar-gdpr-cookie-banner'),
        __('Documentation and FAQs to help you get started:', 'intastellar-gdpr-cookie-banner')
    );
?>
    <div class="intastellar-cards">
        <?php foreach ($links as $link) : ?>
            <a class="intastellar-card intastellar-card--link" href="<?php echo esc_url($link['url']); ?>" target="_blank" rel="noopener">
                <span class="intastellar-card__value"><?php echo esc_html($link['title']); ?></span>
                <span class="intastellar-card__text"><?php echo esc_html($link['description']); ?></span>
                <span class="intastellar-card__action"><?php esc_html_e('Open', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</span>
            </a>
        <?php endforeach; ?>
    </div>
<?php
    intastellar_admin_page_close();
}
