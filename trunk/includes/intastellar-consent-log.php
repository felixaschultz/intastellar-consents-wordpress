<?php
if (! defined('ABSPATH')) exit;

/**
 * Consent log: the site's consent decisions, read from the Intastellar consent-log API.
 *
 * GET https://apis.intastellarsolutions.com/cmp/consent-log
 *   Authorization: Bearer <sign-in token>   plus X-User-Email (the token may lack an email claim)
 *   ?domain=      required; the signed-in user must be a member of the organisation that owns it
 *   ?from=&to=    YYYY-MM-DD, UTC, inclusive (the API caps the window at a year)
 *   ?offset=&limit=  limit 1–500;  ?order=desc|asc;  ?bots=1 to include suspected bots
 * Response: { domain, from, to, total, offset, limit, rows: [{ timestamp, visitor,
 *   choices: { necessary, functional, analytics, marketing } ("accepted"|"declined"|"missing"),
 *   method, regulation, country, region, language, page, bannerVersion }] }
 *
 * Requests go from the WordPress server, so the token never reaches the browser.
 */

if (! defined('INTASTELLAR_CONSENT_LOG_URL')) {
    define('INTASTELLAR_CONSENT_LOG_URL', 'https://apis.intastellarsolutions.com/cmp/consent-log');
}
if (! defined('INTASTELLAR_PRICING_URL')) {
    define('INTASTELLAR_PRICING_URL', 'https://intastellar.eu/pricing');
}
if (! defined('INTASTELLAR_CONSENT_LOG_DOMAIN')) {
    // Overrides the domain the consent log is read for, e.g. to test a live domain from a local site.
    define('INTASTELLAR_CONSENT_LOG_DOMAIN', '');
}

/** Rows per page in the admin table. */
define('INTASTELLAR_CONSENT_LOG_PAGE_SIZE', 50);
/** Rows per API request (the API's maximum) and the overall cap for CSV exports. */
define('INTASTELLAR_CONSENT_LOG_EXPORT_BATCH', 500);
define('INTASTELLAR_CONSENT_LOG_EXPORT_MAX', 50000);

/* --------------------------------------------------------------------------
   API
   -------------------------------------------------------------------------- */

/**
 * Filters from the request (GET for the page, POST for the export), with defaults.
 */
function intastellar_consent_log_filters($source)
{
    $date = function ($key, $default) use ($source) {
        $value = isset($source[$key]) ? sanitize_text_field(wp_unslash($source[$key])) : '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : $default;
    };

    $filters = array(
        'from'         => $date('from', gmdate('Y-m-d', strtotime('-29 days'))),
        'to'           => $date('to', gmdate('Y-m-d')),
        // Checkboxes: unchecked means absent, so only default to "on" when the form was not submitted.
        'exclude_bots' => isset($source['filtered']) ? ! empty($source['exclude_bots']) : true,
        'page'         => isset($source['paged']) ? max(1, (int) $source['paged']) : 1,
    );
    if ($filters['from'] > $filters['to']) {
        list($filters['from'], $filters['to']) = array($filters['to'], $filters['from']);
    }
    return $filters;
}

/**
 * Domain the consent log is read for: the Main domain from Banner Settings (the domain registered
 * with Intastellar), else the WordPress host.
 */
function intastellar_consent_log_domain()
{
    $domain = INTASTELLAR_CONSENT_LOG_DOMAIN !== '' ? INTASTELLAR_CONSENT_LOG_DOMAIN : (string) get_option('intastellarSiteRoot');
    $domain = trim(preg_replace('#^https?://#i', '', $domain), "/ \t\n\r");
    if ($domain === '') {
        $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    }
    return strtolower((string) apply_filters('intastellar_consent_log_domain', $domain));
}

/**
 * Whether a domain only exists on this machine (Intastellar has no consent decisions for it).
 */
function intastellar_consent_log_is_local_domain($domain)
{
    $host = preg_replace('/:\d+$/', '', $domain);
    return $host === ''
        || strpos($host, '.') === false
        || preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|0\.0\.0\.0$|\[?::1\]?$)/', $host)
        || preg_match('/\.(local|localhost|test|example|invalid|internal|lan|home\.arpa)$/', $host);
}

/**
 * Fetch one page of the consent log.
 *
 * @return array|WP_Error [ 'records' => array, 'total' => int, 'readable' => bool, 'raw' => string ]
 */
