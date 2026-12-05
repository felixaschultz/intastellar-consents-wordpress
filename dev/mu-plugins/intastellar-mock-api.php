<?php
/**
 * Plugin Name: Intastellar Consents – mock account API (development only)
 * Description: Answers the Intastellar Consents API requests from the plugin locally and adds a "Simulate sign-in" button. Never install this on a live site.
 *
 * Mounted as an mu-plugin by the Playground command in dev/README.md. The API contract it
 * implements is documented in dev/ACCOUNT-API.md.
 *
 * Switch scenarios from any admin page with ?intastellar_mock=<scenario>:
 *   free | pro | business  plan returned by the API
 *   revoke                 the next plan check answers 401 (connection removed in the account)
 *   down                   the API is unreachable
 *   domain_taken           connecting fails because the domain belongs to another account
 *   reset                  back to "pro", everything working
 */

if (! defined('ABSPATH')) exit;

// The plugin leaves the API URL empty until the real API is live; give the mock one to answer on.
if (! defined('INTASTELLAR_CONSENTS_API_URL')) {
    define('INTASTELLAR_CONSENTS_API_URL', 'https://consents-api.mock.invalid');
}

const INTASTELLAR_MOCK_OPTION        = 'intastellar_mock_api';
const INTASTELLAR_MOCK_ACCOUNT_TOKEN = 'mock-account-token';

function intastellar_mock_state()
{
    return wp_parse_args(get_option(INTASTELLAR_MOCK_OPTION, array()), array(
        'scenario'   => 'pro',
        'site_token' => '',
        'account'    => array('name' => 'Mock User', 'email' => 'mock@example.com', 'image' => ''),
    ));
}

function intastellar_mock_plans()
{
    return array(
        'free'     => array('name' => 'Free', 'features' => array()),
        'pro'      => array('name' => 'Pro', 'features' => array('consent_records', 'cookie_scanner', 'consent_analytics', 'ab_testing_pro')),
        'business' => array('name' => 'Business', 'features' => array('consent_records', 'cookie_scanner', 'consent_analytics', 'ab_testing_pro', 'multi_domain')),
    );
}

add_action('admin_init', function () {
    if (! isset($_GET['intastellar_mock']) || ! current_user_can('manage_options')) {
        return;
    }
    $scenario = sanitize_key(wp_unslash($_GET['intastellar_mock']));
    $state = intastellar_mock_state();
    $state['scenario'] = $scenario === 'reset' ? 'pro' : $scenario;
    update_option(INTASTELLAR_MOCK_OPTION, $state, false);
});

