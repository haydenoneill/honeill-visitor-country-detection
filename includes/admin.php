<?php
/**
 * Settings → Honeill Visitor Country Detection: the menu item, tabs, assets, notices, the Diagnostics tab,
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
    $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Visitor Country Detection works out which country each visitor is in from their IP address, on your own server. The address is not stored by the plugin and is never sent to MaxMind or anyone else. If your site has a persistent object cache (such as Redis or Memcached), the result is kept there for up to 10 minutes under a scrambled key that doesn\'t reveal the address. Explain why your site uses the visitor\'s country.', 'honeill-visitor-country-detection') . '</p>'
        . '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'honeill-visitor-country-detection') . ' </strong>'
        . esc_html__('When you visit this site, we use your IP address to work out which country you are in, so we can show you content for your region. This happens on our own server: your IP address is not stored for this purpose or shared with anyone. The lookup uses GeoLite2 data created by MaxMind.', 'honeill-visitor-country-detection') . '</p>';
    wp_add_privacy_policy_content(__('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'), wp_kses_post($content));
}

add_filter('plugin_action_links_' . plugin_basename(HONEILL_VCD_FILE), 'honeill_vcd_action_links');
function honeill_vcd_action_links($links) {
    array_unshift($links, '<a href="' . esc_url(honeill_vcd_settings_url()) . '">' . esc_html__('Settings', 'honeill-visitor-country-detection') . '</a>');
    return $links;
}

add_action('admin_menu', 'honeill_vcd_menu');
function honeill_vcd_menu() {
    add_options_page(
        __('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'),
        __('Honeill Visitor Country Detection', 'honeill-visitor-country-detection'),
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

/** Stash a one-shot admin notice (true = success, WP_Error = failure, 'saved' = info). */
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
        $notice = array('type' => 'info', 'msg' => __('Settings saved.', 'honeill-visitor-country-detection'));
    }
    set_transient('honeill_vcd_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
}

add_action('admin_post_honeill_vcd_log', 'honeill_vcd_handle_log');
function honeill_vcd_handle_log() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'));
    }
    check_admin_referer('honeill_vcd_log');

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
    if (isset($_POST['clear'])) {
        Honeill_VCD_Logger::clear();
        honeill_vcd_set_notice(array('type' => 'success', 'msg' => __('Log cleared.', 'honeill-visitor-country-detection')));
    } else {
        Honeill_VCD_Logger::set_level(isset($_POST['level']) ? absint($_POST['level']) : Honeill_VCD_Logger::WARNING);
        honeill_vcd_set_notice(array('type' => 'success', 'msg' => __('Logging level saved.', 'honeill-visitor-country-detection')));
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    wp_safe_redirect(add_query_arg('tab', 'logs', honeill_vcd_settings_url()));
    exit;
}

function honeill_vcd_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'honeill-visitor-country-detection'));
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
    echo '<h1>' . esc_html__('Honeill Visitor Country Detection', 'honeill-visitor-country-detection') . '</h1>';
    echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__('Honeill Visitor Country Detection sections', 'honeill-visitor-country-detection') . '">';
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