function intastellar_consent_log_fetch($filters, $offset, $limit)
{
    $token = function_exists('intastellar_account_sign_in_token') ? intastellar_account_sign_in_token() : '';
    if ($token === '') {
        return new WP_Error('not_signed_in', __('Sign in with your Intastellar account to see the consent log.', 'intastellar-gdpr-cookie-banner'));
    }
    $account = intastellar_account_get();

    $query = array(
        'domain' => intastellar_consent_log_domain(),
        'from'   => $filters['from'],
        'to'     => $filters['to'],
        'offset' => (int) $offset,
        'limit'  => (int) $limit,
        'order'  => 'desc',
    );
    if (! $filters['exclude_bots']) {
        $query['bots'] = 1;
    }
    $headers = array(
        'Authorization' => 'Bearer ' . $token,
        'Accept'        => 'application/json',
        // The organisation selected on the Account tab: the API only shows the log when it owns the
        // domain. (Authentication.php also needs this header to read the token, so it is never empty.)
        'Organisation'  => (string) (intastellar_consent_log_organisation_id() ?: (intastellar_account_user_reference() ?: '-')),
    );
    if (! empty($account['account']['email'])) {
        $headers['X-User-Email'] = $account['account']['email'];
    }

    $response = wp_remote_get(add_query_arg($query, INTASTELLAR_CONSENT_LOG_URL), array('timeout' => 15, 'headers' => $headers));
    if (is_wp_error($response)) {
        return new WP_Error('unreachable', __('Intastellar could not be reached. Please try again in a moment.', 'intastellar-gdpr-cookie-banner'), array('detail' => $response->get_error_message()));
    }

    // Authentication errors can come as HTTP 200 with a bare "Err_..." string, so decode before trusting the status.
    $status  = (int) wp_remote_retrieve_response_code($response);
    $raw     = (string) wp_remote_retrieve_body($response);
    $decoded = intastellar_api_decode($raw);
    $error   = $decoded['error'];
    if ($error !== '' || $status >= 400) {
        $detail = 'HTTP ' . $status . ($error !== '' ? ': ' . $error : ': ' . intastellar_consent_log_excerpt($raw));
        if ($status === 401 || preg_match('/login|token/i', $error)) {
            return new WP_Error('login_expired', __('Intastellar did not accept your sign-in for the consent log. Sign out and sign in again on the Account tab.', 'intastellar-gdpr-cookie-banner'), array('detail' => $detail));
        }
        // The organisation's plan does not include the consent log (enforced by the API).
        if ($status === 402 || $error === 'plan_required') {
            $body = is_array($decoded['data']) ? $decoded['data'] : array();
            $upgrade = isset($body['upgrade_url']) && is_string($body['upgrade_url']) ? esc_url_raw($body['upgrade_url'], array('https')) : '';
            return new WP_Error('plan_required', __('Your Intastellar plan does not include the consent log.', 'intastellar-gdpr-cookie-banner'), array(
                'detail'        => $detail,
                'plan'          => isset($body['plan']) && is_string($body['plan']) ? sanitize_key($body['plan']) : '',
                'required_plan' => isset($body['required_plan']) && is_string($body['required_plan']) ? sanitize_key($body['required_plan']) : 'personal',
                'upgrade_url'   => $upgrade !== '' ? $upgrade : INTASTELLAR_PRICING_URL,
            ));
        }
        if ($status === 403 && stripos($error, 'organisation') !== false) {
            return new WP_Error('wrong_organisation', __('This domain does not belong to the organisation selected on the Account tab.', 'intastellar-gdpr-cookie-banner'), array('detail' => $detail));
        }
        if ($status === 403) {
            return new WP_Error('forbidden', __('Your Intastellar account does not have access to the consent log for this domain.', 'intastellar-gdpr-cookie-banner'), array('detail' => $detail));
        }
        if ($status === 404) {
            return new WP_Error('unknown_domain', __('Intastellar Consents has no site with this domain. Check the Main domain in Banner Settings.', 'intastellar-gdpr-cookie-banner'), array('detail' => $detail));
        }
        return new WP_Error('api_error', __('The consent log could not be loaded.', 'intastellar-gdpr-cookie-banner'), array('detail' => $detail));
    }

    $data = $decoded['data'];
    if (! is_array($data) || ! isset($data['rows']) || ! is_array($data['rows'])) {
        return array('records' => array(), 'total' => 0, 'readable' => false, 'raw' => $raw);
    }
    $records = array();
    foreach ($data['rows'] as $row) {
        if (is_array($row)) {
            $records[] = intastellar_consent_log_record($row);
        }
    }
    return array(
        'records'  => $records,
        'total'    => isset($data['total']) ? (int) $data['total'] : count($records),
        'readable' => true,
        'raw'      => $raw,
    );
}

