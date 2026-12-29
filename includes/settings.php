<?php
/**
 * The Settings tab: the MaxMind licence, the database status, "Check it works", and the forms behind them.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_post_honeill_vcd_lookup', 'honeill_vcd_handle_lookup');
function honeill_vcd_handle_lookup() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_lookup');

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
    $ip = isset($_POST['ip']) ? trim(sanitize_text_field(wp_unslash($_POST['ip']))) : '';

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $notice = array('type' => 'error', 'msg' => __('That isn\'t a valid IPv4 or IPv6 address.', 'honeill-visitor-country-detection'));
    } elseif (!honeill_vcd_reader()) {
        $notice = array('type' => 'warning', 'msg' => __('No usable database is installed, so nothing can be looked up yet.', 'honeill-visitor-country-detection'));
    } else {
        $found = honeill_vcd_lookup($ip);
        $notice = array(
            'type' => $found['country'] !== '' ? 'success' : 'warning',
            'msg' => $found['country'] !== ''
                /* translators: 1: IP address, 2: country code, 3: continent, 4: "yes" or "no". */
                ? sprintf(__('%1$s: country %2$s, continent %3$s, in the EU: %4$s.', 'honeill-visitor-country-detection'), $ip, $found['country'], honeill_vcd_continent_name($found['continent']), $found['in_eu'] ? __('yes', 'honeill-visitor-country-detection') : __('no', 'honeill-visitor-country-detection'))
                /* translators: %s: IP address. */
                : sprintf(__('%s isn\'t in the database (private, reserved or unallocated addresses never are).', 'honeill-visitor-country-detection'), $ip),
        );
    }

    honeill_vcd_set_notice($notice);
    wp_safe_redirect(honeill_vcd_settings_url());
    exit;
}

/** A continent in words: next to "In the EU: No", MaxMind's code for Europe ("EU") reads like a contradiction. */
function honeill_vcd_continent_name($code) {
    $names = array(
        'AF' => __('Africa', 'honeill-visitor-country-detection'),
        'AN' => __('Antarctica', 'honeill-visitor-country-detection'),
        'AS' => __('Asia', 'honeill-visitor-country-detection'),
        'EU' => __('Europe', 'honeill-visitor-country-detection'),
        'NA' => __('North America', 'honeill-visitor-country-detection'),
        'OC' => __('Oceania', 'honeill-visitor-country-detection'),
        'SA' => __('South America', 'honeill-visitor-country-detection'),
    );
    return $names[$code] ?? ($code !== '' ? $code : '—');
}

add_action('admin_post_honeill_vcd_cache', 'honeill_vcd_handle_cache');
function honeill_vcd_handle_cache() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_cache');
    update_option('honeill_vcd_no_page_cache', isset($_POST['no_page_cache']) ? '1' : '', true); // read on front-end requests
    honeill_vcd_set_notice('saved');
    wp_safe_redirect(honeill_vcd_help_url('developers'));
    exit;
}

/** A MaxMind licence key: letters, numbers and underscores (40 characters today, 16 for older keys). Empty means "keep the saved key". */
function honeill_vcd_valid_key($key) {
    return $key === '' || (bool) preg_match('/^[A-Za-z0-9_]{16,64}$/', (string) $key);
}

