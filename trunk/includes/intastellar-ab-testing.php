<?php
if (! defined('ABSPATH')) exit;

/**
 * A/B testing for the consent banner.
 *
 * The Intastellar runtime (uc-core.js / cb.js) has a built-in experiment engine: when
 * window.INTA.experiment = { id, variants: { A: { weight, settings }, B: {...} } } is set,
 * it assigns each visitor session a variant by weight, applies that variant's settings on
 * top of window.INTA.settings and exposes the result as window.INTA.experimentVariant.
 *
 * Variant A is the control (the regular Banner Settings). Variant B overrides the template,
 * placement and notice text. Results are anonymous per-session counters stored in wp_options:
 * no cookies, IDs or personal data are collected.
 */

if (! defined('INTASTELLAR_AB_OPTION')) {
    define('INTASTELLAR_AB_OPTION', 'intastellarABTest');
}

/** Counted events: one "view" per session the banner is shown, then the visitor's decision. */
function intastellar_ab_metrics()
{
    return array('view', 'accept_all', 'decline_all', 'save_settings');
}

/** Variant B settings the admin can change (map to window.INTA.settings keys). */
function intastellar_ab_variant_keys()
{
    return array('design', 'arrange', 'text');
}

/**
 * Stored experiment configuration merged with defaults.
 */
function intastellar_ab_get_config()
{
    $config = get_option(INTASTELLAR_AB_OPTION, array());
    $config = is_array($config) ? $config : array();

    return wp_parse_args($config, array(
        'enabled'    => false,
        'id'         => '',
        'split'      => 50,
        'started_at' => 0,
        'variant_b'  => array(
            'design'  => 'nova',
            'arrange' => get_option('intastellarSetCookiePosition') ?: 'ltr',
            'text'    => get_option('intastellarDisplayCookieNoticeText') === 'true',
        ),
    ));
}

/**
 * Control (variant A) settings, read from the regular banner options.
 */
function intastellar_ab_control_settings()
{
    return array(
        'design'  => intastellar_sanitize_banner_style(get_option('intastellarBannerStyle', 'overlay')),
        'arrange' => get_option('intastellarSetCookiePosition') ?: 'ltr',
        'text'    => get_option('intastellarDisplayCookieNoticeText') === 'true',
    );
}

/**
 * Whether the organisation's cached plan is known not to include A/B testing. The Intastellar
 * runtime enforces the plan; this only stops the plugin from sending an experiment it would refuse.
 */
function intastellar_ab_blocked_by_plan()
{
    return function_exists('intastellar_cached_plan') && intastellar_plan_lacks_ab_testing(intastellar_cached_plan());
}

/**
 * Whether an experiment is currently running.
 */
function intastellar_ab_is_running()
{
    $config = intastellar_ab_get_config();
    return ! empty($config['enabled']) && $config['id'] !== '';
}

/**
 * Experiment object for window.INTA.experiment, or null when no test is running.
 */
function intastellar_ab_frontend_experiment()
{
    if (! intastellar_ab_is_running() || intastellar_ab_blocked_by_plan()) {
        return null;
    }
    $config = intastellar_ab_get_config();
    $split  = (int) $config['split'];

    return array(
        'id'       => $config['id'],
        'variants' => array(
            // Variant A uses the page's own settings, so it needs no overrides.
            'A' => array('weight' => 100 - $split, 'settings' => new stdClass()),
            'B' => array('weight' => $split, 'settings' => $config['variant_b']),
        ),
    );
}

/* --------------------------------------------------------------------------
   Result counters
   -------------------------------------------------------------------------- */

function intastellar_ab_counter_name($experiment_id, $variant, $metric)
{
    return 'intastellar_ab_' . $experiment_id . '_' . $variant . '_' . $metric;
}

/**
 * Atomically increment one counter (safe under concurrent requests).
 */
function intastellar_ab_increment($experiment_id, $variant, $metric)
{
    global $wpdb;
    $name = intastellar_ab_counter_name($experiment_id, $variant, $metric);
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
         ON DUPLICATE KEY UPDATE option_value = option_value + 1",
        $name
    ));
    wp_cache_delete($name, 'options');
}

/**
 * Counters for both variants: [ 'A' => [ metric => int ], 'B' => [...] ].
 */
function intastellar_ab_get_results($experiment_id)
{
    $results = array();
    foreach (array('A', 'B') as $variant) {
        foreach (intastellar_ab_metrics() as $metric) {
            $name = intastellar_ab_counter_name($experiment_id, $variant, $metric);
            wp_cache_delete($name, 'options');
            $results[$variant][$metric] = $experiment_id === '' ? 0 : (int) get_option($name, 0);
        }
    }
    return $results;
}