/**
 * Organisation selected on the Account tab, or 0 when unknown.
 */
function intastellar_consent_log_organisation_id()
{
    return function_exists('intastellar_account_organisation_id') ? (int) intastellar_account_organisation_id() : 0;
}

/**
 * Start of a response as one line of plain text, for error details.
 */
function intastellar_consent_log_excerpt($raw)
{
    $text = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $raw)));
    if ($text === '') {
        return __('(empty response)', 'intastellar-gdpr-cookie-banner');
    }
    return function_exists('mb_substr') ? mb_substr($text, 0, 240) : substr($text, 0, 240);
}

/** Consent categories in the API, with their labels. */
function intastellar_consent_log_categories()
{
    return array(
        'necessary'  => __('Necessary', 'intastellar-gdpr-cookie-banner'),
        'functional' => __('Functional', 'intastellar-gdpr-cookie-banner'),
        'analytics'  => __('Analytics', 'intastellar-gdpr-cookie-banner'),
        'marketing'  => __('Marketing', 'intastellar-gdpr-cookie-banner'),
    );
}

/**
 * One row of the API response, with the visitor's overall decision worked out from the choices.
 */
function intastellar_consent_log_record($row)
{
    $text = function ($key) use ($row) {
        return isset($row[$key]) && is_scalar($row[$key]) ? sanitize_text_field((string) $row[$key]) : '';
    };

    $choices = array();
    foreach (array_keys(intastellar_consent_log_categories()) as $category) {
        $state = isset($row['choices'][$category]) && is_string($row['choices'][$category]) ? $row['choices'][$category] : 'missing';
        $choices[$category] = in_array($state, array('accepted', 'declined'), true) ? $state : 'missing';
    }

    // Necessary is always accepted, so the decision depends on the optional categories.
    $optional = array_diff(array_intersect_key($choices, array_flip(array('functional', 'analytics', 'marketing'))), array('missing'));
    $decision = '';
    if ($optional) {
        $states   = array_unique($optional);
        $decision = count($states) > 1 ? 'custom' : ($states[array_key_first($states)] === 'accepted' ? 'accept' : 'decline');
    }

    $time = $text('timestamp');
    return array(
        'time'       => $time !== '' ? (strtotime($time) ?: null) : null,
        'visitor'    => $text('visitor'),
        'choices'    => $choices,
        'decision'   => $decision,
        'method'     => $text('method'),
        'regulation' => $text('regulation'),
        'country'    => $text('country'),
        'region'     => $text('region'),
        'language'   => $text('language'),
        'page'       => $text('page'),
        'version'    => $text('bannerVersion'),
    );
}

/**
 * Label for a decision: accept, decline or custom.
 */
function intastellar_consent_log_decision_label($decision)
{
    $labels = array(
        'accept'  => __('Accepted all', 'intastellar-gdpr-cookie-banner'),
        'decline' => __('Declined all', 'intastellar-gdpr-cookie-banner'),
        'custom'  => __('Custom choice', 'intastellar-gdpr-cookie-banner'),
    );
    return isset($labels[$decision]) ? $labels[$decision] : '';
}

/**
 * Labels of the categories a visitor accepted.
 */
function intastellar_consent_log_accepted($record)
{
    $labels = intastellar_consent_log_categories();
    $accepted = array();
    foreach ($record['choices'] as $category => $state) {
        if ($state === 'accepted') {
            $accepted[] = $labels[$category];
        }
    }
    return $accepted;
}

/* --------------------------------------------------------------------------
   CSV export
   -------------------------------------------------------------------------- */

add_action('admin_post_intastellar_consent_log_export', 'intastellar_consent_log_export');

