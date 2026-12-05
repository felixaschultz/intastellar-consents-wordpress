<?php
if (! defined('ABSPATH')) exit;

/**
 * Organisation and Intastellar Consents plan of the signed-in account.
 *
 * - Organisations: POST https://apis.intastellarsolutions.com/analytics/settings/getOrganisation
 *   with Authorization: Bearer <sign-in token> and {"organisationMember": "<email>"}.
 *   Answers [{ id, name, access: { type, uri } }, ...].
 * - Plan: GET https://www.intastellarconsents.com/api/billing-subscription
 *   with Authorization: Bearer <sign-in token> and Organisation: <organisation id>.
 *
 * Both are cached for INTASTELLAR_ACCOUNT_REFRESH_INTERVAL. The plan only decides what the plugin
 * shows (plan name, upgrade hint); the Intastellar APIs enforce access themselves. When the plan
 * cannot be read, nothing is blocked.
 */

if (! defined('INTASTELLAR_ORGANISATIONS_URL')) {
    define('INTASTELLAR_ORGANISATIONS_URL', 'https://apis.intastellarsolutions.com/analytics/settings/getOrganisation');
}
if (! defined('INTASTELLAR_BILLING_URL')) {
    define('INTASTELLAR_BILLING_URL', 'https://www.intastellarconsents.com/api/billing-subscription');
}

/** Cached organisations: [ list => [[id, name]], checked_at ]. */
define('INTASTELLAR_ORGANISATIONS_OPTION', 'intastellarAccountOrganisations');
/** Organisation chosen on the Account tab (when the account belongs to several). */
define('INTASTELLAR_ORGANISATION_OPTION', 'intastellarAccountOrganisation');
/** Cached plan: [ org_id, plan, name, status, checked_at, error, detail ]. */
define('INTASTELLAR_PLAN_OPTION', 'intastellarAccountPlan');

/** Plans that include the consent log. */
function intastellar_consent_log_plans()
{
    // "paid": an active subscription whose tier is not named (every paid plan includes the consent log).
    return (array) apply_filters('intastellar_consent_log_plans', array('personal', 'starter', 'growth', 'agency_pro', 'paid'));
}

/** Plans that include A/B testing. */
function intastellar_ab_testing_plans()
{
    return (array) apply_filters('intastellar_ab_testing_plans', array('starter', 'growth', 'agency_pro'));
}

/**
 * Whether the plan is known not to include A/B testing. Unknown plans, failed checks and paid
 * subscriptions without a named tier never block: the Intastellar runtime decides then.
 */
function intastellar_plan_lacks_ab_testing($plan)
{
    return is_array($plan) && $plan['error'] === '' && $plan['plan'] !== '' && $plan['plan'] !== 'paid'
        && ! in_array($plan['plan'], intastellar_ab_testing_plans(), true);
}

/**
 * The cached plan, without any request. For the front end, so visitors never wait for billing.
 */
function intastellar_cached_plan()
{
    $plan = get_option(INTASTELLAR_PLAN_OPTION);
    return is_array($plan) ? wp_parse_args($plan, array('plan' => '', 'error' => '')) : null;
}

/* --------------------------------------------------------------------------
   Organisations
   -------------------------------------------------------------------------- */

/**
 * Organisations of the signed-in account.
 *
 * @return array|WP_Error [ [ 'id' => int, 'name' => string ], ... ]
 */