/**
 * Remove all stored counters (every experiment).
 */
function intastellar_ab_delete_results()
{
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('intastellar_ab_') . '%'
    ));
}

/**
 * Two-sided confidence that the accept rates of A and B differ (two-proportion z-test).
 *
 * @return float|null Confidence between 0 and 1, or null without enough data.
 */
function intastellar_ab_confidence($views_a, $accepts_a, $views_b, $accepts_b)
{
    if ($views_a < 1 || $views_b < 1) {
        return null;
    }
    $pooled = ($accepts_a + $accepts_b) / ($views_a + $views_b);
    $se = sqrt($pooled * (1 - $pooled) * (1 / $views_a + 1 / $views_b));
    if ($se <= 0) {
        return null;
    }
    $z = abs(($accepts_b / $views_b) - ($accepts_a / $views_a)) / $se;

    // Normal CDF via the Abramowitz–Stegun erf approximation (max error 1.5e-7).
    $x = $z / sqrt(2);
    $t = 1 / (1 + 0.3275911 * $x);
    $erf = 1 - ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

    return $erf;
}

/* --------------------------------------------------------------------------
   Front-end: experiment config + tracker
   -------------------------------------------------------------------------- */

add_action('wp_enqueue_scripts', 'intastellar_ab_enqueue_tracker');

function intastellar_ab_enqueue_tracker()
{
    if (! intastellar_ab_is_running() || intastellar_ab_blocked_by_plan()) {
        return;
    }
    $config = intastellar_ab_get_config();
    wp_enqueue_script('intastellar-ab-tracker', plugin_dir_url(__FILE__) . 'intastellar-ab-tracker.js', array(), intastellar_plugin_version(), true);
    wp_localize_script('intastellar-ab-tracker', 'intastellarABTracker', array(
        'endpoint'     => esc_url_raw(rest_url('intastellar-consents/v1/ab-event')),
        'experimentId' => $config['id'],
    ));
}

add_action('rest_api_init', function () {
    register_rest_route('intastellar-consents/v1', '/ab-event', array(
        'methods'             => 'POST',
        // Public on purpose: visitors are not logged in. Payload is validated against the running test.
        'permission_callback' => '__return_true',
        'callback'            => 'intastellar_ab_rest_record_event',
        'args'                => array(
            'experiment' => array('type' => 'string', 'required' => true),
            'variant'    => array('type' => 'string', 'required' => true, 'enum' => array('A', 'B')),
            'event'      => array('type' => 'string', 'required' => true, 'enum' => intastellar_ab_metrics()),
        ),
    ));
});

function intastellar_ab_rest_record_event(WP_REST_Request $request)
{
    $config = intastellar_ab_get_config();
    if (! intastellar_ab_is_running() || $request['experiment'] !== $config['id']) {
        return new WP_REST_Response(array('recorded' => false), 202);
    }
    intastellar_ab_increment($config['id'], $request['variant'], $request['event']);
    return new WP_REST_Response(array('recorded' => true), 202);
}

/* --------------------------------------------------------------------------
   Admin: save / reset / apply winner
   -------------------------------------------------------------------------- */

add_action('admin_post_intastellar_ab_save', 'intastellar_ab_handle_admin_post');