add_filter('pre_http_request', function ($pre, $args, $url) {
    if (! function_exists('intastellar_account_api_url') || strpos($url, intastellar_account_api_url('')) !== 0) {
        return $pre;
    }
    $state  = intastellar_mock_state();
    $plans  = intastellar_mock_plans();
    $path   = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    $method = isset($args['method']) ? $args['method'] : 'GET';
    $token  = isset($args['headers']['Authorization']) ? substr($args['headers']['Authorization'], 7) : '';

    $respond = function ($code, $body = null) {
        return array(
            'headers'  => array('content-type' => 'application/json'),
            'body'     => $body === null ? '' : wp_json_encode($body),
            'response' => array('code' => $code, 'message' => get_status_header_desc($code)),
            'cookies'  => array(),
            'filename' => null,
        );
    };
    $site = function () use ($plans) {
        $state = intastellar_mock_state();
        $plan = isset($plans[$state['scenario']]) ? $state['scenario'] : 'pro';
        return array(
            'site_id'     => 'site_' . substr(md5(home_url()), 0, 12),
            'account'     => $state['account'],
            'plan'        => array('id' => $plan, 'name' => $plans[$plan]['name']),
            'features'    => $plans[$plan]['features'],
            'manage_url'  => 'https://www.intastellarsolutions.com/solutions/cookie-consents',
            'upgrade_url' => 'https://www.intastellarsolutions.com/solutions/cookie-consents',
        );
    };

    if ($state['scenario'] === 'down') {
        return new WP_Error('http_request_failed', 'Mock: API unreachable');
    }

    if ($method === 'POST' && $path === 'v1/wordpress/connect') {
        // The "Simulate sign-in" token, or a real token from the login.js popup.
        $account = $token === INTASTELLAR_MOCK_ACCOUNT_TOKEN
            ? array('name' => 'Mock User', 'email' => 'mock@example.com', 'image' => '')
            : intastellar_account_verify($token);
        if (is_wp_error($account)) {
            $invalid = $account->get_error_code() === 'invalid_token';
            $data    = $account->get_error_data();
            return $respond($invalid ? 401 : 502, array(
                'error'   => $invalid ? 'invalid_token' : 'verify_unreachable',
                'message' => 'Mock: ' . (is_array($data) && isset($data['detail']) ? $data['detail'] : $account->get_error_message()),
            ));
        }
        $account = array('name' => $account['name'], 'email' => $account['email'], 'image' => $account['image']);
        if ($state['scenario'] === 'domain_taken') {
            return $respond(409, array('error' => 'domain_taken'));
        }
        $state['site_token'] = 'mock-site-' . wp_generate_password(24, false);
        $state['account']    = $account;
        update_option(INTASTELLAR_MOCK_OPTION, $state, false);
        return $respond(200, array_merge($site(), array('site_token' => $state['site_token'])));
    }

    $valid = $state['site_token'] !== '' && hash_equals($state['site_token'], $token);
    if ($path === 'v1/wordpress/site' && $method === 'GET') {
        if (! $valid || $state['scenario'] === 'revoke') {
            return $respond(401, array('error' => 'revoked'));
        }
        return $respond(200, $site());
    }
    if ($path === 'v1/wordpress/site' && $method === 'DELETE') {
        $state['site_token'] = '';
        update_option(INTASTELLAR_MOCK_OPTION, $state, false);
        return $respond(204);
    }
    return $respond(404, array('error' => 'not_found'));
}, 10, 3);

/* Banner on the plugin pages so nobody mistakes the mock for the real service. */
add_action('admin_notices', function () {
    $screen = get_current_screen();
    if (! $screen || strpos($screen->id, 'intastellar-gdpr-cookie-banner') === false) {
        return;
    }
    $state = intastellar_mock_state();
    $links = array();
    foreach (array('free', 'pro', 'business', 'revoke', 'down', 'domain_taken', 'reset') as $scenario) {
        $links[] = sprintf('<a href="%s">%s</a>', esc_url(add_query_arg('intastellar_mock', $scenario)), esc_html($scenario));
    }
    printf(
        '<div class="notice notice-info"><p><strong>Mock Intastellar API</strong> · scenario: <code>%s</code> · switch: %s</p></div>',
        esc_html($state['scenario']),
        implode(' · ', $links) // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
    );
});

/* "Simulate sign-in" stands in for the SDK popup: it sets the cookie the SDK would set and calls the same callback. */
add_action('admin_footer', function () {
    $screen = get_current_screen();
    if (! $screen || strpos($screen->id, 'intastellar-gdpr-cookie-banner/account') === false) {
        return;
    }
    ?>
    <script>
    (function () {
        var body = document.querySelector(".intastellar-connect__body");
        if (!body || typeof window.intastellarAccountSignedIn !== "function") return;
        var button = document.createElement("button");
        button.type = "button";
        button.className = "intastellar-button";
        button.textContent = "Simulate sign-in (mock API)";
        button.addEventListener("click", function () {
            document.cookie = "inta_acc=<?php echo esc_js(INTASTELLAR_MOCK_ACCOUNT_TOKEN); ?>; path=/; SameSite=Lax";
            window.intastellarAccountSignedIn();
        });
        body.insertBefore(button, document.getElementById("intastellarAccountStatus"));
    })();
    </script>
    <?php
});
