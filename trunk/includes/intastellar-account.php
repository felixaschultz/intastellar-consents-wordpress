<?php
if (! defined('ABSPATH')) exit;

/**
 * Intastellar account connection.
 *
 * The admin signs in with the "Sign in with Intastellar" SDK (login.js). The SDK hands the
 * account token to intastellarAccountSignedIn() in intastellar-account.js, which posts it to
 * admin-ajax. From there, two modes:
 *
 * - "site": the server exchanges the account token with the Intastellar Consents API for a
 *   token scoped to this site, stores only that token, and gets the plan and features.
 * - "account": while no Consents API is configured (INTASTELLAR_CONSENTS_API_URL is empty) or
 *   it cannot be reached, the server verifies the account token with Intastellar Accounts and
 *   stores it, so the admin stays signed in. The next plan check exchanges it for a site
 *   connection once the API answers.
 *
 * The account token is kept in both modes: the consent log authenticates with it
 * (see intastellar_account_sign_in_token()).
 *
 * Paid features are delivered by the Intastellar service. The plugin only shows which
 * features the connected plan includes; it does not lock any of its own code.
 *
 * API contract: see dev/ACCOUNT-API.md. Until the real API is live, dev/mu-plugins/
 * intastellar-mock-api.php answers these requests locally.
 */

if (! defined('INTASTELLAR_CONSENTS_API_URL')) {
    // Empty until the Intastellar Consents API is live: signing in then only keeps the admin signed in.
    define('INTASTELLAR_CONSENTS_API_URL', '');
}
if (! defined('INTASTELLAR_ACCOUNT_VERIFY_URL')) {
    define('INTASTELLAR_ACCOUNT_VERIFY_URL', 'https://apis.intastellaraccounts.com/verify');
}
if (! defined('INTASTELLAR_ACCOUNT_SDK_URL')) {
    define('INTASTELLAR_ACCOUNT_SDK_URL', 'https://account.api.intastellarsolutions.com/v1/login.js');
}
if (! defined('INTASTELLAR_ACCOUNT_CLIENT_ID')) {
    define('INTASTELLAR_ACCOUNT_CLIENT_ID', '');
}

/** Connection details (no secrets). */
define('INTASTELLAR_ACCOUNT_OPTION', 'intastellarAccount');
/** Site-scoped API token, kept apart so it is never printed with the connection details. */
define('INTASTELLAR_ACCOUNT_TOKEN_OPTION', 'intastellarAccountToken');
/** Account token from the sign-in SDK. Also authenticates the consent log. */
define('INTASTELLAR_ACCOUNT_SIGNIN_OPTION', 'intastellarAccountSignIn');
/** How long plan information is trusted before it is fetched again. */
define('INTASTELLAR_ACCOUNT_REFRESH_INTERVAL', 12 * HOUR_IN_SECONDS);

/**
 * Paid features the plugin knows how to describe. The API returns the keys a plan includes.
 */
