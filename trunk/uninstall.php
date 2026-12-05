<?php
/**
 * Removes all plugin data when the plugin is deleted from the Plugins screen.
 * WordPress only runs this file from the plugin's root folder.
 */
if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Tell the Intastellar service the site is gone, so the connection does not linger in the account.
require_once __DIR__ . '/includes/intastellar-secrets.php';
$intastellar_token = intastellar_get_secret_option('intastellarAccountToken');
$intastellar_api   = defined('INTASTELLAR_CONSENTS_API_URL') ? INTASTELLAR_CONSENTS_API_URL : '';
if ($intastellar_token && $intastellar_api !== '') {
    wp_remote_request(untrailingslashit($intastellar_api) . '/v1/wordpress/site', array(
        'method'   => 'DELETE',
        'timeout'  => 5,
        'blocking' => false,
        'headers'  => array('Authorization' => 'Bearer ' . $intastellar_token),
    ));
}

$intastellar_options = array(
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
    'intastellarCookieBanner',
    'intastellarABTest',
    'intastellarAccount',
    'intastellarAccountToken',
    'intastellarAccountSignIn',
    'intastellarAccountOrganisations',
    'intastellarAccountOrganisation',
    'intastellarAccountPlan',
    'intastellar_plugin_activated_at',
    'intastellar_review_prompt_dismissed',
);
foreach ($intastellar_options as $intastellar_option) {
    delete_option($intastellar_option);
}

// A/B test counters (intastellar_ab_*) and cached cookie tables (ics_ct_*).
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('intastellar_ab_') . '%',
    $wpdb->esc_like('_transient_ics_ct_') . '%',
    $wpdb->esc_like('_transient_timeout_ics_ct_') . '%'
));