function intastellar_consent_log_export()
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change these settings.', 'intastellar-gdpr-cookie-banner'), 403);
    }
    check_admin_referer('intastellar_consent_log_export');

    $filters = intastellar_consent_log_filters($_POST);
    $first   = intastellar_consent_log_fetch($filters, 0, INTASTELLAR_CONSENT_LOG_EXPORT_BATCH);
    if (is_wp_error($first)) {
        $data = $first->get_error_data();
        wp_die(esc_html($first->get_error_message() . (is_array($data) && ! empty($data['detail']) ? ' (' . $data['detail'] . ')' : '')), '', array('back_link' => true));
    }

    $filename = sprintf('consent-log-%s-%s-%s.csv', sanitize_file_name(intastellar_consent_log_domain()), $filters['from'], $filters['to']);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM, so Excel reads UTF-8.
    // Explicit separator, enclosure and no escape character: RFC 4180, and no PHP 8.4 deprecation notice in the file.
    fputcsv($out, array('timestamp_utc', 'decision', 'necessary', 'functional', 'analytics', 'marketing', 'method', 'regulation', 'country', 'region', 'language', 'page', 'banner_version', 'visitor'), ',', '"', '');

    $page    = $first;
    $offset  = 0;
    $written = 0;
    while (! is_wp_error($page) && $page['records'] && $written < INTASTELLAR_CONSENT_LOG_EXPORT_MAX) {
        foreach ($page['records'] as $record) {
            fputcsv($out, array_map('intastellar_consent_log_csv_cell', array(
                $record['time'] ? gmdate('Y-m-d H:i:s', $record['time']) : '',
                $record['decision'],
                $record['choices']['necessary'],
                $record['choices']['functional'],
                $record['choices']['analytics'],
                $record['choices']['marketing'],
                $record['method'],
                $record['regulation'],
                $record['country'],
                $record['region'],
                $record['language'],
                $record['page'],
                $record['version'],
                $record['visitor'],
            )), ',', '"', '');
            $written++;
        }
        if (count($page['records']) < INTASTELLAR_CONSENT_LOG_EXPORT_BATCH) {
            break;
        }
        $offset += INTASTELLAR_CONSENT_LOG_EXPORT_BATCH;
        $page = intastellar_consent_log_fetch($filters, $offset, INTASTELLAR_CONSENT_LOG_EXPORT_BATCH);
    }
    fclose($out);
    exit;
}

/**
 * Stop spreadsheet apps from running cell content as a formula.
 */
function intastellar_consent_log_csv_cell($value)
{
    $value = (string) $value;
    return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
}

/* --------------------------------------------------------------------------
   Admin page
   -------------------------------------------------------------------------- */

function intastellarConsentLogPage()
{
    intastellar_admin_page_open(
        __('Consent log', 'intastellar-gdpr-cookie-banner'),
        __('Every consent decision on this site, as recorded by Intastellar. Use it as proof of consent.', 'intastellar-gdpr-cookie-banner')
    );

    // Render into a buffer, so a failure shows as a notice instead of a half-drawn or blank page.
    ob_start();
    try {
        intastellar_consent_log_render();
        ob_end_flush();
    } catch (\Throwable $e) {
        ob_end_clean();
        printf(
            '<div class="notice notice-error"><p>%1$s <code>%2$s</code></p></div>',
            esc_html__('The consent log could not be shown.', 'intastellar-gdpr-cookie-banner'),
            esc_html(get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')')
        );
    }

    intastellar_admin_page_close();
}

/**
 * Body of the Consent log page.
 */