function intastellar_account_organisations($refresh = false)
{
    $token   = intastellar_account_sign_in_token();
    $account = intastellar_account_get();
    if ($token === '' || ! $account) {
        return array();
    }
    $cached = get_option(INTASTELLAR_ORGANISATIONS_OPTION);
    if (! $refresh && is_array($cached) && isset($cached['list']) && time() - (int) $cached['checked_at'] < INTASTELLAR_ACCOUNT_REFRESH_INTERVAL) {
        return $cached['list'];
    }

    $response = wp_remote_post(INTASTELLAR_ORGANISATIONS_URL, array(
        'timeout' => 15,
        'headers' => array('Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Accept' => 'application/json'),
        'body'    => wp_json_encode(array('organisationMember' => (string) ($account['account']['email'] ?? ''))),
    ));
    if (is_wp_error($response)) {
        return new WP_Error('unreachable', intastellar_account_error_message('unreachable'), array('detail' => $response->get_error_message()));
    }
    $decoded = intastellar_api_decode(wp_remote_retrieve_body($response));
    if ($decoded['error'] !== '' || ! is_array($decoded['data'])) {
        $detail = 'Organisations: ' . ($decoded['error'] !== '' ? $decoded['error'] : 'HTTP ' . wp_remote_retrieve_response_code($response));
        return new WP_Error(preg_match('/login|token/i', $decoded['error']) ? 'login_expired' : 'unreachable', intastellar_account_error_message('unreachable'), array('detail' => $detail));
    }

    $list = array();
    foreach ($decoded['data'] as $organisation) {
        $id = is_array($organisation) ? (int) ($organisation['id'] ?? $organisation['organisationId'] ?? 0) : 0;
        if ($id > 0) {
            $list[] = array('id' => $id, 'name' => sanitize_text_field((string) ($organisation['name'] ?? '')));
        }
    }
    update_option(INTASTELLAR_ORGANISATIONS_OPTION, array('list' => $list, 'checked_at' => time()), false);
    return $list;
}

/**
 * ID of the organisation the plugin works with: the one chosen on the Account tab, else the
 * account's first organisation. 0 when unknown.
 */
function intastellar_account_organisation_id()
{
    $list = intastellar_account_organisations();
    if (is_wp_error($list) || ! $list) {
        return 0;
    }
    $chosen = (int) get_option(INTASTELLAR_ORGANISATION_OPTION, 0);
    foreach ($list as $organisation) {
        if ($organisation['id'] === $chosen) {
            return $chosen;
        }
    }
    return $list[0]['id'];
}

/* --------------------------------------------------------------------------
   Plan
   -------------------------------------------------------------------------- */

/**
 * The organisation's Intastellar Consents plan.
 *
 * @return array|null [ plan (id, e.g. "free"), name, status, error, detail ], or null when not signed in.
 *                    'plan' is '' when it could not be read.
 */
function intastellar_account_plan($refresh = false)
{
    $token = intastellar_account_sign_in_token();
    if ($token === '') {
        return null;
    }
    $org_id = intastellar_account_organisation_id();
    $cached = get_option(INTASTELLAR_PLAN_OPTION);
    if (! $refresh && is_array($cached) && (int) $cached['org_id'] === $org_id && time() - (int) $cached['checked_at'] < INTASTELLAR_ACCOUNT_REFRESH_INTERVAL) {
        return $cached;
    }

    $plan = array('org_id' => $org_id, 'plan' => '', 'name' => '', 'status' => '', 'period_end' => 0, 'ending' => false, 'portal_url' => '', 'checked_at' => time(), 'error' => '', 'detail' => '');
    if ($org_id === 0) {
        $organisations = intastellar_account_organisations();
        $plan['error']  = is_wp_error($organisations) ? $organisations->get_error_code() : 'no_organisation';
        $plan['detail'] = is_wp_error($organisations) ? (string) ($organisations->get_error_data()['detail'] ?? '') : '';
    } else {
        $response = wp_remote_get(INTASTELLAR_BILLING_URL, array(
            'timeout' => 15,
            'headers' => array('Authorization' => 'Bearer ' . $token, 'Organisation' => (string) $org_id, 'Accept' => 'application/json'),
        ));
        if (is_wp_error($response)) {
            $plan['error']  = 'unreachable';
            $plan['detail'] = $response->get_error_message();
        } else {
            $status  = (int) wp_remote_retrieve_response_code($response);
            $decoded = intastellar_api_decode(wp_remote_retrieve_body($response));
            if ($decoded['error'] !== '' || $status >= 400) {
                $plan['error']  = $status === 401 ? 'login_expired' : 'billing_error';
                $plan['detail'] = 'Billing: HTTP ' . $status . ($decoded['error'] !== '' ? ': ' . $decoded['error'] : '');
            } else {
                $parsed = intastellar_billing_parse($decoded['data']);
                if ($parsed) {
                    $plan = array_merge($plan, $parsed);
                } else {
                    $plan['error']  = 'unreadable';
                    // Field names only, no values.
                    $plan['detail'] = 'Billing: ' . intastellar_billing_shape($decoded['data']);
                }
            }
        }
    }
    if ($plan['error'] !== '') {
        // Try again after 15 minutes instead of the full interval.
        $plan['checked_at'] = time() - INTASTELLAR_ACCOUNT_REFRESH_INTERVAL + 15 * MINUTE_IN_SECONDS;
        // Keep showing the last known plan of this organisation. With 'error' set it never blocks anything.
        if (is_array($cached) && (int) $cached['org_id'] === $org_id && ! empty($cached['plan'])) {
            foreach (array('plan', 'name', 'status', 'period_end', 'ending', 'portal_url') as $field) {
                $plan[$field] = $cached[$field] ?? $plan[$field];
            }
        }
    }
    update_option(INTASTELLAR_PLAN_OPTION, $plan, false);
    return $plan;
}