function intastellar_account_feature_catalog()
{
    return array(
        'consent_records'   => array(
            'label'       => __('Consent records', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Proof of every consent decision, stored by Intastellar and exportable as CSV.', 'intastellar-gdpr-cookie-banner'),
        ),
        'cookie_scanner'    => array(
            'label'       => __('Scheduled cookie scans', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Automatic scans that categorize new cookies and alert you when they appear.', 'intastellar-gdpr-cookie-banner'),
        ),
        'consent_analytics' => array(
            'label'       => __('Consent analytics', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Opt-in rates over time, by country and device.', 'intastellar-gdpr-cookie-banner'),
        ),
        'ab_testing_pro'    => array(
            'label'       => __('A/B testing', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Test two banner variants against each other and see which one gets more consent.', 'intastellar-gdpr-cookie-banner'),
        ),
        'multi_domain'      => array(
            'label'       => __('Multiple domains', 'intastellar-gdpr-cookie-banner'),
            'description' => __('Manage the banners of several websites from one account.', 'intastellar-gdpr-cookie-banner'),
        ),
    );
}

/* --------------------------------------------------------------------------
   State
   -------------------------------------------------------------------------- */

/**
 * Stored connection, or null when the site is not connected.
 */
function intastellar_account_get()
{
    $account = get_option(INTASTELLAR_ACCOUNT_OPTION);
    if (! is_array($account)) {
        return null;
    }
    $mode = isset($account['mode']) ? $account['mode'] : 'site';
    $valid = $mode === 'account'
        ? intastellar_get_secret_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION) !== ''
        : ! empty($account['site_id']) && intastellar_get_secret_option(INTASTELLAR_ACCOUNT_TOKEN_OPTION) !== '';
    if (! $valid) {
        return null;
    }
    return wp_parse_args($account, array(
        'mode'         => 'site',
        'site_id'      => '',
        'account'      => array('name' => '', 'email' => '', 'image' => ''),
        'plan'         => array('id' => 'free', 'name' => __('Free', 'intastellar-gdpr-cookie-banner')),
        'features'     => array(),
        'manage_url'   => '',
        'upgrade_url'  => '',
        'connected_at' => 0,
        'checked_at'   => 0,
        'error'        => '',
    ));
}

function intastellar_account_is_connected()
{
    return intastellar_account_get() !== null;
}

/**
 * Site ID for the front-end runtime, or null when not connected. The ID is public:
 * the Intastellar service uses it to decide which paid features to serve.
 */
function intastellar_account_site_id()
{
    $account = intastellar_account_get();
    return $account && $account['site_id'] !== '' ? $account['site_id'] : null;
}

/**
 * Sign-in token of the signed-in admin, or '' when nobody is signed in.
 */
function intastellar_account_sign_in_token()
{
    return intastellar_account_is_connected() ? intastellar_get_secret_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION) : '';
}

/**
 * The signed-in Intastellar user: user ID from the sign-in check, else email, else ''.
 */
function intastellar_account_user_reference()
{
    $account = intastellar_account_get();
    if (! $account) {
        return '';
    }
    if (! empty($account['user_id'])) {
        return (string) $account['user_id'];
    }
    return (string) ($account['account']['email'] ?? '');
}

/**
 * Decode a response from apis.intastellarsolutions.com. Errors can come with HTTP 200 as a JSON
 * string such as "Err_Login_Expired", and PHP warnings can precede the JSON.
 *
 * @return array [ 'data' => mixed (null when nothing could be decoded), 'error' => string ]
 */
function intastellar_api_decode($raw)
{
    $raw  = (string) $raw;
    $data = json_decode($raw, true);
    if ($data === null) {
        $clean = preg_replace('/^.*\b(Warning|Notice|Deprecated|Fatal error)\b.*$/m', '', strip_tags($raw));
        $data  = json_decode(trim($clean), true);
        if ($data === null && preg_match('/[\[{].*[\]}]/s', $clean, $m)) {
            $data = json_decode($m[0], true);
        }
        if ($data === null && preg_match('/"(Err_[A-Za-z_]+)"/', $raw, $m)) {
            $data = $m[1];
        }
    }

    $error = '';
    // A bare string is an error ("Err_Login_Expired", "Method not allowed"), unless it could be a key.
    if (is_string($data) && (strpos($data, 'Err_') === 0 || preg_match('/\s/', $data))) {
        $error = $data;
    } elseif (is_array($data) && isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
        $error = $data['error'];
    }
    return array('data' => $data, 'error' => $error);
}

/**
 * Whether a Consents API is configured. Without one, signing in only keeps the admin signed in.
 */
function intastellar_account_api_configured()
{
    return trim((string) apply_filters('intastellar_account_api_url', INTASTELLAR_CONSENTS_API_URL)) !== '';
}

/**
 * Whether the connected plan includes a feature.
 *
 * @param string $feature Key from intastellar_account_feature_catalog().
 */
function intastellar_account_has_feature($feature)
{
    $account = intastellar_account_get();
    $has = $account !== null && in_array($feature, $account['features'], true);
    return (bool) apply_filters('intastellar_account_has_feature', $has, $feature, $account);
}

/* --------------------------------------------------------------------------
   API client
   -------------------------------------------------------------------------- */

function intastellar_account_api_url($path)
{
    $base = apply_filters('intastellar_account_api_url', INTASTELLAR_CONSENTS_API_URL);
    return untrailingslashit($base) . '/' . ltrim($path, '/');
}

/**
 * Call the Intastellar Consents API.
 *
 * @return array|WP_Error [ 'code' => int, 'body' => array ] or a transport error.
 */
function intastellar_account_request($method, $path, $token, $body = null)
{
    global $wp_version;
    $args = array(
        'method'  => $method,
        'timeout' => 10,
        'headers' => array(
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
            'User-Agent'    => 'IntastellarConsents/' . intastellar_plugin_version() . ' WordPress/' . $wp_version,
        ),
    );
    if ($body !== null) {
        $args['headers']['Content-Type'] = 'application/json';
        $args['body'] = wp_json_encode($body);
    }

    $response = wp_remote_request(intastellar_account_api_url($path), $args);
    if (is_wp_error($response)) {
        return $response;
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return array(
        'code' => (int) wp_remote_retrieve_response_code($response),
        'body' => is_array($data) ? $data : array(),
    );
}

/**
 * Keep only the fields the plugin uses from a site response.
 */
function intastellar_account_sanitize_site($data)
{
    $account = isset($data['account']) && is_array($data['account']) ? $data['account'] : array();
    $plan    = isset($data['plan']) && is_array($data['plan']) ? $data['plan'] : array();
    $catalog = intastellar_account_feature_catalog();

    $features = isset($data['features']) && is_array($data['features']) ? $data['features'] : array();
    $features = array_values(array_filter(array_map('sanitize_key', $features), function ($key) use ($catalog) {
        return isset($catalog[$key]);
    }));

    return array(
        'site_id'     => isset($data['site_id']) ? sanitize_text_field($data['site_id']) : '',
        'account'     => array(
            'name'  => isset($account['name']) ? sanitize_text_field($account['name']) : '',
            'email' => isset($account['email']) ? sanitize_email($account['email']) : '',
            'image' => isset($account['image']) ? esc_url_raw($account['image'], array('https')) : '',
        ),
        'plan'        => array(
            'id'   => isset($plan['id']) ? sanitize_key($plan['id']) : 'free',
            'name' => isset($plan['name']) ? sanitize_text_field($plan['name']) : __('Free', 'intastellar-gdpr-cookie-banner'),
        ),
        'features'    => $features,
        'manage_url'  => isset($data['manage_url']) ? esc_url_raw($data['manage_url'], array('https')) : '',
        'upgrade_url' => isset($data['upgrade_url']) ? esc_url_raw($data['upgrade_url'], array('https')) : '',
    );
}

/**
 * Error message for an API error code.
 */
function intastellar_account_error_message($code)
{
    $messages = array(
        'invalid_token' => __('Your Intastellar sign-in has expired. Please sign in again.', 'intastellar-gdpr-cookie-banner'),
        'domain_taken'  => __('This domain is already connected to another Intastellar account.', 'intastellar-gdpr-cookie-banner'),
        'revoked'       => __('The connection was removed in your Intastellar account. Connect the site again to restore it.', 'intastellar-gdpr-cookie-banner'),
    );
    return isset($messages[$code]) ? $messages[$code] : __('Intastellar could not be reached. Please try again in a moment.', 'intastellar-gdpr-cookie-banner');
}

/**
 * Check an account token from the sign-in SDK with Intastellar Accounts.
 *
 * @return array|WP_Error Account details, or 'invalid_token' / 'unreachable'.
 */
function intastellar_account_verify($account_token)
{
    $response = wp_remote_get(INTASTELLAR_ACCOUNT_VERIFY_URL, array(
        'timeout' => 10,
        'headers' => array('Authorization' => 'Bearer ' . $account_token, 'Accept' => 'application/json'),
    ));
    if (is_wp_error($response)) {
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'), array('detail' => $response->get_error_message()));
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if ($code >= 500 || ! is_array($data)) {
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'), array('detail' => 'Verify: HTTP ' . $code));
    }
    if ((int) ($data['statusCode'] ?? $code) !== 200 || empty($data['account']['user']) || ! is_array($data['account']['user'])) {
        $detail = 'Verify: HTTP ' . $code . (! empty($data['error']) && is_string($data['error']) ? ': ' . $data['error'] : '');
        return new WP_Error('invalid_token', intastellar_account_error_message('invalid_token'), array('detail' => $detail));
    }

    // account.user = { 0: {profile}, name: {firstName, lastName}, email, avatar, username, user_id }
    $user = $data['account']['user'];
    $name = isset($user['name']) && is_array($user['name'])
        ? trim(($user['name']['firstName'] ?? '') . ' ' . ($user['name']['lastName'] ?? ''))
        : (string) ($user['name'] ?? '');
    return array(
        'name'        => sanitize_text_field($name !== '' ? $name : (string) ($user['username'] ?? '')),
        'email'       => sanitize_email((string) ($user['email'] ?? '')),
        'image'       => esc_url_raw((string) ($user['avatar'] ?? ''), array('https')),
        'user_id'     => sanitize_text_field((string) ($user['user_id'] ?? '')),
        'account_url' => esc_url_raw((string) ($data['account']['account_url'] ?? ''), array('https')),
    );
}

/* --------------------------------------------------------------------------
   Connect / refresh / disconnect
   -------------------------------------------------------------------------- */

/**
 * Sign in with an account token from the SDK: connect the site when the Consents API
 * answers, otherwise keep the admin signed in ("account" mode).
 *
 * @return true|WP_Error
 */
function intastellar_account_sign_in($account_token)
{
    if (intastellar_account_api_configured()) {
        $result = intastellar_account_connect($account_token);
        if ($result === true || $result->get_error_code() !== 'unreachable') {
            return $result;
        }
    }

    $user = intastellar_account_verify($account_token);
    if (is_wp_error($user)) {
        return $user;
    }
    intastellar_update_secret_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION, $account_token);
    update_option(INTASTELLAR_ACCOUNT_OPTION, array(
        'mode'         => 'account',
        'account'      => array('name' => $user['name'], 'email' => $user['email'], 'image' => $user['image']),
        'user_id'      => $user['user_id'],
        'manage_url'   => $user['account_url'],
        'connected_at' => time(),
        'checked_at'   => time(),
        'error'        => '',
    ), false);
    return true;
}

/**
 * Exchange an account token from the sign-in SDK for a site connection.
 *
 * @return true|WP_Error
 */
function intastellar_account_connect($account_token)
{
    global $wp_version;
    $response = intastellar_account_request('POST', 'v1/wordpress/connect', $account_token, array(
        'site_url'       => home_url('/'),
        'domain'         => wp_parse_url(home_url(), PHP_URL_HOST),
        'wp_version'     => $wp_version,
        'plugin_version' => intastellar_plugin_version(),
        'locale'         => get_locale(),
    ));
    if (is_wp_error($response)) {
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'), array('detail' => $response->get_error_message()));
    }
    if ($response['code'] !== 200 || empty($response['body']['site_token'])) {
        $code = isset($response['body']['error']) ? sanitize_key($response['body']['error']) : ($response['code'] === 401 ? 'invalid_token' : 'unreachable');
        $detail = 'HTTP ' . $response['code'] . (isset($response['body']['message']) ? ': ' . $response['body']['message'] : '');
        return new WP_Error($code, intastellar_account_error_message($code), array('detail' => $detail));
    }

    $site = intastellar_account_sanitize_site($response['body']);
    if ($site['site_id'] === '') {
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'));
    }
    $site['mode']         = 'site';
    $site['connected_at'] = time();
    $site['checked_at']   = time();
    $site['error']        = '';

    intastellar_update_secret_option(INTASTELLAR_ACCOUNT_TOKEN_OPTION, sanitize_text_field($response['body']['site_token']));
    update_option(INTASTELLAR_ACCOUNT_OPTION, $site, false);
    intastellar_update_secret_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION, $account_token);
    return true;
}

/**
 * Fetch the current plan and features. Keeps the last known plan when the API is unreachable,
 * and removes the connection when the API says the token was revoked.
 *
 * @param bool $force Fetch even when the stored plan is still fresh.
 * @return true|WP_Error
 */
function intastellar_account_refresh($force = false)
{
    $account = intastellar_account_get();
    if (! $account) {
        return new WP_Error('not_connected', '');
    }
    if (! $force && time() - (int) $account['checked_at'] < INTASTELLAR_ACCOUNT_REFRESH_INTERVAL) {
        return true;
    }
    if ($account['mode'] === 'account') {
        return intastellar_account_refresh_sign_in($account);
    }

    $response = intastellar_account_request('GET', 'v1/wordpress/site', intastellar_get_secret_option(INTASTELLAR_ACCOUNT_TOKEN_OPTION));
    if (! is_wp_error($response) && $response['code'] === 401) {
        intastellar_account_forget();
        return new WP_Error('revoked', intastellar_account_error_message('revoked'));
    }
    if (is_wp_error($response) || $response['code'] !== 200) {
        // Try again on the next page load instead of waiting for the full interval.
        $account['checked_at'] = time() - INTASTELLAR_ACCOUNT_REFRESH_INTERVAL + 15 * MINUTE_IN_SECONDS;
        $account['error']      = 'unreachable';
        update_option(INTASTELLAR_ACCOUNT_OPTION, $account, false);
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'));
    }

    $site = intastellar_account_sanitize_site($response['body']);
    $site['site_id']      = $account['site_id'];
    $site['connected_at'] = $account['connected_at'];
    $site['checked_at']   = time();
    $site['error']        = '';
    update_option(INTASTELLAR_ACCOUNT_OPTION, $site, false);
    return true;
}

/**
 * "account" mode: connect the site if the Consents API answers by now, otherwise check that
 * the saved sign-in is still valid.
 *
 * @return true|WP_Error
 */
function intastellar_account_refresh_sign_in($account)
{
    $account_token = intastellar_get_secret_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION);
    if (intastellar_account_api_configured() && intastellar_account_connect($account_token) === true) {
        return true;
    }

    $user = intastellar_account_verify($account_token);
    if (is_wp_error($user) && $user->get_error_code() === 'invalid_token') {
        intastellar_account_forget();
        return $user;
    }
    if (is_wp_error($user)) {
        $account['checked_at'] = time() - INTASTELLAR_ACCOUNT_REFRESH_INTERVAL + 15 * MINUTE_IN_SECONDS;
        $account['error']      = 'unreachable';
        update_option(INTASTELLAR_ACCOUNT_OPTION, $account, false);
        return $user;
    }
    $account['account']    = array('name' => $user['name'], 'email' => $user['email'], 'image' => $user['image']);
    $account['manage_url'] = $user['account_url'];
    $account['checked_at'] = time();
    $account['error']      = '';
    update_option(INTASTELLAR_ACCOUNT_OPTION, $account, false);
    return true;
}

/**
 * Remove the connection on both sides. The local connection is removed even when the API
 * cannot be reached, so the admin is never stuck with a connection they want gone.
 */
function intastellar_account_disconnect()
{
    $account = intastellar_account_get();
    $token   = intastellar_get_secret_option(INTASTELLAR_ACCOUNT_TOKEN_OPTION);
    if ($account && $account['mode'] === 'site' && $token && intastellar_account_api_configured()) {
        intastellar_account_request('DELETE', 'v1/wordpress/site', $token);
    }
    intastellar_account_forget();
}

/** Remove the local connection only. */
function intastellar_account_forget()
{
    delete_option(INTASTELLAR_ACCOUNT_TOKEN_OPTION);
    delete_option(INTASTELLAR_ACCOUNT_SIGNIN_OPTION);
    delete_option(INTASTELLAR_ACCOUNT_OPTION);
    if (function_exists('intastellar_billing_forget')) {
        intastellar_billing_forget();
    }
}

/* --------------------------------------------------------------------------
   Admin handlers
   -------------------------------------------------------------------------- */

add_action('wp_ajax_intastellar_account_connect', 'intastellar_account_ajax_connect');

function intastellar_account_ajax_connect()
{
    if (! current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You are not allowed to change these settings.', 'intastellar-gdpr-cookie-banner')), 403);
    }
    check_ajax_referer('intastellar_account_connect', 'nonce');

    // Opaque bearer token: printable ASCII only. Not passed through sanitize_text_field(),
    // which would strip %xx sequences and change the token.
    $token = isset($_POST['token']) ? trim(wp_unslash($_POST['token'])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated below.
    if ($token === '' || ! preg_match('/^[\x21-\x7E]{1,4096}$/', $token)) {
        wp_send_json_error(array('message' => intastellar_account_error_message('invalid_token'), 'code' => 'malformed_token'), 400);
    }

    $result = intastellar_account_sign_in($token);
    if (is_wp_error($result)) {
        $data = $result->get_error_data();
        wp_send_json_error(array(
            'message' => $result->get_error_message(),
            'code'    => $result->get_error_code(),
            'detail'  => is_array($data) && isset($data['detail']) ? sanitize_text_field($data['detail']) : '',
        ), 400);
    }
    $account = intastellar_account_get();
    wp_send_json_success(array(
        'redirect' => add_query_arg('intastellar_account', $account && $account['mode'] === 'account' ? 'signed_in' : 'connected', intastellar_account_page_url()),
    ));
}

add_action('admin_post_intastellar_account', 'intastellar_account_handle_admin_post');

function intastellar_account_handle_admin_post()
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change these settings.', 'intastellar-gdpr-cookie-banner'), 403);
    }
    check_admin_referer('intastellar_account');

    $action = isset($_POST['intastellar_account_action']) ? sanitize_key(wp_unslash($_POST['intastellar_account_action'])) : '';
    $notice = '';
    if ($action === 'disconnect') {
        $account = intastellar_account_get();
        intastellar_account_disconnect();
        $notice = $account && $account['mode'] === 'account' ? 'signed_out' : 'disconnected';
    } elseif ($action === 'refresh') {
        $result = intastellar_account_refresh(true);
        $notice = is_wp_error($result) ? $result->get_error_code() : 'refreshed';
    } elseif ($action === 'refresh_plan' && function_exists('intastellar_account_plan')) {
        intastellar_account_organisations(true);
        $plan   = intastellar_account_plan(true);
        $notice = $plan && $plan['error'] === '' ? 'refreshed' : 'unreachable';
    }

    wp_safe_redirect(add_query_arg('intastellar_account', $notice, intastellar_account_page_url()));
    exit;
}