function intastellar_consent_log_render()
{
    if (! function_exists('intastellar_account_sign_in_token') || intastellar_account_sign_in_token() === '') {
        ?>
        <section class="intastellar-panel intastellar-empty-state">
            <h2 class="intastellar-panel__title"><?php esc_html_e('Sign in to see your consent log', 'intastellar-gdpr-cookie-banner'); ?></h2>
            <p class="intastellar-panel__description"><?php esc_html_e('The consent log is stored by Intastellar. Sign in with your Intastellar account to view and export it here.', 'intastellar-gdpr-cookie-banner'); ?></p>
            <p><a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php esc_html_e('Go to Account', 'intastellar-gdpr-cookie-banner'); ?></a></p>
        </section>
        <?php
        return;
    }

    $domain = intastellar_consent_log_domain();
    if (intastellar_consent_log_is_local_domain($domain)) {
        ?>
        <section class="intastellar-panel intastellar-empty-state">
            <h2 class="intastellar-panel__title"><?php esc_html_e('This site runs on a local address', 'intastellar-gdpr-cookie-banner'); ?></h2>
            <p class="intastellar-panel__description">
                <?php
                printf(
                    /* translators: %s: local domain such as localhost or 127.0.0.1 */
                    esc_html__('Intastellar records consent decisions for the domain your banner runs on, and has none for %s. Enter your live domain as Main domain in Banner Settings to see its consent log here.', 'intastellar-gdpr-cookie-banner'),
                    '<code>' . esc_html($domain) . '</code>'
                );
                ?>
            </p>
            <p><a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/settings')); ?>"><?php esc_html_e('Open Banner Settings', 'intastellar-gdpr-cookie-banner'); ?></a></p>
        </section>
        <?php
        return;
    }

    // The plan is known to be Free: show the upgrade hint without asking the consent-log API.
    $plan = function_exists('intastellar_account_plan') ? intastellar_account_plan() : null;
    if (function_exists('intastellar_plan_lacks_consent_log') && intastellar_plan_lacks_consent_log($plan)) {
        intastellar_consent_log_render_upgrade(new WP_Error('plan_required', '', array(
            'detail'        => '',
            'plan'          => 'free',
            'required_plan' => 'personal',
            'upgrade_url'   => INTASTELLAR_PRICING_URL,
        )));
        return;
    }

    $filters = intastellar_consent_log_filters($_GET);
    $result  = intastellar_consent_log_fetch($filters, ($filters['page'] - 1) * INTASTELLAR_CONSENT_LOG_PAGE_SIZE, INTASTELLAR_CONSENT_LOG_PAGE_SIZE);
    $base    = admin_url('admin.php');
    ?>
    <form method="get" action="<?php echo esc_url($base); ?>" class="intastellar-panel intastellar-log-filters">
        <input type="hidden" name="page" value="intastellar-gdpr-cookie-banner/consent-log">
        <input type="hidden" name="filtered" value="1">
        <div class="intastellar-field">
            <label class="intastellar-field__label" for="intastellar_log_from"><?php esc_html_e('From', 'intastellar-gdpr-cookie-banner'); ?></label>
            <input class="intastellar-input" type="date" id="intastellar_log_from" name="from" value="<?php echo esc_attr($filters['from']); ?>">
        </div>
        <div class="intastellar-field">
            <label class="intastellar-field__label" for="intastellar_log_to"><?php esc_html_e('To', 'intastellar-gdpr-cookie-banner'); ?></label>
            <input class="intastellar-input" type="date" id="intastellar_log_to" name="to" value="<?php echo esc_attr($filters['to']); ?>">
        </div>
        <label class="intastellar-check">
            <input type="checkbox" name="exclude_bots" value="1" <?php checked($filters['exclude_bots']); ?>>
            <span><?php esc_html_e('Exclude bots', 'intastellar-gdpr-cookie-banner'); ?></span>
        </label>
        <button type="submit" class="intastellar-button"><?php esc_html_e('Apply', 'intastellar-gdpr-cookie-banner'); ?></button>
    </form>
    <?php

    if (is_wp_error($result) && $result->get_error_code() === 'plan_required') {
        intastellar_consent_log_render_upgrade($result);
        return;
    }
    if (is_wp_error($result) && $result->get_error_code() === 'wrong_organisation') {
        intastellar_consent_log_render_wrong_organisation($domain, $result);
        return;
    }
    if (is_wp_error($result) && $result->get_error_code() === 'forbidden') {
        intastellar_consent_log_render_no_access($domain, $result);
        return;
    }
    if (is_wp_error($result)) {
        $data = $result->get_error_data();
        printf(
            '<div class="notice notice-error"><p>%1$s%2$s</p></div>',
            esc_html($result->get_error_message()),
            is_array($data) && ! empty($data['detail']) ? ' <code>' . esc_html($data['detail']) . '</code>' : ''
        );
        return;
    }

    $records  = $result['records'];
    $total    = $result['total'];
    $pages    = max(1, (int) ceil($total / INTASTELLAR_CONSENT_LOG_PAGE_SIZE));
    $page_url = function ($page) use ($base, $filters) {
        return add_query_arg(array(
            'page'         => 'intastellar-gdpr-cookie-banner/consent-log',
            'filtered'     => 1,
            'from'         => $filters['from'],
            'to'           => $filters['to'],
            'exclude_bots' => $filters['exclude_bots'] ? 1 : null,
            'paged'        => $page,
        ), $base);
    };
    ?>
    <section class="intastellar-panel">
        <header class="intastellar-panel__header intastellar-panel__header--row">
            <div>
                <h2 class="intastellar-panel__title"><?php esc_html_e('Decisions', 'intastellar-gdpr-cookie-banner'); ?> <span class="intastellar-badge"><?php echo esc_html($domain); ?></span></h2>
                <p class="intastellar-panel__description">
                    <?php
                    printf(
                        /* translators: 1: number of consent decisions, 2: start date, 3: end date */
                        esc_html__('%1$s decisions from %2$s to %3$s.', 'intastellar-gdpr-cookie-banner'),
                        esc_html(number_format_i18n($total)),
                        esc_html(wp_date(get_option('date_format'), strtotime($filters['from']))),
                        esc_html(wp_date(get_option('date_format'), strtotime($filters['to'])))
                    );
                    ?>
                </p>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="intastellar_consent_log_export">
                <input type="hidden" name="filtered" value="1">
                <input type="hidden" name="from" value="<?php echo esc_attr($filters['from']); ?>">
                <input type="hidden" name="to" value="<?php echo esc_attr($filters['to']); ?>">
                <?php if ($filters['exclude_bots']) : ?><input type="hidden" name="exclude_bots" value="1"><?php endif; ?>
                <?php wp_nonce_field('intastellar_consent_log_export'); ?>
                <button type="submit" class="intastellar-button" <?php disabled(! $records); ?>><?php esc_html_e('Export CSV', 'intastellar-gdpr-cookie-banner'); ?></button>
            </form>
        </header>

        <?php if (! $records) : ?>
            <p class="intastellar-empty"><?php esc_html_e('No consent decisions in this period.', 'intastellar-gdpr-cookie-banner'); ?></p>
        <?php else : ?>
            <div class="intastellar-table-wrap">
                <table class="intastellar-table intastellar-log">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Date', 'intastellar-gdpr-cookie-banner'); ?></th>
                            <th scope="col"><?php esc_html_e('Decision', 'intastellar-gdpr-cookie-banner'); ?></th>
                            <th scope="col"><?php esc_html_e('Accepted categories', 'intastellar-gdpr-cookie-banner'); ?></th>
                            <th scope="col"><?php esc_html_e('Regulation', 'intastellar-gdpr-cookie-banner'); ?></th>
                            <th scope="col"><?php esc_html_e('Country', 'intastellar-gdpr-cookie-banner'); ?></th>
                            <th scope="col"><?php esc_html_e('Visitor ID', 'intastellar-gdpr-cookie-banner'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($records as $record) : ?>
                            <tr>
                                <td class="intastellar-log__date"><?php echo $record['time'] ? esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $record['time'])) : '—'; ?></td>
                                <td>
                                    <?php if ($record['decision'] !== '') : ?>
                                        <span class="intastellar-decision intastellar-decision--<?php echo esc_attr($record['decision']); ?>"><?php echo esc_html(intastellar_consent_log_decision_label($record['decision'])); ?></span>
                                    <?php else : ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html(implode(', ', intastellar_consent_log_accepted($record)) ?: '—'); ?></td>
                                <td><?php echo $record['regulation'] !== '' ? esc_html(strtoupper($record['regulation'])) : '—'; ?></td>
                                <td><?php echo $record['country'] !== '' ? esc_html($record['country'] . ($record['region'] !== '' ? ' · ' . $record['region'] : '')) : '—'; ?></td>
                                <td><code class="intastellar-log__id"><?php echo $record['visitor'] !== '' ? esc_html($record['visitor']) : '—'; ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pages > 1) : ?>
                <nav class="intastellar-pagination" aria-label="<?php esc_attr_e('Consent log pages', 'intastellar-gdpr-cookie-banner'); ?>">
                    <?php if ($filters['page'] > 1) : ?>
                        <a class="intastellar-button" href="<?php echo esc_url($page_url($filters['page'] - 1)); ?>">&larr; <?php esc_html_e('Newer', 'intastellar-gdpr-cookie-banner'); ?></a>
                    <?php endif; ?>
                    <span class="intastellar-pagination__info">
                        <?php
                        /* translators: 1: current page number, 2: total number of pages */
                        printf(esc_html__('Page %1$s of %2$s', 'intastellar-gdpr-cookie-banner'), esc_html(number_format_i18n($filters['page'])), esc_html(number_format_i18n($pages)));
                        ?>
                    </span>
                    <?php if ($filters['page'] < $pages) : ?>
                        <a class="intastellar-button" href="<?php echo esc_url($page_url($filters['page'] + 1)); ?>"><?php esc_html_e('Older', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
        <?php intastellar_consent_log_render_raw($result); ?>
    </section>
    <?php
}