add_action('admin_post_honeill_vcd_save', 'honeill_vcd_handle_save');
function honeill_vcd_handle_save() {
    if (!current_user_can(honeill_vcd_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_save');

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by check_admin_referer() above
    $submitted = isset($_POST['honeill_vcd_license_key']) ? trim(sanitize_text_field(wp_unslash($_POST['honeill_vcd_license_key']))) : '';
    $raw_id = isset($_POST['honeill_vcd_account_id']) ? trim(sanitize_text_field(wp_unslash($_POST['honeill_vcd_account_id']))) : null;
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    // Something other than a MaxMind key or account ID (for example a login a browser filled in) is never saved or sent on.
    if (!honeill_vcd_valid_key($submitted) || ($raw_id !== null && $raw_id !== '' && !ctype_digit(str_replace(' ', '', $raw_id)))) {
        honeill_vcd_set_notice(array('type' => 'error', 'msg' => __('That doesn\'t look like a MaxMind account ID and licence key, so nothing was saved. The account ID is a number, and the licence key is letters, numbers and underscores. If your browser filled the fields in, clear them and paste the details from your MaxMind account.', 'honeill-visitor-country-detection')));
        wp_safe_redirect(honeill_vcd_settings_url());
        exit;
    }
    $account_id = $raw_id !== null ? preg_replace('/\D/', '', $raw_id) : null;

    if ($account_id !== null) {
        honeill_vcd_set('account_id', $account_id, false);
    }

    if ($submitted !== '') {
        honeill_vcd_set('license_key', $submitted, false);
    }

    if (honeill_vcd_license_key() === '') {
        honeill_vcd_set_notice(array('type' => 'error', 'msg' => __('Nothing was downloaded: that needs a licence key. Paste the account ID and the licence key from your MaxMind account.', 'honeill-visitor-country-detection')));
    } elseif ($submitted !== '' || $account_id !== null) {
        honeill_vcd_on_keeper('honeill_vcd_maybe_schedule');
        honeill_vcd_set_notice(honeill_vcd_update_database()); // pull the DB right now
    } else {
        // Key left blank and nothing else to try — keep the existing key untouched (write-only field).
        honeill_vcd_set_notice('saved');
    }

    wp_safe_redirect(honeill_vcd_settings_url());
    exit;
}

function honeill_vcd_remove_question() {
    return __('Remove the licence key? The downloaded database is deleted too, because MaxMind\'s licence doesn\'t allow keeping it without one.', 'honeill-visitor-country-detection');
}

add_action('admin_post_honeill_vcd_remove', 'honeill_vcd_handle_remove');
function honeill_vcd_handle_remove() {
    if (!current_user_can(honeill_vcd_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_remove');
    Honeill_VCD_Logger::ask_first(honeill_vcd_remove_question());

    honeill_vcd_delete('license_key');
    honeill_vcd_on_keeper(static function () {
        wp_clear_scheduled_hook('honeill_vcd_refresh');
        wp_clear_scheduled_hook('honeill_vcd_switch');
    });
    // Without a licence there's no right to keep MaxMind's data, so the database goes too.
    honeill_vcd_delete_database();
    honeill_vcd_delete('last_error');
    honeill_vcd_set_notice('removed');

    wp_safe_redirect(honeill_vcd_settings_url());
    exit;
}

add_action('admin_post_honeill_vcd_update', 'honeill_vcd_handle_update');
function honeill_vcd_handle_update() {
    if (!current_user_can(honeill_vcd_licence_cap())) {
        wp_die(esc_html__('You do not have permission to do this.', 'honeill-visitor-country-detection'), '', array('response' => 403));
    }
    check_admin_referer('honeill_vcd_update');

    honeill_vcd_set_notice(honeill_vcd_update_database());
    wp_safe_redirect(honeill_vcd_settings_url());
    exit;
}

function honeill_vcd_settings_tab() {
    $key = honeill_vcd_license_key();
    $account_id = honeill_vcd_account_id();
    $by_const = honeill_vcd_config('LICENSE_KEY') !== '';
    $id_by_const = honeill_vcd_config('ACCOUNT_ID') !== '';
    $db = honeill_vcd_db_path();
    $has_db = is_readable($db);
    $updated = (int) honeill_vcd_get('last_updated', 0);
    $last_error = honeill_vcd_get('last_error', array());
    $next = wp_next_scheduled('honeill_vcd_refresh');
    $network = honeill_vcd_network_wide();
    $can_licence = current_user_can(honeill_vcd_licence_cap());

    $age = honeill_vcd_db_age_days();
    if ($age !== null && $age > HONEILL_VCD_WARN_AGE_DAYS) {
        /* translators: 1: age of the database in days, 2: the limit in days. */
        echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('The database hasn\'t been updated for %1$d days. MaxMind\'s licence doesn\'t allow an outdated database to be kept for more than %2$d days after a newer one is released, so it will be deleted then. Check "Last update failed" below and fix the problem, then click "Update database now".', 'honeill-visitor-country-detection'), $age, HONEILL_VCD_MAX_AGE_DAYS)) . '</p></div>';
    }

    if ($can_licence && $key !== '' && $account_id === '') {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Add your MaxMind account ID below. Without it the plugin uses MaxMind\'s older download method, which sends the licence key in the URL and may stop working.', 'honeill-visitor-country-detection') . '</p></div>';
    }

    if ($network) {
        echo '<p>' . esc_html__('This plugin is network-activated, so every site on the network shares one MaxMind licence and one database, kept up to date from the main site.', 'honeill-visitor-country-detection') . ($can_licence ? '' : ' ' . esc_html__('Only a network administrator can change the licence or update the database.', 'honeill-visitor-country-detection')) . '</p>';
    }
    if ($can_licence) {
        honeill_vcd_licence_forms($key, $account_id, $by_const, $id_by_const);
    }

    // Status table.
    echo '<h2>' . esc_html__('Status', 'honeill-visitor-country-detection') . '</h2>';
    echo '<table class="widefat striped honeill-vcd-status"><caption class="screen-reader-text">' . esc_html__('Status', 'honeill-visitor-country-detection') . '</caption><tbody>';

    honeill_vcd_status_row(
        __('Account ID', 'honeill-visitor-country-detection'),
        $account_id !== '' ? __('Set', 'honeill-visitor-country-detection') : ($key !== '' ? __('Not set (using the older download method)', 'honeill-visitor-country-detection') : __('Not set', 'honeill-visitor-country-detection'))
    );
    honeill_vcd_status_row(
        __('Licence key', 'honeill-visitor-country-detection'),
        $key !== '' ? __('Set', 'honeill-visitor-country-detection') : __('Not set', 'honeill-visitor-country-detection')
    );

    if ($has_db) {
        $size = size_format((int) filesize($db));
        /* translators: 1: file size, 2: age in days. */
        honeill_vcd_status_row(__('Database', 'honeill-visitor-country-detection'), sprintf(_n('Installed (%1$s, MaxMind data %2$d day old)', 'Installed (%1$s, MaxMind data %2$d days old)', (int) $age, 'honeill-visitor-country-detection'), $size, (int) $age));
        $when = $updated ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $updated) : '';
        if ($when) {
            honeill_vcd_status_row(__('Last updated', 'honeill-visitor-country-detection'), $when);
        }
    } else {
        honeill_vcd_status_row(__('Database', 'honeill-visitor-country-detection'), __('Not downloaded yet', 'honeill-visitor-country-detection'));
    }

    if (is_array($last_error) && !empty($last_error['message'])) {
        honeill_vcd_status_row(
            __('Last update failed', 'honeill-visitor-country-detection'),
            wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $last_error['time']) . ' — ' . $last_error['message']
        );
    }

    honeill_vcd_status_row(
        __('Next automatic update', 'honeill-visitor-country-detection'),
        $next ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next) : __('Not scheduled', 'honeill-visitor-country-detection')
    );
    if ($network) {
        honeill_vcd_status_row(__('Shared across the network', 'honeill-visitor-country-detection'), __('Yes, updated from the main site', 'honeill-visitor-country-detection'));
    }
    honeill_vcd_status_row(
        __('zlib extension', 'honeill-visitor-country-detection'),
        function_exists('gzopen') ? __('Available', 'honeill-visitor-country-detection') : __('Missing (downloads will fail)', 'honeill-visitor-country-detection')
    );
    honeill_vcd_status_row(
        __('Reader library', 'honeill-visitor-country-detection'),
        class_exists('MaxMind\\Db\\Reader') ? __('Loaded', 'honeill-visitor-country-detection') : __('Missing', 'honeill-visitor-country-detection')
    );

    echo '</tbody></table>';

    echo '<p><a href="' . esc_url(honeill_vcd_help_url('troubleshooting')) . '">' . esc_html__('Something not right? See Troubleshooting.', 'honeill-visitor-country-detection') . '</a></p>';

    // What the plugin sees for this request, and a test box.
    $visitor = honeill_vcd_visitor();
    $resolved = honeill_vcd_resolve();
    echo '<h2>' . esc_html__('Check it works', 'honeill-visitor-country-detection') . '</h2>';
    echo '<table class="widefat striped honeill-vcd-status"><caption class="screen-reader-text">' . esc_html__('Your detected location', 'honeill-visitor-country-detection') . '</caption><tbody>';
    honeill_vcd_status_row(__('Your IP address', 'honeill-visitor-country-detection'), $resolved['ip'] !== '' ? $resolved['ip'] : __('Not detected', 'honeill-visitor-country-detection'));
    honeill_vcd_status_row(__('Your country', 'honeill-visitor-country-detection'), $visitor['country'] !== '' ? $visitor['country'] . ($resolved['cloudflare'] ? ' ' . __('(from Cloudflare)', 'honeill-visitor-country-detection') : '') : __('Unknown (a private or local address, or no database yet)', 'honeill-visitor-country-detection'));
    honeill_vcd_status_row(__('Your continent', 'honeill-visitor-country-detection'), honeill_vcd_continent_name($visitor['continent']));
    honeill_vcd_status_row(__('In the EU', 'honeill-visitor-country-detection'), $visitor['country'] === '' ? '—' : ($visitor['in_eu'] ? __('Yes', 'honeill-visitor-country-detection') : __('No', 'honeill-visitor-country-detection')));
    echo '</tbody></table>';

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="honeill-vcd-inline">';
    honeill_vcd_nonce_field('honeill_vcd_lookup');
    echo '<input type="hidden" name="action" value="honeill_vcd_lookup">';
    echo '<label for="honeill-vcd-test-ip">' . esc_html__('Look up any IP address', 'honeill-visitor-country-detection') . '</label>';
    echo '<input id="honeill-vcd-test-ip" name="ip" type="text" class="regular-text" inputmode="text" autocomplete="off" placeholder="81.2.69.160">';
    submit_button(__('Look up', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';

    echo '<h2 class="honeill-vcd-section">' . esc_html__('Usage statistics', 'honeill-visitor-country-detection') . '</h2>';
    Honeill_VCD_Telemetry::render_setting();

    echo '<p class="description">' . esc_html__('This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com.', 'honeill-visitor-country-detection') . '</p>';
}

/** The licence fields and the update and remove buttons, for whoever may change them. */
function honeill_vcd_licence_forms($key, $account_id, $by_const, $id_by_const) {
    // Intro + how to get a key.
    echo '<p>' . esc_html__('Enter your MaxMind account ID and licence key. The plugin downloads the GeoLite2 country database immediately and refreshes it automatically every week — you never download or upload anything by hand.', 'honeill-visitor-country-detection') . '</p>';
    echo '<p>' . wp_kses_post(sprintf(
        /* translators: 1: URL to MaxMind sign-up page, 2: "(opens in a new tab)". */
        __('No key yet? Create a free MaxMind account, then generate a licence key under Account → Manage License Keys (your account ID is shown on the same page): <a href="%1$s" target="_blank" rel="noopener">maxmind.com<span class="screen-reader-text"> %2$s</span></a>.', 'honeill-visitor-country-detection'),
        'https://www.maxmind.com/en/geolite2/signup',
        /* translators: Hidden accessibility text. */
        esc_html__('(opens in a new tab)', 'honeill-visitor-country-detection')
    )) . '</p>';

    $busy = __('Downloading the database. This can take a minute…', 'honeill-visitor-country-detection');

    // Credentials form.
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-busy="' . esc_attr($busy) . '">';
    honeill_vcd_nonce_field('honeill_vcd_save');
    echo '<input type="hidden" name="action" value="honeill_vcd_save">';
    echo '<table class="form-table" role="presentation">';

    echo '<tr><th scope="row"><label for="honeill-vcd-account-id">' . esc_html__('MaxMind account ID', 'honeill-visitor-country-detection') . '</label></th><td>';
    if ($id_by_const) {
        echo '<p>' . esc_html__('Set in wp-config.php.', 'honeill-visitor-country-detection') . '</p>';
    } else {
        echo '<input name="honeill_vcd_account_id" id="honeill-vcd-account-id" type="text" inputmode="numeric" class="regular-text" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" aria-describedby="honeill-vcd-account-id-help" value="' . esc_attr($account_id) . '">';
        echo '<p class="description" id="honeill-vcd-account-id-help">' . esc_html__('Numbers only, from your MaxMind account page.', 'honeill-visitor-country-detection') . '</p>';
    }
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="honeill-vcd-license-key">' . esc_html__('MaxMind licence key', 'honeill-visitor-country-detection') . '</label></th><td>';
    if ($by_const) {
        echo '<p>' . esc_html__('Set in wp-config.php.', 'honeill-visitor-country-detection') . '</p>';
    } else {
        $has_key = $key !== '';
        // Write-only: never render the saved key back to the browser; show a masked hint only.
        $placeholder = $has_key ? '••••••••' . substr($key, -4) : '';
        echo '<input name="honeill_vcd_license_key" id="honeill-vcd-license-key" type="password" class="regular-text" autocomplete="new-password" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" spellcheck="false" aria-describedby="honeill-vcd-license-key-help" value="" placeholder="' . esc_attr($placeholder) . '"' . ($has_key ? '' : ' required') . '>';
        // Browsers and password managers must never fill this with a WordPress login (it is sent to MaxMind).
        if ($has_key) {
            echo '<p class="description" id="honeill-vcd-license-key-help">' . esc_html__('A key is saved. Leave blank to keep it, or paste a new key to replace it.', 'honeill-visitor-country-detection') . '</p>';
        } else {
            echo '<p class="description" id="honeill-vcd-license-key-help">' . esc_html__('Saving a key downloads the database right away.', 'honeill-visitor-country-detection') . '</p>';
        }
    }
    echo '</td></tr></table>';
    if (!$by_const || !$id_by_const) {
        submit_button(__('Save & download database', 'honeill-visitor-country-detection'), 'primary', 'submit', true, array('id' => ''));
    }
    echo '</form>';

    // Manual refresh + remove buttons.
    if ($key !== '') {
        echo '<div class="honeill-vcd-actions">';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-busy="' . esc_attr($busy) . '">';
        honeill_vcd_nonce_field('honeill_vcd_update');
        echo '<input type="hidden" name="action" value="honeill_vcd_update">';
        submit_button(__('Update database now', 'honeill-visitor-country-detection'), 'secondary', '', false);
        echo '</form>';

        if (!$by_const) {
            echo ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr(honeill_vcd_remove_question()) . '">';
            honeill_vcd_nonce_field('honeill_vcd_remove');
            echo '<input type="hidden" name="action" value="honeill_vcd_remove">';
            submit_button(__('Remove key and delete the database', 'honeill-visitor-country-detection'), 'delete', '', false);
            echo '</form>';
        }

        echo '</div>';
    }
    echo '<p role="status" id="honeill-vcd-busy" class="honeill-vcd-busy"></p>';
}