function intastellar_ab_handle_admin_post()
{
    if (! current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change these settings.', 'intastellar-gdpr-cookie-banner'), 403);
    }
    check_admin_referer('intastellar_ab_save');

    $config = intastellar_ab_get_config();
    $action = isset($_POST['intastellar_ab_action']) ? sanitize_key(wp_unslash($_POST['intastellar_ab_action'])) : 'save';
    $notice = 'saved';

    if ($action === 'save' || $action === 'start') {
        $variant_b = array(
            'design'  => intastellar_sanitize_banner_style(isset($_POST['intastellar_ab_design']) ? wp_unslash($_POST['intastellar_ab_design']) : ''),
            'arrange' => (isset($_POST['intastellar_ab_arrange']) && $_POST['intastellar_ab_arrange'] === 'rtl') ? 'rtl' : 'ltr',
            'text'    => isset($_POST['intastellar_ab_text']) && $_POST['intastellar_ab_text'] === 'true',
        );
        $split = isset($_POST['intastellar_ab_split']) ? (int) $_POST['intastellar_ab_split'] : 50;

        // Changing variant B mid-test would mix results from two designs: start a fresh test.
        $restart = $action === 'start' || $config['id'] === '' || $variant_b !== $config['variant_b'];

        $config['variant_b'] = $variant_b;
        $config['split']     = min(90, max(10, $split));
        if ($action === 'start') {
            $config['enabled'] = true;
        }
        if ($restart && $config['enabled']) {
            intastellar_ab_delete_results();
            $config['id']         = 'wp' . gmdate('ymdHis');
            $config['started_at'] = time();
            $notice = 'started';
        }
    } elseif ($action === 'stop') {
        $config['enabled'] = false;
        $notice = 'stopped';
    } elseif ($action === 'reset') {
        intastellar_ab_delete_results();
        $config['id']         = $config['enabled'] ? 'wp' . gmdate('ymdHis') : '';
        $config['started_at'] = $config['enabled'] ? time() : 0;
        $notice = 'reset';
    } elseif ($action === 'apply_b') {
        update_option('intastellarBannerStyle', $config['variant_b']['design']);
        update_option('intastellarSetCookiePosition', $config['variant_b']['arrange']);
        update_option('intastellarDisplayCookieNoticeText', $config['variant_b']['text'] ? 'true' : 'false');
        $config['enabled'] = false;
        $notice = 'applied';
    }

    update_option(INTASTELLAR_AB_OPTION, $config, false);
    wp_safe_redirect(add_query_arg('intastellar_ab', $notice, admin_url('admin.php?page=intastellar-gdpr-cookie-banner/ab-testing')));
    exit;
}

/**
 * Sign-in or upgrade panel when A/B testing is not available for the site's plan.
 *
 * @return bool Whether a panel was shown (the rest of the page is then skipped).
 */
function intastellar_ab_render_plan_gate()
{
    if (! function_exists('intastellar_account_sign_in_token')) {
        return false;
    }
    $required = 'Starter'; // Plan names are product names and are not translated.
    $signed_in = intastellar_account_sign_in_token() !== '';
    $plan = $signed_in && function_exists('intastellar_account_plan') ? intastellar_account_plan() : null;
    if ($signed_in && ! intastellar_plan_lacks_ab_testing($plan)) {
        return false;
    }
    $upgrade = add_query_arg(array('utm_source' => 'wordpress_plugin', 'utm_medium' => 'ab_testing'), defined('INTASTELLAR_PRICING_URL') ? INTASTELLAR_PRICING_URL : 'https://intastellar.eu/pricing');
    ?>
    <section class="intastellar-panel intastellar-upgrade">
        <h2 class="intastellar-panel__title">
            <?php
            /* translators: %s: plan name, e.g. Starter */
            printf(esc_html__('A/B testing is included from the %s plan', 'intastellar-gdpr-cookie-banner'), esc_html($required));
            ?>
        </h2>
        <p class="intastellar-panel__description">
            <?php
            if (! $signed_in) {
                esc_html_e('Sign in with your Intastellar account to check your plan and run A/B tests on your banner.', 'intastellar-gdpr-cookie-banner');
            } else {
                printf(
                    /* translators: 1: current plan name, e.g. Free; 2: plan name that includes A/B testing, e.g. Starter */
                    esc_html__('Your organisation is on the %1$s plan. Upgrade to %2$s or higher to test banner variants against each other and see which one gets more consent.', 'intastellar-gdpr-cookie-banner'),
                    '<strong>' . esc_html(intastellar_plan_display_name($plan)) . '</strong>',
                    '<strong>' . esc_html($required) . '</strong>'
                );
            }
            ?>
        </p>
        <p class="intastellar-field__hint"><?php esc_html_e('Your cookie banner keeps working on every plan, including Free.', 'intastellar-gdpr-cookie-banner'); ?></p>
        <p class="intastellar-no-access__actions">
            <?php if (! $signed_in) : ?>
                <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php esc_html_e('Go to Account', 'intastellar-gdpr-cookie-banner'); ?></a>
            <?php else : ?>
                <a class="intastellar-button intastellar-button--primary" href="<?php echo esc_url($upgrade); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Upgrade', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</a>
            <?php endif; ?>
        </p>
    </section>
    <?php
    return true;
}

/**
 * Human-readable summary of a variant's settings.
 */