/**
 * Display name of an Intastellar plan ID ("agency_pro" -> "Agency Pro"). Plan names are product
 * names and are not translated.
 */
function intastellar_plan_label($plan)
{
    return ucwords(str_replace(array('_', '-'), ' ', (string) $plan));
}

/**
 * The organisation's plan does not include the consent log (HTTP 402 from the API).
 */
function intastellar_consent_log_render_upgrade($error)
{
    $data     = $error->get_error_data();
    $plan     = is_array($data) ? $data['plan'] : '';
    $required = is_array($data) && $data['required_plan'] !== '' ? $data['required_plan'] : 'personal';
    $upgrade  = add_query_arg(array('utm_source' => 'wordpress_plugin', 'utm_medium' => 'consent_log'), is_array($data) ? $data['upgrade_url'] : INTASTELLAR_PRICING_URL);
    ?>
    <section class="intastellar-panel intastellar-upgrade">
        <h2 class="intastellar-panel__title"><?php esc_html_e('Upgrade to see your consent log', 'intastellar-gdpr-cookie-banner'); ?></h2>
        <p class="intastellar-panel__description">
            <?php
            if ($plan !== '' && $plan !== $required) {
                printf(
                    /* translators: 1: current plan name, e.g. Free; 2: plan name that includes the consent log, e.g. Personal */
                    esc_html__('Your organisation is on the %1$s plan. The consent log, with proof of consent and CSV export, is included from the %2$s plan.', 'intastellar-gdpr-cookie-banner'),
                    '<strong>' . esc_html(intastellar_plan_label($plan)) . '</strong>',
                    '<strong>' . esc_html(intastellar_plan_label($required)) . '</strong>'
                );
            } else {
                printf(
                    /* translators: %s: plan name that includes the consent log, e.g. Personal */
                    esc_html__('The consent log, with proof of consent and CSV export, is included from the %s plan.', 'intastellar-gdpr-cookie-banner'),
                    '<strong>' . esc_html(intastellar_plan_label($required)) . '</strong>'
                );
            }
            ?>
        </p>
        <p class="intastellar-field__hint"><?php esc_html_e('Your cookie banner keeps working on every plan, including Free.', 'intastellar-gdpr-cookie-banner'); ?></p>
        <p class="intastellar-no-access__actions">
            <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url($upgrade); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Upgrade', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</a>
        </p>
        <?php if (is_array($data) && ! empty($data['detail'])) : ?>
            <p class="intastellar-field__hint intastellar-upgrade__detail"><code><?php echo esc_html($data['detail']); ?></code></p>
        <?php endif; ?>
    </section>
    <?php
}

