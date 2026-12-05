<?php
if (! defined('ABSPATH')) exit;

/**
 * WooCommerce: order attribution and consent.
 *
 * WooCommerce's order attribution stores where an order came from in Sourcebuster cookies (sbjs_*).
 * It only waits for consent when the WP Consent API is active: it then asks for the "marketing"
 * category, which the Intastellar runtime sets with wp_set_consent(). Without the WP Consent API
 * the cookies are set before the visitor decides, so the plugin points that out.
 */

/** WP Consent API plugin on wordpress.org. */
define('INTASTELLAR_WP_CONSENT_API_SLUG', 'wp-consent-api');
define('INTASTELLAR_WP_CONSENT_API_FILE', 'wp-consent-api/wp-consent-api.php');

/**
 * WooCommerce consent setup, or null when WooCommerce is not active.
 *
 * @return array|null [ consent_api (active), installed (WP Consent API files present), attribution (enabled) ]
 */
function intastellar_wc_consent_status()
{
    if (! class_exists('WooCommerce')) {
        return null;
    }
    return array(
        'consent_api' => function_exists('wp_has_consent'),
        'installed'   => file_exists(WP_PLUGIN_DIR . '/' . INTASTELLAR_WP_CONSENT_API_FILE),
        // On by default since WooCommerce 8.5; "no" when switched off under WooCommerce → Settings → Advanced → Features.
        'attribution' => get_option('woocommerce_feature_order_attribution_enabled', 'yes') !== 'no',
    );
}

/**
 * Whether WooCommerce sets attribution cookies without waiting for consent.
 */
function intastellar_wc_needs_consent_api()
{
    $status = intastellar_wc_consent_status();
    return $status && $status['attribution'] && ! $status['consent_api'];
}

/**
 * The next step for the current user: install or activate the WP Consent API, or its plugin page.
 *
 * @return array [ url, label, external ]
 */
function intastellar_wc_consent_api_action()
{
    $status = intastellar_wc_consent_status();
    if ($status && $status['installed'] && current_user_can('activate_plugins')) {
        return array(
            'url'      => wp_nonce_url(self_admin_url('plugins.php?action=activate&plugin=' . rawurlencode(INTASTELLAR_WP_CONSENT_API_FILE)), 'activate-plugin_' . INTASTELLAR_WP_CONSENT_API_FILE),
            'label'    => __('Activate WP Consent API', 'intastellar-gdpr-cookie-banner'),
            'external' => false,
        );
    }
    if ($status && ! $status['installed'] && current_user_can('install_plugins')) {
        return array(
            'url'      => wp_nonce_url(self_admin_url('update.php?action=install-plugin&plugin=' . INTASTELLAR_WP_CONSENT_API_SLUG), 'install-plugin_' . INTASTELLAR_WP_CONSENT_API_SLUG),
            'label'    => __('Install WP Consent API', 'intastellar-gdpr-cookie-banner'),
            'external' => false,
        );
    }
    return array(
        'url'      => 'https://wordpress.org/plugins/' . INTASTELLAR_WP_CONSENT_API_SLUG . '/',
        'label'    => __('View WP Consent API', 'intastellar-gdpr-cookie-banner'),
        'external' => true,
    );
}

/**
 * WooCommerce panel for the plugin's Dashboard tab: a warning when attribution runs without consent,
 * a short confirmation when it waits for consent, nothing without WooCommerce.
 */
function intastellar_wc_render_dashboard_notice()
{
    $status = intastellar_wc_consent_status();
    if (! $status || ! $status['attribution']) {
        return;
    }
    if ($status['consent_api']) {
        echo '<p class="intastellar-wc-ok">' . esc_html__('WooCommerce order attribution waits for your visitors’ marketing consent (WP Consent API is active).', 'intastellar-gdpr-cookie-banner') . '</p>';
        return;
    }
    $action = intastellar_wc_consent_api_action();
    ?>
    <section class="intastellar-panel intastellar-wc-warning" role="alert">
        <h2 class="intastellar-panel__title"><?php esc_html_e('WooCommerce sets tracking cookies before consent', 'intastellar-gdpr-cookie-banner'); ?></h2>
        <p class="intastellar-panel__description">
            <?php esc_html_e('WooCommerce records where orders come from in Sourcebuster cookies (sbjs_). It only waits for your visitors’ marketing consent when the WP Consent API plugin is active. Without it, these cookies are set as soon as someone visits your shop.', 'intastellar-gdpr-cookie-banner'); ?>
        </p>
        <p class="intastellar-no-access__actions">
            <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url($action['url']); ?>"<?php echo $action['external'] ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html($action['label']); ?></a>
        </p>
        <p class="intastellar-field__hint"><?php esc_html_e('Or turn off order attribution under WooCommerce → Settings → Advanced → Features.', 'intastellar-gdpr-cookie-banner'); ?></p>
    </section>
    <?php
}

/**
 * One-line warning for the WordPress dashboard widget.
 */
function intastellar_wc_render_widget_notice()
{
    if (! intastellar_wc_needs_consent_api()) {
        return;
    }
    $action = intastellar_wc_consent_api_action();
    printf(
        '<p class="intastellar-widget-warning">%1$s <a href="%2$s"%3$s>%4$s</a></p>',
        esc_html__('WooCommerce order attribution sets cookies before consent.', 'intastellar-gdpr-cookie-banner'),
        esc_url($action['url']),
        $action['external'] ? ' target="_blank" rel="noopener noreferrer"' : '',
        esc_html($action['label'])
    );
}
