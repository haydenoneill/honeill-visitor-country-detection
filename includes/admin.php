<?php
/**
 * Settings → HONeill Visitor Country Detection: the menu item, tabs, assets, notices, the Diagnostics tab,
 * and the suggested privacy policy text.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Suggested privacy policy text: visitor IP addresses are personal data, even when only used for a lookup. */
add_action('admin_init', 'honeill_vcd_privacy_policy');
function honeill_vcd_privacy_policy() {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }
    $content = '<p class="privacy-policy-tutorial">' . esc_html__('HONeill Visitor Country Detection works out which country each visitor is in from their IP address, on your own server. The address is not stored by the plugin and is never sent to MaxMind or anyone else. If your site has a persistent object cache (such as Redis or Memcached), the result is kept there for up to 10 minutes under a scrambled key that doesn\'t reveal the address. If your site is behind Cloudflare, the country comes from Cloudflare instead: change the last sentence below to say so. Explain why your site uses the visitor\'s country.', 'honeill-visitor-country-detection') . '</p>'
        . '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'honeill-visitor-country-detection') . ' </strong>'
        . esc_html__('When you visit this site, we use your IP address to work out which country you are in, so we can show you content for your region. We don\'t keep your IP address for this or pass it to anyone. The lookup happens on our own server and uses GeoLite2 data created by MaxMind, available from https://www.maxmind.com.', 'honeill-visitor-country-detection') . '</p>';
    wp_add_privacy_policy_content(__('HONeill Visitor Country Detection', 'honeill-visitor-country-detection'), wp_kses_post($content));
}

add_filter('plugin_action_links_' . plugin_basename(HONEILL_VCD_FILE), 'honeill_vcd_action_links');
function honeill_vcd_action_links($links) {
    array_unshift($links, '<a href="' . esc_url(honeill_vcd_settings_url()) . '">' . esc_html__('Settings', 'honeill-visitor-country-detection') . '</a>');
    return $links;
}

add_action('admin_menu', 'honeill_vcd_menu');
function honeill_vcd_menu() {
    add_options_page(
        __('HONeill Visitor Country Detection', 'honeill-visitor-country-detection'),
        __('HONeill Visitor Country Detection', 'honeill-visitor-country-detection'),
        'manage_options',
        'honeill-visitor-country-detection',
        'honeill_vcd_settings_page'
    );
}

add_action('admin_enqueue_scripts', 'honeill_vcd_admin_assets');
function honeill_vcd_admin_assets($hook) {
    if ($hook !== 'settings_page_honeill-visitor-country-detection') {
        return;
    }
    wp_enqueue_style('honeill-vcd-admin', plugins_url('assets/admin.css', HONEILL_VCD_FILE), array(), HONEILL_VCD_VERSION);
    wp_enqueue_script('honeill-vcd-admin', plugins_url('assets/admin.js', HONEILL_VCD_FILE), array(), HONEILL_VCD_VERSION, true);
    wp_localize_script('honeill-vcd-admin', 'honeillVcd', array('copied' => __('Copied.', 'honeill-visitor-country-detection')));
}

function honeill_vcd_settings_url() {
    return admin_url('options-general.php?page=honeill-visitor-country-detection');
}

/** Stash a one-shot admin notice (true = downloaded, WP_Error = failure, 'saved' = settings saved). */
function honeill_vcd_set_notice($result) {
    if ($result === true) {
        $notice = array('type' => 'success', 'msg' => __('Database downloaded and updated successfully.', 'honeill-visitor-country-detection'));
    } elseif (is_wp_error($result)) {
        $notice = array('type' => 'error', 'msg' => $result->get_error_message());
    } elseif ($result === 'removed') {
        $notice = array('type' => 'info', 'msg' => __('Licence key removed. The downloaded database was deleted too, as MaxMind\'s licence requires.', 'honeill-visitor-country-detection'));
    } elseif (is_array($result)) {
        $notice = $result;
    } else {
        $notice = array('type' => 'success', 'msg' => __('Settings saved.', 'honeill-visitor-country-detection'));
    }
    set_transient('honeill_vcd_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
}

add_action('admin_post_honeill_vcd_log', 'honeill_vcd_handle_log');
function honeill_vcd_handle_log() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_log');

    honeill_vcd_set_notice(array('type' => 'success', 'msg' => Honeill_VCD_Logger::save()));
    wp_safe_redirect(add_query_arg('tab', 'logs', honeill_vcd_settings_url()));
    exit;
}