/**
 * The domain belongs to a different organisation than the one selected on the Account tab.
 */
function intastellar_consent_log_render_wrong_organisation($domain, $error)
{
    $organisations = function_exists('intastellar_account_organisations') ? intastellar_account_organisations() : array();
    $organisations = is_wp_error($organisations) ? array() : $organisations;
    $selected_id   = intastellar_consent_log_organisation_id();
    $selected      = '';
    foreach ($organisations as $organisation) {
        if ($organisation['id'] === $selected_id) {
            $selected = $organisation['name'] !== '' ? $organisation['name'] : '#' . $organisation['id'];
        }
    }
    $data = $error->get_error_data();
    ?>
    <section class="intastellar-panel intastellar-no-access">
        <h2 class="intastellar-panel__title"><?php esc_html_e('This domain is not in the selected organisation', 'intastellar-gdpr-cookie-banner'); ?></h2>
        <p class="intastellar-panel__description">
            <?php
            printf(
                /* translators: 1: domain, 2: organisation name */
                esc_html__('%1$s does not belong to %2$s, the organisation selected on the Account tab, so its consent log is not shown.', 'intastellar-gdpr-cookie-banner'),
                '<strong>' . esc_html($domain) . '</strong>',
                '<strong>' . esc_html($selected !== '' ? $selected : __('your organisation', 'intastellar-gdpr-cookie-banner')) . '</strong>'
            );
            ?>
        </p>
        <ol class="intastellar-no-access__steps">
            <?php if (count($organisations) > 1) : ?>
                <li><?php esc_html_e('Select the organisation that owns this domain on the Account tab.', 'intastellar-gdpr-cookie-banner'); ?></li>
            <?php endif; ?>
            <li><?php esc_html_e('Add the domain to the selected organisation in Intastellar Consents.', 'intastellar-gdpr-cookie-banner'); ?></li>
            <li><?php esc_html_e('If the domain is wrong, change the Main domain in Banner Settings.', 'intastellar-gdpr-cookie-banner'); ?></li>
        </ol>
        <p class="intastellar-no-access__actions">
            <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php esc_html_e('Choose organisation', 'intastellar-gdpr-cookie-banner'); ?></a>
            <a class="intastellar-button" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/settings')); ?>"><?php esc_html_e('Open Banner Settings', 'intastellar-gdpr-cookie-banner'); ?></a>
        </p>
        <?php if (is_array($data) && ! empty($data['detail'])) : ?>
            <p class="intastellar-field__hint"><code><?php echo esc_html($data['detail']); ?></code></p>
        <?php endif; ?>
    </section>
    <?php
}