/**
 * Plan and status from a billing-subscription response, or null when they cannot be found.
 * No subscription at all means the Free plan.
 *
 * The endpoint answers { subscription, status, current_period_end, cancel_at_period_end, portal_url },
 * with the plan (or a subscription ID) in "subscription". Other shapes are read as a fallback.
 *
 * @return array|null [ plan, name, status, period_end, ending, portal_url ]
 */
function intastellar_billing_parse($data)
{
    if (is_array($data) && array_key_exists('subscription', $data) && ! is_array($data['subscription'])) {
        $status = isset($data['status']) && is_scalar($data['status']) ? strtolower((string) $data['status']) : '';
        $end    = $data['current_period_end'] ?? 0;
        $end    = is_numeric($end) ? (int) $end : (is_string($end) ? (int) strtotime($end) : 0);
        $extra  = array(
            'status'     => $status,
            'period_end' => $end > 100000000000 ? (int) floor($end / 1000) : $end,
            'ending'     => ! empty($data['cancel_at_period_end']),
            'portal_url' => isset($data['portal_url']) && is_string($data['portal_url']) ? esc_url_raw($data['portal_url'], array('https')) : '',
        );
        $subscription = is_scalar($data['subscription']) ? trim((string) $data['subscription']) : '';
        $ended = in_array($status, array('canceled', 'cancelled', 'incomplete_expired', 'unpaid', 'expired', 'inactive', 'none'), true);
        if ($subscription === '' || $ended) {
            return array('plan' => 'free', 'name' => 'Free') + $extra;
        }
        // A subscription ID (Stripe "sub_…") instead of a plan name: paid, tier unknown.
        if (preg_match('/^(sub|si|price|prod)_[A-Za-z0-9]+$/', $subscription)) {
            return array('plan' => 'paid', 'name' => '') + $extra;
        }
        $name = trim(preg_replace('/^intastellar\s+(consents|analytics)\s*:?\s*/i', '', $subscription));
        $id   = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
        return array('plan' => $id, 'name' => sanitize_text_field(ucwords(str_replace('_', ' ', $name)))) + $extra;
    }

    if ($data === null || $data === array() || (is_array($data) && array_key_exists('subscription', $data) && empty($data['subscription']))) {
        return array('plan' => 'free', 'name' => 'Free', 'status' => '');
    }
    if (! is_array($data)) {
        return null;
    }
    // Unwrap { data: ... } / { subscription: ... }; from a list, prefer the Consents subscription.
    foreach (array('data', 'subscription') as $wrapper) {
        if (isset($data[$wrapper]) && is_array($data[$wrapper])) {
            $data = $data[$wrapper];
        }
    }
    if (isset($data[0])) {
        $list = array_filter($data, 'is_array');
        $consents = array_filter($list, function ($item) {
            return stripos(wp_json_encode($item), 'consent') !== false;
        });
        $data = $consents ? reset($consents) : reset($list);
        if (! is_array($data)) {
            return null;
        }
    }

    $name = '';
    foreach (array('plan', 'planName', 'plan_name', 'planId', 'plan_id', 'tier', 'product', 'productName', 'name') as $field) {
        $value = $data[$field] ?? null;
        if (is_array($value)) {
            $value = $value['name'] ?? $value['id'] ?? $value['slug'] ?? $value['key'] ?? null;
        }
        if (is_scalar($value) && trim((string) $value) !== '') {
            $name = trim((string) $value);
            break;
        }
    }
    if ($name === '') {
        return null;
    }
    $name = trim(preg_replace('/^intastellar\s+(consents|analytics)\s*:?\s*/i', '', $name));
    $id   = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
    $status = isset($data['status']) && is_scalar($data['status']) ? strtolower((string) $data['status']) : '';

    // An ended subscription leaves the organisation on Free.
    if (in_array($status, array('canceled', 'cancelled', 'incomplete_expired', 'unpaid', 'expired', 'inactive'), true)) {
        return array('plan' => 'free', 'name' => 'Free', 'status' => $status);
    }
    return array('plan' => $id, 'name' => sanitize_text_field($name), 'status' => $status);
}