function intastellar_ab_describe_variant($settings)
{
    $templates = intastellar_banner_templates();
    $design = isset($templates[$settings['design']]) ? $templates[$settings['design']]['label'] : $settings['design'];
    $parts = array(
        $design,
        $settings['arrange'] === 'rtl' ? __('Right', 'intastellar-gdpr-cookie-banner') : __('Left', 'intastellar-gdpr-cookie-banner'),
        $settings['text'] ? __('Notice text shown', 'intastellar-gdpr-cookie-banner') : __('Notice text hidden', 'intastellar-gdpr-cookie-banner'),
    );
    return implode(' · ', $parts);
}

function intastellarABTesting()
{
    $config  = intastellar_ab_get_config();
    $running = intastellar_ab_is_running();
    $control = intastellar_ab_control_settings();
    $results = intastellar_ab_get_results($config['id']);
    $b       = $config['variant_b'];

    $rate = function ($variant) use ($results) {
        $views = $results[$variant]['view'];
        return $views > 0 ? $results[$variant]['accept_all'] / $views : null;
    };
    $rate_a = $rate('A');
    $rate_b = $rate('B');
    $min_views  = 100;
    $has_enough = $results['A']['view'] >= $min_views && $results['B']['view'] >= $min_views;
    $confidence = intastellar_ab_confidence($results['A']['view'], $results['A']['accept_all'], $results['B']['view'], $results['B']['accept_all']);

    $notices = array(
        'started' => __('A/B test started. New visitors are now split between both variants.', 'intastellar-gdpr-cookie-banner'),
        'saved'   => __('A/B test settings saved.', 'intastellar-gdpr-cookie-banner'),
        'stopped' => __('A/B test stopped. All visitors see variant A again.', 'intastellar-gdpr-cookie-banner'),
        'reset'   => __('Results reset.', 'intastellar-gdpr-cookie-banner'),
        'applied' => __('Variant B is now your banner for all visitors. The test has been stopped.', 'intastellar-gdpr-cookie-banner'),
    );
    $notice = isset($_GET['intastellar_ab']) ? sanitize_key(wp_unslash($_GET['intastellar_ab'])) : '';

    intastellar_admin_page_open(
        __('A/B Testing', 'intastellar-gdpr-cookie-banner'),
        __('Test different banner variants to optimize consent rates and user experience.', 'intastellar-gdpr-cookie-banner')
    );

    // A/B testing is part of the Starter plan and up (enforced by the Intastellar runtime).
    if (intastellar_ab_render_plan_gate()) {
        intastellar_admin_page_close();
        return;
    }

    if (isset($notices[$notice])) {
        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($notices[$notice]));
    }