/** Diagnostics tab (slug "logs"): logging level, recent entries, copy for support, clear. */
function honeill_vcd_logs_tab() {
    $level = Honeill_VCD_Logger::level();
    $setting = get_option('honeill_vcd_log_level', array());
    $names = array(1 => __('Error', 'honeill-visitor-country-detection'), 2 => __('Warning', 'honeill-visitor-country-detection'), 3 => __('Info', 'honeill-visitor-country-detection'), 4 => __('Debug', 'honeill-visitor-country-detection'));
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter
    $show = isset($_GET['level']) ? max(1, min(4, absint($_GET['level']))) : 4;

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    honeill_vcd_nonce_field('honeill_vcd_log');
    echo '<input type="hidden" name="action" value="honeill_vcd_log">';
    echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-vcd-log-level">' . esc_html__('What to record', 'honeill-visitor-country-detection') . '</label></th><td>';
    echo '<select id="honeill-vcd-log-level" name="level">';
    foreach (Honeill_VCD_Logger::levels() as $value => $label) {
        echo '<option value="' . esc_attr((string) $value) . '"' . selected($level, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    if ($level === Honeill_VCD_Logger::DEBUG && !empty($setting['until'])) {
        /* translators: %s: date and time. */
        echo '<p class="description">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-visitor-country-detection'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $setting['until']))) . '</p>';
    } else {
        echo '<p class="description">' . esc_html__('Entries are kept for 30 days (at most 1,000). Licence keys and IP addresses are never recorded.', 'honeill-visitor-country-detection') . '</p>';
    }
    echo '</td></tr></table>';
    submit_button(__('Save', 'honeill-visitor-country-detection'), 'primary', 'submit', false, array('id' => 'honeill-vcd-log-save'));
    echo '</form>';

    echo '<h2>' . esc_html__('Recent entries', 'honeill-visitor-country-detection') . '</h2>';
    echo '<form method="get" class="honeill-vcd-actions"><input type="hidden" name="page" value="honeill-visitor-country-detection"><input type="hidden" name="tab" value="logs">';
    echo '<label for="honeill-vcd-log-show">' . esc_html__('Show', 'honeill-visitor-country-detection') . '</label> <select id="honeill-vcd-log-show" name="level">';
    foreach (array(1 => __('Errors', 'honeill-visitor-country-detection'), 2 => __('Errors and warnings', 'honeill-visitor-country-detection'), 3 => __('Errors, warnings and activity', 'honeill-visitor-country-detection'), 4 => __('Everything', 'honeill-visitor-country-detection')) as $value => $label) {
        echo '<option value="' . esc_attr((string) $value) . '"' . selected($show, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select> ';
    submit_button(__('Filter', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';

    $entries = Honeill_VCD_Logger::entries($show, 200);
    if (!$entries) {
        echo '<p>' . esc_html__('Nothing has been logged yet. Problems with downloads, the licence or lookups will appear here.', 'honeill-visitor-country-detection') . ' <a href="' . esc_url(honeill_vcd_help_url('troubleshooting')) . '">' . esc_html__('Something not working? See Troubleshooting.', 'honeill-visitor-country-detection') . '</a></p>';
        return;
    }

    echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Log entries, newest first', 'honeill-visitor-country-detection') . '</caption>';
    echo '<thead><tr><th scope="col">' . esc_html__('Time', 'honeill-visitor-country-detection') . '</th><th scope="col">' . esc_html__('Level', 'honeill-visitor-country-detection') . '</th><th scope="col">' . esc_html__('Message', 'honeill-visitor-country-detection') . '</th></tr></thead><tbody>';
    foreach ($entries as $row) {
        $time = strtotime($row->logged_at . ' UTC');
        echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time ? $time : 0)) . '</td>';
        echo '<td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
        if ($row->context !== '[]' && $row->context !== '') {
            echo '<details><summary>' . esc_html__('Details', 'honeill-visitor-country-detection') . '</summary><pre class="honeill-vcd-log-context">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<h2>' . esc_html__('Copy for support', 'honeill-visitor-country-detection') . '</h2>';
    echo '<p><label for="honeill-vcd-log-export">' . esc_html__('The log as plain text, with secrets already removed.', 'honeill-visitor-country-detection') . '</label></p>';
    echo '<textarea id="honeill-vcd-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('Honeill Visitor Country Detection ' . HONEILL_VCD_VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . "\n" . Honeill_VCD_Logger::export()) . '</textarea>';
    echo '<div class="honeill-vcd-actions"><button type="button" class="button" data-copy="honeill-vcd-log-export">' . esc_html__('Copy to clipboard', 'honeill-visitor-country-detection') . '</button><span role="status" class="honeill-vcd-copied"></span>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Delete every log entry?', 'honeill-visitor-country-detection') . '">';
    honeill_vcd_nonce_field('honeill_vcd_log');
    echo '<input type="hidden" name="action" value="honeill_vcd_log"><input type="hidden" name="clear" value="1">';
    submit_button(__('Clear log', 'honeill-visitor-country-detection'), 'delete', 'submit', false, array('id' => 'honeill-vcd-log-clear'));
    echo '</form></div>';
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