/**
 * Field names of a response, without values, e.g. "{data: {id, status, items: [...]}}".
 */
function intastellar_billing_shape($data, $depth = 0)
{
    if (! is_array($data)) {
        return gettype($data);
    }
    if ($depth > 2) {
        return '…';
    }
    if (isset($data[0]) || $data === array()) {
        return '[' . ($data ? intastellar_billing_shape($data[0], $depth + 1) : '') . ']';
    }
    $parts = array();
    foreach (array_slice($data, 0, 12, true) as $field => $value) {
        $parts[] = is_array($value) ? $field . ': ' . intastellar_billing_shape($value, $depth + 1) : $field;
    }
    return '{' . implode(', ', $parts) . '}';
}

/**
 * Whether the plan is known not to include the consent log. Unknown plans never block:
 * the consent-log API decides then.
 */
function intastellar_plan_lacks_consent_log($plan)
{
    return is_array($plan) && $plan['error'] === '' && $plan['plan'] === 'free';
}

/**
 * Name to show for a plan.
 */
function intastellar_plan_display_name($plan)
{
    if ($plan['plan'] === 'free') {
        return __('Free', 'intastellar-gdpr-cookie-banner');
    }
    if ($plan['plan'] === 'paid' || $plan['name'] === '') {
        return __('Paid plan', 'intastellar-gdpr-cookie-banner');
    }
    return $plan['name'];
}

/** Remove cached organisation and plan (sign-out). */
function intastellar_billing_forget()
{
    delete_option(INTASTELLAR_ORGANISATIONS_OPTION);
    delete_option(INTASTELLAR_ORGANISATION_OPTION);
    delete_option(INTASTELLAR_PLAN_OPTION);
}

/* --------------------------------------------------------------------------
   Account tab: choose organisation (the Refresh plan button goes through the account form)
   -------------------------------------------------------------------------- */

add_action('admin_post_intastellar_billing', 'intastellar_billing_handle_admin_post');

function intastellar_billing_handle_admin_post()
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change these settings.', 'intastellar-gdpr-cookie-banner'), 403);
    }
    check_admin_referer('intastellar_billing');

    if (isset($_POST['intastellar_organisation'])) {
        update_option(INTASTELLAR_ORGANISATION_OPTION, absint($_POST['intastellar_organisation']), false);
    }
    $plan = intastellar_account_plan(true);
    wp_safe_redirect(add_query_arg('intastellar_account', $plan && $plan['error'] === '' ? 'refreshed' : 'unreachable', intastellar_account_page_url()));
    exit;
}