/**
 * The signed-in account is not a member of the organisation that owns the domain (HTTP 403):
 * explain what to do instead of only saying "no access".
 */
function intastellar_consent_log_render_no_access($domain, $error)
{
    $account = intastellar_account_get();
    $email   = $account && ! empty($account['account']['email']) ? $account['account']['email'] : '';
    $data    = $error->get_error_data();
    ?>
    <section class="intastellar-panel intastellar-no-access">
        <h2 class="intastellar-panel__title"><?php esc_html_e('You don’t have access to this consent log', 'intastellar-gdpr-cookie-banner'); ?></h2>
        <p class="intastellar-panel__description">
            <?php
            if ($email !== '') {
                printf(
                    /* translators: 1: domain, 2: email address of the signed-in Intastellar account */
                    esc_html__('The consent log for %1$s belongs to an organisation in Intastellar Consents that %2$s is not a member of.', 'intastellar-gdpr-cookie-banner'),
                    '<strong>' . esc_html($domain) . '</strong>',
                    '<strong>' . esc_html($email) . '</strong>'
                );
            } else {
                printf(
                    /* translators: %s: domain */
                    esc_html__('The consent log for %s belongs to an organisation in Intastellar Consents that your account is not a member of.', 'intastellar-gdpr-cookie-banner'),
                    '<strong>' . esc_html($domain) . '</strong>'
                );
            }
            ?>
        </p>
        <ol class="intastellar-no-access__steps">
            <li><?php esc_html_e('Ask an owner or admin of that organisation to add your Intastellar account as a member. Then reload this page.', 'intastellar-gdpr-cookie-banner'); ?></li>
            <li><?php esc_html_e('Or sign out and sign in with an Intastellar account that is already a member.', 'intastellar-gdpr-cookie-banner'); ?></li>
            <li><?php esc_html_e('If the domain is wrong, change the Main domain in Banner Settings.', 'intastellar-gdpr-cookie-banner'); ?></li>
        </ol>
        <p class="intastellar-no-access__actions">
            <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php esc_html_e('Switch account', 'intastellar-gdpr-cookie-banner'); ?></a>
            <a class="intastellar-button" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/settings')); ?>"><?php esc_html_e('Open Banner Settings', 'intastellar-gdpr-cookie-banner'); ?></a>
        </p>
        <?php if (is_array($data) && ! empty($data['detail'])) : ?>
            <p class="intastellar-field__hint"><code><?php echo esc_html($data['detail']); ?></code></p>
        <?php endif; ?>
    </section>
    <?php
}

/**
 * The raw API response, for troubleshooting. Shown when the response is not in the expected
 * format, or when WP_DEBUG is on.
 */
function intastellar_consent_log_render_raw($result)
{
    $unreadable = ! $result['readable'];
    if (! $unreadable && ! (defined('WP_DEBUG') && WP_DEBUG)) {
        return;
    }
    $raw    = $result['raw'];
    $pretty = json_decode($raw, true);
    $text   = $pretty !== null ? wp_json_encode($pretty, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ($raw !== '' ? $raw : __('(empty response)', 'intastellar-gdpr-cookie-banner'));
    ?>
    <details class="intastellar-log__raw" <?php echo $unreadable ? 'open' : ''; ?>>
        <summary><?php esc_html_e('API response (for troubleshooting)', 'intastellar-gdpr-cookie-banner'); ?></summary>
        <pre><?php echo esc_html(substr((string) $text, 0, 4000)); ?></pre>
    </details>
    <?php
}