function honeill_vcd_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }

    $notice = get_transient('honeill_vcd_notice_' . get_current_user_id());
    if ($notice) {
        delete_transient('honeill_vcd_notice_' . get_current_user_id());
    }

    $tabs = honeill_vcd_settings_tabs();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only tab switch, checked against the known tabs
    $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
    if (!isset($tabs[$tab])) {
        $tab = 'settings';
    }

    echo '<div class="wrap honeill-vcd-page">';
    echo '<h1>' . esc_html__('HONeill Visitor Country Detection', 'honeill-visitor-country-detection') . '</h1>';
    echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('HONeill Visitor Country Detection sections', 'honeill-visitor-country-detection') . '">';
    foreach ($tabs as $slug => $label) {
        $url = $slug === 'settings' ? honeill_vcd_settings_url() : add_query_arg('tab', $slug, honeill_vcd_settings_url());
        $current = $tab === $slug;
        echo '<a href="' . esc_url($url) . '" class="nav-tab' . ($current ? ' nav-tab-active' : '') . '"' . ($current ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    }
    echo '</nav>';

    if (is_array($notice)) {
        printf(
            '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
            esc_attr($notice['type']),
            esc_html($notice['msg'])
        );
    }

    if ($tab === 'settings') {
        honeill_vcd_settings_tab();
    } elseif ($tab === 'logs') {
        honeill_vcd_logs_tab();
        /** Add-ons show their own log section below this plugin's. */
        do_action('honeill_vcd_logs_tab_after');
        honeill_vcd_do_old_action('logs_tab_after');
    } elseif ($tab === 'help') {
        honeill_vcd_help_tab();
    } else {
        /** An add-on's tab (see honeill_vcd_settings_tabs()). */
        do_action('honeill_vcd_settings_tab_' . $tab);
        honeill_vcd_do_old_action('settings_tab_' . $tab);
    }
    echo '</div>';
}

/** The Diagnostics tab (slug "logs"). */
function honeill_vcd_logs_tab() {
    Honeill_VCD_Logger::screen(array(
        'action' => 'honeill_vcd_log',
        'about' => __('What the plugin has been doing and anything that went wrong: database downloads, the MaxMind licence, and lookups that failed.', 'honeill-visitor-country-detection'),
        'never' => __('Licence keys and IP addresses are never recorded.', 'honeill-visitor-country-detection'),
        'help' => honeill_vcd_help_url('troubleshooting'),
    ));
}

/**
 * Tabs on the settings screen, slug => label. Add-ons add theirs with the `honeill_vcd_settings_tabs`
 * filter and render it on the `honeill_vcd_settings_tab_{slug}` action, so everything to do with
 * visitor location stays on one screen. Settings is always first; Diagnostics (slug "logs") and Help
 * are always last.
 *
 * @return array<string,string>
 */
function honeill_vcd_settings_tabs() {
    $extra = (array) apply_filters('honeill_vcd_settings_tabs', array());
    $tabs = array('settings' => __('Settings', 'honeill-visitor-country-detection'));
    foreach ($extra as $slug => $label) {
        $slug = sanitize_key((string) $slug);
        if ($slug !== '' && !in_array($slug, array('settings', 'logs', 'help'), true) && is_string($label)) {
            $tabs[$slug] = $label;
        }
    }
    $tabs['logs'] = __('Diagnostics', 'honeill-visitor-country-detection');
    $tabs['help'] = __('Help', 'honeill-visitor-country-detection');
    return $tabs;
}

/** A form's nonce without the id wp_nonce_field() gives it: a screen holds several forms, and an id must be unique. */
function honeill_vcd_nonce_field($action) {
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
}

/** One status row. $value is escaped here unless $raw (caller already escaped HTML in it). */
function honeill_vcd_status_row($label, $value, $raw = false) {
    echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . ($raw ? wp_kses_post($value) : esc_html($value)) . '</td></tr>';
}