/**
 * Organisation and plan rows for the Account tab ("account" mode).
 */
function intastellar_billing_render_facts()
{
    $organisations = intastellar_account_organisations();
    $plan          = intastellar_account_plan();
    $org_id        = intastellar_account_organisation_id();
    ?>
    <div>
        <dt><?php esc_html_e('Organisation', 'intastellar-gdpr-cookie-banner'); ?></dt>
        <dd>
            <?php
            if (is_wp_error($organisations) || ! $organisations) {
                echo '—';
            } elseif (count($organisations) === 1) {
                echo esc_html($organisations[0]['name'] !== '' ? $organisations[0]['name'] : '#' . $organisations[0]['id']);
            } else {
                ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="intastellar-form intastellar-org-switch">
                    <input type="hidden" name="action" value="intastellar_billing">
                    <?php wp_nonce_field('intastellar_billing'); ?>
                    <label class="screen-reader-text" for="intastellar_organisation"><?php esc_html_e('Organisation', 'intastellar-gdpr-cookie-banner'); ?></label>
                    <select id="intastellar_organisation" name="intastellar_organisation" class="intastellar-input" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                        <?php foreach ($organisations as $organisation) : ?>
                            <option value="<?php echo esc_attr($organisation['id']); ?>" <?php selected($organisation['id'], $org_id); ?>><?php echo esc_html($organisation['name'] !== '' ? $organisation['name'] : '#' . $organisation['id']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php
            }
            ?>
        </dd>
    </div>
    <div>
        <dt><?php esc_html_e('Plan', 'intastellar-gdpr-cookie-banner'); ?></dt>
        <dd>
            <?php if ($plan && $plan['plan'] !== '') : ?>
                <span class="intastellar-badge intastellar-badge--accent"><?php echo esc_html(intastellar_plan_display_name($plan)); ?></span>
                <?php if ($plan['status'] === 'trialing') : ?>
                    <span class="intastellar-badge"><?php esc_html_e('Trial', 'intastellar-gdpr-cookie-banner'); ?></span>
                <?php elseif ($plan['status'] === 'past_due') : ?>
                    <span class="intastellar-account__warn"><?php esc_html_e('Payment due', 'intastellar-gdpr-cookie-banner'); ?></span>
                <?php endif; ?>
                <?php if (! empty($plan['period_end']) && $plan['plan'] !== 'free') : $end_date = wp_date(get_option('date_format'), (int) $plan['period_end']); ?>
                    <span class="intastellar-account__period">
                        <?php
                        if (! empty($plan['ending'])) {
                            /* translators: %s: date */
                            printf(esc_html__('Ends %s', 'intastellar-gdpr-cookie-banner'), esc_html($end_date));
                        } elseif ($plan['status'] === 'trialing') {
                            /* translators: %s: date */
                            printf(esc_html__('Trial until %s', 'intastellar-gdpr-cookie-banner'), esc_html($end_date));
                        } else {
                            /* translators: %s: date */
                            printf(esc_html__('Renews %s', 'intastellar-gdpr-cookie-banner'), esc_html($end_date));
                        }
                        ?>
                    </span>
                <?php endif; ?>
                <?php if ($plan['error'] !== '') : ?>
                    <span class="intastellar-account__warn intastellar-account__detail"><?php esc_html_e('Could not be checked', 'intastellar-gdpr-cookie-banner'); ?> · <?php echo esc_html($plan['detail']); ?></span>
                <?php endif; ?>
            <?php else : ?>
                <span class="intastellar-account__warn"><?php esc_html_e('Could not be checked', 'intastellar-gdpr-cookie-banner'); ?></span>
                <?php if ($plan && $plan['detail'] !== '') : ?>
                    <code class="intastellar-account__detail"><?php echo esc_html($plan['detail']); ?></code>
                <?php endif; ?>
            <?php endif; ?>
        </dd>
    </div>
    <?php
}