function intastellar_account_page_url()
{
    return admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account');
}

add_action('admin_enqueue_scripts', 'intastellar_account_enqueue');

function intastellar_account_enqueue($hook)
{
    if (strpos($hook, 'intastellar-gdpr-cookie-banner/account') === false || intastellar_account_is_connected()) {
        return;
    }
    $version = intastellar_plugin_version();
    // The SDK only loads on this page, once the admin opens it to connect an account.
    wp_enqueue_script('intastellar-account-sdk', INTASTELLAR_ACCOUNT_SDK_URL, array(), null, true);
    wp_enqueue_script('intastellar-account', plugin_dir_url(__FILE__) . 'intastellar-account.js', array('intastellar-account-sdk'), $version, true);
    wp_localize_script('intastellar-account', 'intastellarAccount', array(
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('intastellar_account_connect'),
        'i18n'    => array(
            'connecting'  => __('Connecting your site…', 'intastellar-gdpr-cookie-banner'),
            'failed'      => __('Sign-in did not complete. Please try again.', 'intastellar-gdpr-cookie-banner'),
            'unavailable' => __('The Intastellar sign-in could not be loaded. Check your connection or ad blocker and reload the page.', 'intastellar-gdpr-cookie-banner'),
        ),
    ));
}

/* --------------------------------------------------------------------------
   Account page
   -------------------------------------------------------------------------- */

