<?php
if (! defined('ABSPATH')) exit;
$plugin_dir = plugin_dir_url(__FILE__);
$plugin_version = intastellar_plugin_version();
$show_review_prompt = function_exists('intastellar_should_show_review_prompt') && intastellar_should_show_review_prompt();
$connected_account = function_exists('intastellar_account_get') ? intastellar_account_get() : null;
$current_page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
$nav_items = array(
    'intastellar-gdpr-cookie-banner'            => __('Dashboard', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/branding'   => __('Branding', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/settings'   => __('Banner Settings', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/privacy'    => __('Privacy Policy', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/ab-testing' => __('A/B Testing', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/consent-log' => __('Consent log', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/account'    => __('Account', 'intastellar-gdpr-cookie-banner'),
    'intastellar-gdpr-cookie-banner/help'       => __('Help', 'intastellar-gdpr-cookie-banner'),
);
?>
<header class="intastellar-topbar">
    <div class="intastellar-topbar__brand">
        <img class="intastellar-topbar__logo" src="<?php echo esc_url($plugin_dir . 'assets/intastellar-consents-logo.svg'); ?>" alt="<?php esc_attr_e('Intastellar Consents', 'intastellar-gdpr-cookie-banner'); ?>">
        <?php if ($plugin_version) : ?>
            <span class="intastellar-badge">v<?php echo esc_html($plugin_version); ?></span>
        <?php endif; ?>
        <?php
        // "account" mode: the cached plan (never fetched here, so the header stays fast).
        $cached_plan = $connected_account && $connected_account['mode'] === 'account' ? get_option('intastellarAccountPlan') : null;
        if (is_array($cached_plan) && ! empty($cached_plan['plan'])) : ?>
            <a class="intastellar-badge intastellar-badge--accent" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php echo esc_html(function_exists('intastellar_plan_display_name') ? intastellar_plan_display_name($cached_plan) : $cached_plan['name']); ?></a>
        <?php endif; ?>
        <?php if ($connected_account && $connected_account['mode'] === 'site') : ?>
            <a class="intastellar-badge intastellar-badge--accent" href="<?php echo esc_url(admin_url('admin.php?page=intastellar-gdpr-cookie-banner/account')); ?>"><?php echo esc_html($connected_account['plan']['name']); ?></a>
        <?php endif; ?>
    </div>
    <div class="intastellar-topbar__links">
        <a href="https://developers.intastellarsolutions.com/cookie-solutions/docs/wordpress-docs" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Docs', 'intastellar-gdpr-cookie-banner'); ?></a>
        <a href="https://developers.intastellarsolutions.com/feedback?plugin=GDPR%20Cookiebanner%20for%20Wordpress" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Send Feedback', 'intastellar-gdpr-cookie-banner'); ?></a>
    </div>
</header>
<nav class="intastellar-tabs" aria-label="<?php esc_attr_e('Intastellar Consents', 'intastellar-gdpr-cookie-banner'); ?>">
    <?php foreach ($nav_items as $slug => $label) : ?>
        <a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>" class="intastellar-tabs__item<?php echo $current_page === $slug ? ' is-active' : ''; ?>" <?php echo $current_page === $slug ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
    <?php endforeach; ?>
</nav>
<?php if ($show_review_prompt) : ?>
    <div class="intastellar-review-banner" id="intastellarReviewBanner">
        <div class="intastellar-review-banner__content">
            <span class="intastellar-review-banner__text"><?php esc_html_e('Enjoying Intastellar Consents? Leave us a review on WordPress.org — it helps others discover the plugin.', 'intastellar-gdpr-cookie-banner'); ?></span>
            <div class="intastellar-review-banner__actions">
                <button type="button" class="intastellar-review-banner__btn intastellar-review-banner__btn--primary" id="intastellarReviewOpenPopup"><?php esc_html_e('Leave a review', 'intastellar-gdpr-cookie-banner'); ?></button>
                <a href="<?php echo esc_url(intastellar_get_review_url()); ?>" target="_blank" rel="noopener noreferrer" class="intastellar-review-banner__btn intastellar-review-banner__btn--secondary" id="intastellarReviewDirect"><?php esc_html_e('Open on WordPress.org', 'intastellar-gdpr-cookie-banner'); ?></a>
                <button type="button" class="intastellar-review-banner__btn intastellar-review-banner__btn--dismiss" id="intastellarReviewDismiss"><?php esc_html_e('Maybe later', 'intastellar-gdpr-cookie-banner'); ?></button>
            </div>
        </div>
    </div>
    <div class="intastellar-review-popup" id="intastellarReviewPopup" role="dialog" aria-labelledby="intastellarReviewPopupTitle" aria-hidden="true">
        <div class="intastellar-review-popup__backdrop" id="intastellarReviewPopupBackdrop"></div>
        <div class="intastellar-review-popup__box">
            <h3 class="intastellar-review-popup__title" id="intastellarReviewPopupTitle"><?php esc_html_e('Leave a review on WordPress.org', 'intastellar-gdpr-cookie-banner'); ?></h3>
            <p class="intastellar-review-popup__text"><?php esc_html_e('Your review helps other users and supports the plugin. Thank you!', 'intastellar-gdpr-cookie-banner'); ?></p>
            <div class="intastellar-review-popup__actions">
                <a href="<?php echo esc_url(intastellar_get_review_url()); ?>" target="_blank" rel="noopener noreferrer" class="intastellar-review-banner__btn intastellar-review-banner__btn--primary" id="intastellarReviewPopupLink"><?php esc_html_e('Open review page', 'intastellar-gdpr-cookie-banner'); ?></a>
                <button type="button" class="intastellar-review-banner__btn intastellar-review-banner__btn--dismiss" id="intastellarReviewPopupClose"><?php esc_html_e('Close', 'intastellar-gdpr-cookie-banner'); ?></button>
            </div>
        </div>
    </div>
<?php endif; ?>