?>
    <section class="intastellar-panel">
        <header class="intastellar-panel__header intastellar-panel__header--row">
            <div>
                <h2 class="intastellar-panel__title"><?php esc_html_e('Results', 'intastellar-gdpr-cookie-banner'); ?></h2>
                <p class="intastellar-panel__description">
                    <?php
                    if ($running) {
                        printf(
                            /* translators: %s: date the test started */
                            esc_html__('Running since %s. Counts are per visitor session.', 'intastellar-gdpr-cookie-banner'),
                            esc_html(wp_date(get_option('date_format'), $config['started_at']))
                        );
                    } elseif ($config['id'] !== '') {
                        esc_html_e('The test is stopped. These are the results from the last run.', 'intastellar-gdpr-cookie-banner');
                    } else {
                        esc_html_e('No test has run yet. Set up variant B below and start the test.', 'intastellar-gdpr-cookie-banner');
                    }
                    ?>
                </p>
            </div>
            <span class="intastellar-status <?php echo $running ? 'is-running' : ''; ?>"><?php echo $running ? esc_html__('Running', 'intastellar-gdpr-cookie-banner') : esc_html__('Not running', 'intastellar-gdpr-cookie-banner'); ?></span>
        </header>

        <div class="intastellar-table-wrap">
            <table class="intastellar-table">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Variant', 'intastellar-gdpr-cookie-banner'); ?></th>
                        <th scope="col"><?php esc_html_e('Banner shown', 'intastellar-gdpr-cookie-banner'); ?></th>
                        <th scope="col"><?php esc_html_e('Accepted all', 'intastellar-gdpr-cookie-banner'); ?></th>
                        <th scope="col"><?php esc_html_e('Declined all', 'intastellar-gdpr-cookie-banner'); ?></th>
                        <th scope="col"><?php esc_html_e('Custom choice', 'intastellar-gdpr-cookie-banner'); ?></th>
                        <th scope="col"><?php esc_html_e('Accept rate', 'intastellar-gdpr-cookie-banner'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array('A' => $control, 'B' => $b) as $variant => $settings) : $variant_rate = $variant === 'A' ? $rate_a : $rate_b; ?>
                        <tr>
                            <th scope="row">
                                <span class="intastellar-table__variant">
                                    <span class="intastellar-variant intastellar-variant--<?php echo esc_attr(strtolower($variant)); ?>"><?php echo esc_html($variant); ?></span>
                                    <span class="intastellar-table__sub"><?php echo esc_html(intastellar_ab_describe_variant($settings)); ?></span>
                                </span>
                            </th>
                            <td><?php echo esc_html(number_format_i18n($results[$variant]['view'])); ?></td>
                            <td><?php echo esc_html(number_format_i18n($results[$variant]['accept_all'])); ?></td>
                            <td><?php echo esc_html(number_format_i18n($results[$variant]['decline_all'])); ?></td>
                            <td><?php echo esc_html(number_format_i18n($results[$variant]['save_settings'])); ?></td>
                            <td class="intastellar-table__strong"><?php echo $variant_rate === null ? '—' : esc_html(number_format_i18n($variant_rate * 100, 1) . '%'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <p class="intastellar-verdict">
            <?php
            if (! $has_enough) {
                printf(
                    /* translators: %d: minimum number of sessions per variant */
                    esc_html__('Collecting data. A verdict appears once each variant has been shown at least %d times.', 'intastellar-gdpr-cookie-banner'),
                    (int) $min_views
                );
            } elseif ($rate_a === $rate_b) {
                esc_html_e('Both variants perform the same so far.', 'intastellar-gdpr-cookie-banner');
            } else {
                $leader = $rate_b > $rate_a ? 'B' : 'A';
                printf(
                    /* translators: 1: leading variant (A or B), 2: difference in percentage points, 3: statistical confidence percentage */
                    esc_html__('Variant %1$s is ahead by %2$s percentage points (%3$s confidence).', 'intastellar-gdpr-cookie-banner'),
                    esc_html($leader),
                    esc_html(number_format_i18n(abs($rate_b - $rate_a) * 100, 1)),
                    esc_html(number_format_i18n(min(99, floor(($confidence ?: 0) * 100))) . '%')
                );
                if ($confidence !== null && $confidence < 0.95) {
                    echo ' ' . esc_html__('Keep the test running until confidence reaches 95% before deciding.', 'intastellar-gdpr-cookie-banner');
                }
            }
            ?>
        </p>
    </section>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="intastellar-form">
        <input type="hidden" name="action" value="intastellar_ab_save">
        <?php wp_nonce_field('intastellar_ab_save'); ?>

        <section class="intastellar-panel">
            <header class="intastellar-panel__header">
                <h2 class="intastellar-panel__title"><?php esc_html_e('Variants', 'intastellar-gdpr-cookie-banner'); ?></h2>
                <p class="intastellar-panel__description"><?php esc_html_e('Variant A is your current banner from Banner Settings. Variant B is what you test against it. Changing variant B restarts the test and resets the results.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </header>

            <div class="intastellar-variants">
                <div class="intastellar-variant-card">
                    <span class="intastellar-variant intastellar-variant--a">A</span>
                    <span class="intastellar-variant-card__title"><?php esc_html_e('Control', 'intastellar-gdpr-cookie-banner'); ?></span>
                    <p class="intastellar-field__hint"><?php echo esc_html(intastellar_ab_describe_variant($control)); ?></p>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/settings')); ?>"><?php esc_html_e('Edit in Banner Settings', 'intastellar-gdpr-cookie-banner'); ?> &rarr;</a>
                </div>

                <div class="intastellar-variant-card intastellar-variant-card--b">
                    <span class="intastellar-variant intastellar-variant--b">B</span>
                    <div class="intastellar-fields">
                        <div class="intastellar-field">
                            <label for="intastellar_ab_design" class="intastellar-field__label"><?php esc_html_e('Banner template', 'intastellar-gdpr-cookie-banner'); ?></label>
                            <select id="intastellar_ab_design" name="intastellar_ab_design" class="intastellar-input">
                                <?php foreach (intastellar_banner_templates() as $key => $template) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($b['design'], $key); ?>><?php echo esc_html($template['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="intastellar-field">
                            <label for="intastellar_ab_arrange" class="intastellar-field__label"><?php esc_html_e('Placement', 'intastellar-gdpr-cookie-banner'); ?></label>
                            <select id="intastellar_ab_arrange" name="intastellar_ab_arrange" class="intastellar-input">
                                <option value="ltr" <?php selected($b['arrange'], 'ltr'); ?>><?php esc_html_e('Left', 'intastellar-gdpr-cookie-banner'); ?></option>
                                <option value="rtl" <?php selected($b['arrange'], 'rtl'); ?>><?php esc_html_e('Right', 'intastellar-gdpr-cookie-banner'); ?></option>
                            </select>
                        </div>
                        <fieldset class="intastellar-field">
                            <legend class="intastellar-field__label"><?php esc_html_e('Display cookie notice text', 'intastellar-gdpr-cookie-banner'); ?></legend>
                            <div class="intastellar-segmented">
                                <label class="intastellar-segmented__option">
                                    <input type="radio" name="intastellar_ab_text" value="true" <?php checked($b['text']); ?>>
                                    <span><?php esc_html_e('Yes', 'intastellar-gdpr-cookie-banner'); ?></span>
                                </label>
                                <label class="intastellar-segmented__option">
                                    <input type="radio" name="intastellar_ab_text" value="false" <?php checked(! $b['text']); ?>>
                                    <span><?php esc_html_e('No', 'intastellar-gdpr-cookie-banner'); ?></span>
                                </label>
                            </div>
                        </fieldset>
                    </div>
                </div>
            </div>

            <div class="intastellar-field intastellar-field--inline">
                <label for="intastellar_ab_split" class="intastellar-field__label"><?php esc_html_e('Traffic split', 'intastellar-gdpr-cookie-banner'); ?></label>
                <div class="intastellar-split">
                    <span class="intastellar-split__label">A <output id="intastellarABSplitA"><?php echo esc_html(100 - (int) $config['split']); ?></output>%</span>
                    <input type="range" id="intastellar_ab_split" name="intastellar_ab_split" min="10" max="90" step="5" value="<?php echo esc_attr((int) $config['split']); ?>" class="intastellar-split__range">
                    <span class="intastellar-split__label">B <output id="intastellarABSplitB"><?php echo esc_html((int) $config['split']); ?></output>%</span>
                </div>
                <p class="intastellar-field__hint"><?php esc_html_e('Share of new visitor sessions that see each variant. Visitors keep their variant for the whole session.', 'intastellar-gdpr-cookie-banner'); ?></p>
            </div>
        </section>

        <div class="intastellar-savebar">
            <span class="intastellar-savebar__hint"><?php esc_html_e('Results are anonymous counts per session. No cookies or personal data are stored.', 'intastellar-gdpr-cookie-banner'); ?></span>
            <div class="intastellar-savebar__actions">
                <?php if ($running) : ?>
                    <button type="submit" name="intastellar_ab_action" value="reset" class="intastellar-button intastellar-button--ghost" data-intastellar-confirm="<?php esc_attr_e('Reset all results for this test?', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Reset results', 'intastellar-gdpr-cookie-banner'); ?></button>
                    <button type="submit" name="intastellar_ab_action" value="stop" class="intastellar-button"><?php esc_html_e('Stop test', 'intastellar-gdpr-cookie-banner'); ?></button>
                    <button type="submit" name="intastellar_ab_action" value="apply_b" class="intastellar-button" data-intastellar-confirm="<?php esc_attr_e('Make variant B your banner for all visitors and stop the test?', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Apply variant B', 'intastellar-gdpr-cookie-banner'); ?></button>
                    <button type="submit" name="intastellar_ab_action" value="save" class="intastellar-button intastellar-button--primary"><?php esc_html_e('Save changes', 'intastellar-gdpr-cookie-banner'); ?></button>
                <?php else : ?>
                    <?php if ($config['id'] !== '') : ?>
                        <button type="submit" name="intastellar_ab_action" value="apply_b" class="intastellar-button" data-intastellar-confirm="<?php esc_attr_e('Make variant B your banner for all visitors?', 'intastellar-gdpr-cookie-banner'); ?>"><?php esc_html_e('Apply variant B', 'intastellar-gdpr-cookie-banner'); ?></button>
                    <?php endif; ?>
                    <button type="submit" name="intastellar_ab_action" value="start" class="intastellar-button intastellar-button--primary"><?php esc_html_e('Start test', 'intastellar-gdpr-cookie-banner'); ?></button>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <p class="intastellar-admin__note"><?php esc_html_e('Using a page cache? Clear it after starting or stopping a test so visitors get the new banner configuration.', 'intastellar-gdpr-cookie-banner'); ?></p>
<?php
    intastellar_admin_page_close();
}