function intastellarAccountPage()
{
    $account = intastellar_account_get();
    if ($account) {
        intastellar_account_refresh();
        $account = intastellar_account_get();
    }
    // This page always shows the current organisations and plan; other pages use the cached ones.
    if ($account && $account['mode'] === 'account' && function_exists('intastellar_account_plan')) {
        intastellar_account_organisations(true);
        intastellar_account_plan(true);
    }

    $notices = array(
        'connected'    => array('success', __('Your site is now connected to your Intastellar account.', 'intastellar-gdpr-cookie-banner')),
        'refreshed'    => array('success', __('Plan information updated.', 'intastellar-gdpr-cookie-banner')),
        'disconnected' => array('success', __('Your site is no longer connected to an Intastellar account.', 'intastellar-gdpr-cookie-banner')),
        'signed_in'    => array('success', __('You are signed in with your Intastellar account.', 'intastellar-gdpr-cookie-banner')),
        'signed_out'   => array('success', __('You are signed out of your Intastellar account.', 'intastellar-gdpr-cookie-banner')),
        'invalid_token' => array('warning', intastellar_account_error_message('invalid_token')),
        'revoked'      => array('warning', intastellar_account_error_message('revoked')),
        'unreachable'  => array('error', intastellar_account_error_message('unreachable')),
    );
    $notice = isset($_GET['intastellar_account']) ? sanitize_key(wp_unslash($_GET['intastellar_account'])) : '';

    intastellar_admin_page_open(
        __('Intastellar Account', 'intastellar-gdpr-cookie-banner'),
        __('Connect your Intastellar account to use the features of your Intastellar plan on this site.', 'intastellar-gdpr-cookie-banner')
    );

    if (isset($notices[$notice])) {
        printf('<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr($notices[$notice][0]), esc_html($notices[$notice][1]));
    }

    if ($account) {
        intastellar_account_render_connected($account);
    } else {
        intastellar_account_render_connect();
    }
    intastellar_account_render_features($account);

    intastellar_admin_page_close();
}

function intastellar_account_render_connect()
{
?>
    <section class="intastellar-panel intastellar-connect">
        <div class="intastellar-connect__body">
            <h2 class="intastellar-panel__title"><?php esc_html_e('Connect your Intastellar account', 'intastellar-gdpr-cookie-banner'); ?></h2>
            <p class="intastellar-panel__description"><?php esc_html_e('Sign in with the account you use for the Intastellar Consents dashboard, or create one for free. The banner keeps working the same way whether or not you connect.', 'intastellar-gdpr-cookie-banner'); ?></p>
            <div id="intastellarSignin" class="intastellar-connect__button"
                data-app-name="<?php esc_attr_e('Intastellar Consents for WordPress', 'intastellar-gdpr-cookie-banner'); ?>"
                data-client_id="<?php echo esc_attr(apply_filters('intastellar_account_client_id', INTASTELLAR_ACCOUNT_CLIENT_ID)); ?>"
                data-scope="profile"
                data-login_callback="intastellarAccountSignedIn"></div>
            <p class="intastellar-connect__status" id="intastellarAccountStatus" role="status" hidden></p>
        </div>
        <p class="intastellar-field__hint intastellar-connect__privacy">
            <?php
            printf(
                /* translators: %s: domain of this website */
                esc_html__('Signing in opens a window from intastellaraccounts.com. WordPress checks the sign-in with Intastellar and saves it on this site. When your plan is linked to the site, WordPress also sends this site\'s address (%s), WordPress version and language to Intastellar.', 'intastellar-gdpr-cookie-banner'),
                esc_html(wp_parse_url(home_url(), PHP_URL_HOST))
            );
            ?>
        </p>
    </section>
<?php
}

function intastellar_account_render_connected($account)
{
    $name    = $account['account']['name'] ?: $account['account']['email'];
    $initial = function_exists('mb_substr') ? mb_substr($name, 0, 1) : substr($name, 0, 1);
    // "account" mode: signed in, but no Consents API connection (and so no plan) yet.
    $is_site = $account['mode'] === 'site';
?>
    <section class="intastellar-panel">
        <div class="intastellar-account">
            <?php if ($account['account']['image']) : ?>
                <img class="intastellar-account__avatar" src="<?php echo esc_url($account['account']['image']); ?>" alt="" width="56" height="56">
            <?php else : ?>
                <span class="intastellar-account__avatar intastellar-account__avatar--initial" aria-hidden="true"><?php echo esc_html(strtoupper($initial)); ?></span>
            <?php endif; ?>
            <div class="intastellar-account__who">
                <span class="intastellar-account__name"><?php echo esc_html($name); ?></span>
                <?php if ($account['account']['email'] && $account['account']['email'] !== $name) : ?>
                    <span class="intastellar-account__email"><?php echo esc_html($account['account']['email']); ?></span>
                <?php endif; ?>
            </div>
            <span class="intastellar-status is-running"><?php $is_site ? esc_html_e('Connected', 'intastellar-gdpr-cookie-banner') : esc_html_e('Signed in', 'intastellar-gdpr-cookie-banner'); ?></span>
        </div>

        <dl class="intastellar-account__facts">
            <?php if ($is_site) : ?>
                <div>
                    <dt><?php esc_html_e('Plan', 'intastellar-gdpr-cookie-banner'); ?></dt>
                    <dd><span class="intastellar-badge intastellar-badge--accent"><?php echo esc_html($account['plan']['name']); ?></span></dd>
                </div>
            <?php else : ?>
                <?php intastellar_billing_render_facts(); ?>
            <?php endif; ?>
            <?php if ($is_site) : ?>
                <div>
                    <dt><?php esc_html_e('Site ID', 'intastellar-gdpr-cookie-banner'); ?></dt>
                    <dd><code><?php echo esc_html($account['site_id']); ?></code></dd>
                </div>
            <?php endif; ?>
            <div>
                <dt><?php esc_html_e('Connected since', 'intastellar-gdpr-cookie-banner'); ?></dt>
                <dd><?php echo esc_html(wp_date(get_option('date_format'), $account['connected_at'])); ?></dd>
            </div>
            <?php if ($is_site) : ?>
            <div>
                <dt><?php esc_html_e('Plan last checked', 'intastellar-gdpr-cookie-banner'); ?></dt>
                <dd>
                    <?php
                    printf(
                        /* translators: %s: human-readable time difference, e.g. "5 mins" */
                        esc_html__('%s ago', 'intastellar-gdpr-cookie-banner'),
                        esc_html(human_time_diff($account['checked_at']))
                    );
                    if ($account['error']) {
                        echo ' · <span class="intastellar-account__warn">' . esc_html__('Intastellar could not be reached', 'intastellar-gdpr-cookie-banner') . '</span>';
                    }
                    ?>
                </dd>
            </div>
            <?php endif; ?>
        </dl>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="intastellar-form intastellar-account__actions">
            <input type="hidden" name="action" value="intastellar_account">
            <?php wp_nonce_field('intastellar_account'); ?>
            <?php $billing_plan = ! $is_site && function_exists('intastellar_account_plan') ? intastellar_account_plan() : null; ?>
            <?php if ($billing_plan && ! empty($billing_plan['portal_url'])) : ?>
                <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url($billing_plan['portal_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Manage subscription', 'intastellar-gdpr-cookie-banner'); ?></a>
            <?php endif; ?>
            <?php if ($account['manage_url']) : ?>
                <a class="intastellar-button<?php echo $billing_plan && ! empty($billing_plan['portal_url']) ? '' : ' intastellar-button--primary'; ?>" href="<?php echo esc_url($account['manage_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Manage account', 'intastellar-gdpr-cookie-banner'); ?></a>
            <?php endif; ?>
            <?php if ($is_site) : ?>
                <button type="submit" name="intastellar_account_action" value="refresh" class="intastellar-button"><?php esc_html_e('Refresh plan', 'intastellar-gdpr-cookie-banner'); ?></button>
                <button type="submit" name="intastellar_account_action" value="disconnect" class="intastellar-button intastellar-button--ghost" data-intastellar-confirm="<?php esc_attr_e('Disconnect this site from your Intastellar account? Features from your plan stop working on this site.', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Disconnect', 'intastellar-gdpr-cookie-banner'); ?></button>
            <?php else : ?>
                <button type="submit" name="intastellar_account_action" value="refresh_plan" class="intastellar-button"><?php esc_html_e('Refresh plan', 'intastellar-gdpr-cookie-banner'); ?></button>
                <button type="submit" name="intastellar_account_action" value="disconnect" class="intastellar-button intastellar-button--ghost" data-intastellar-confirm="<?php esc_attr_e('Sign out of your Intastellar account on this site?', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Sign out', 'intastellar-gdpr-cookie-banner'); ?></button>
            <?php endif; ?>
        </form>
    </section>
<?php
}

/**
 * Feature overview: what the connected plan includes, or what connecting offers.
 *
 * @param array|null $account Connection, or null when not connected.
 */
function intastellar_account_render_features($account)
{
    $signed_in   = $account && $account['mode'] === 'account';
    $account     = $account && $account['mode'] === 'site' ? $account : null;
    $upgrade_url = $account && $account['upgrade_url'] ? $account['upgrade_url'] : (defined('INTASTELLAR_PRICING_URL') ? INTASTELLAR_PRICING_URL : 'https://intastellar.eu/pricing');
    // Signed in: the organisation's plan from billing decides the consent log; other features are not
    // reported by that API yet, so they get no state.
    $plan     = $signed_in && function_exists('intastellar_account_plan') ? intastellar_account_plan() : null;
    $features = $account ? $account['features'] : array();
    if ($plan && $plan['error'] === '' && in_array($plan['plan'], intastellar_consent_log_plans(), true)) {
        $features[] = 'consent_records';
    }
    if ($plan && $plan['error'] === '' && in_array($plan['plan'], intastellar_ab_testing_plans(), true)) {
        $features[] = 'ab_testing_pro';
    }
    // Upgrade links only where the plan is known to lack the feature.
    $upgradable = array(
        'consent_records' => $plan && intastellar_plan_lacks_consent_log($plan),
        'ab_testing_pro'  => $plan && intastellar_plan_lacks_ab_testing($plan),
    );
?>
    <section class="intastellar-panel">
        <header class="intastellar-panel__header">
            <h2 class="intastellar-panel__title"><?php esc_html_e('Plan features', 'intastellar-gdpr-cookie-banner'); ?></h2>
            <p class="intastellar-panel__description">
                <?php
                if ($account || $signed_in) {
                    esc_html_e('Features run on the Intastellar service and turn on for this site automatically when your plan includes them.', 'intastellar-gdpr-cookie-banner');
                } else {
                    esc_html_e('Available with an Intastellar plan once your site is connected. Everything else in the plugin stays free.', 'intastellar-gdpr-cookie-banner');
                }
                ?>
            </p>
        </header>
        <ul class="intastellar-features">
            <?php foreach (intastellar_account_feature_catalog() as $key => $feature) : $included = in_array($key, $features, true); ?>
                <li class="intastellar-feature<?php echo $included ? ' is-included' : ''; ?>">
                    <span class="intastellar-feature__label"><?php echo esc_html($feature['label']); ?></span>
                    <span class="intastellar-feature__text"><?php echo esc_html($feature['description']); ?></span>
                    <?php if ($included) : ?>
                        <span class="intastellar-feature__state"><?php esc_html_e('Included', 'intastellar-gdpr-cookie-banner'); ?></span>
                    <?php elseif ($account || ! empty($upgradable[$key])) : ?>
                        <a class="intastellar-feature__state" href="<?php echo esc_url($upgrade_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Upgrade', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php
}
