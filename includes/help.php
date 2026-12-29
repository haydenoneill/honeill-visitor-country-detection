<?php
/**
 * The Help tab: getting started, each setting in plain English, troubleshooting, privacy, everything for
 * developers, and where to get help. The other screens stay for site owners; code samples live here.
 *
 * Shared across the HONeill plugins: everything above honeill_vcd_help_sections() is the same in each copy
 * apart from the prefix and text domain; honeill_vcd_help_sections() is this plugin's own content.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The Help tab's address, optionally at one section: start, settings, troubleshooting, privacy, developers or support. */
function honeill_vcd_help_url($section = '') {
    return add_query_arg('tab', 'help', honeill_vcd_settings_url()) . ($section === '' ? '' : '#honeill-vcd-help-' . $section);
}

function honeill_vcd_help_tab() {
    $sections = honeill_vcd_help_sections();
    echo '<div class="honeill-vcd-help"><nav class="honeill-vcd-help__nav" aria-label="' . esc_attr__('Help topics', 'honeill-visitor-country-detection') . '"><ul>';
    foreach ($sections as $id => $section) {
        echo '<li><a href="#honeill-vcd-help-' . esc_attr($id) . '">' . esc_html($section['title']) . '</a></li>';
    }
    echo '</ul></nav>';
    foreach ($sections as $id => $section) {
        echo '<section id="honeill-vcd-help-' . esc_attr($id) . '" aria-labelledby="honeill-vcd-help-' . esc_attr($id) . '-title">';
        echo '<h2 id="honeill-vcd-help-' . esc_attr($id) . '-title">' . esc_html($section['title']) . '</h2>';
        echo wp_kses_post($section['html']);
        if (isset($section['after']) && is_callable($section['after'])) {
            call_user_func($section['after']); // a form, which wp_kses_post() would strip
        }
        echo '</section>';
    }
    echo '</div>';
}

/** @param string[] $steps Plain text, in order. */
function honeill_vcd_help_steps(array $steps) {
    return '<ol><li>' . implode('</li><li>', array_map('esc_html', $steps)) . '</li></ol>';
}

/**
 * @param array<string,string> $terms Name => explanation, both plain text.
 * @param bool                 $code  Whether the names are code (hooks, functions, commands).
 */
function honeill_vcd_help_terms(array $terms, $code = false) {
    $html = '<dl>';
    foreach ($terms as $term => $text) {
        $html .= '<dt>' . ($code ? '<code>' . esc_html($term) . '</code>' : esc_html($term)) . '</dt><dd>' . esc_html($text) . '</dd>';
    }
    return $html . '</dl>';
}

function honeill_vcd_help_code($code) {
    return '<pre><code>' . esc_html($code) . '</code></pre>';
}

/** The usage statistics paragraph of "Privacy and your data": the same promise in every HONeill plugin. */
function honeill_vcd_help_statistics() {
    return '<p>' . esc_html__('Usage statistics are off unless an administrator turns them on. When they are on, the plugin sends its author, Hayden O\'Neill, a short technical report once a week: a random ID for the site, the plugin, WordPress, PHP and database versions, language, web server type, memory limit, whether it is a multisite network or a test site, and how many posts and media items it has. Your site\'s address, its content and anything about an individual visitor are not sent. Where the plugin can also send feature counts (a few figures about how it is used), that is a separate question, and they are only sent with their own yes. Turning statistics off, or deleting the plugin, asks for what was sent to be erased.', 'honeill-visitor-country-detection')
        . ' <a href="' . esc_url(Honeill_VCD_Telemetry::PRIVACY_URL) . '" rel="noreferrer">' . esc_html__('What is sent and why', 'honeill-visitor-country-detection') . '</a></p>';
}

/** The "Get help" section, the same in every HONeill plugin. */
function honeill_vcd_help_support($diagnostics_url) {
    return '<p>' . esc_html__('If something isn\'t working and Troubleshooting above doesn\'t cover it:', 'honeill-visitor-country-detection') . '</p><ol>'
        . '<li>' . sprintf(
            /* translators: %s: link to the Diagnostics tab. */
            esc_html__('Open %s and copy the text under "Copy for support". Passwords, keys and IP addresses are already removed from it.', 'honeill-visitor-country-detection'),
            '<a href="' . esc_url($diagnostics_url) . '">' . esc_html__('Diagnostics', 'honeill-visitor-country-detection') . '</a>'
        ) . '</li>'
        . '<li>' . sprintf(
            /* translators: %s: link to the support forum. */
            esc_html__('Post it, with what you expected to happen, on the %s. It\'s free, and the plugin\'s author answers there.', 'honeill-visitor-country-detection'),
            '<a href="https://wordpress.org/support/plugin/honeill-visitor-country-detection/">' . esc_html__('plugin\'s support forum on WordPress.org', 'honeill-visitor-country-detection') . '</a>'
        ) . '</li></ol>'
        . '<p>' . sprintf(
            /* translators: %s: link to GitHub. */
            esc_html__('Found a bug, or want to see how something works? The code and its issue list are on %s. Please report security problems privately, through the Security tab there, not on the forum.', 'honeill-visitor-country-detection'),
            '<a href="https://github.com/haydenoneill/honeill-visitor-country-detection">GitHub</a>'
        ) . '</p>';
}

/**
 * Add-ons (HONeill Visitor City Detection) add their own help to these sections with the
 * `honeill_vcd_help_sections` filter.
 *
 * @return array<string,array{title:string,html:string,after?:callable}>
 */
function honeill_vcd_help_sections() {
    $settings = honeill_vcd_settings_url();
    $sections = array();

    $sections['start'] = array(
        'title' => __('Getting started', 'honeill-visitor-country-detection'),
        'html' => '<p>' . esc_html__('This plugin works out which country each visitor is in, so your theme, another plugin or the HONeill Visitor City Detection add-on can show the right content, such as a region-specific phone number, prices in the right currency or a notice for EU visitors. It needs a free database from a company called MaxMind, which it downloads and keeps up to date for you.', 'honeill-visitor-country-detection') . '</p>'
            . honeill_vcd_help_steps(array(
                __('Create a free MaxMind account at maxmind.com/en/geolite2/signup.', 'honeill-visitor-country-detection'),
                __('In your MaxMind account, open "Manage License Keys" and generate a licence key. Copy it straight away: MaxMind only shows it once. Your account ID (a number) is on the same page.', 'honeill-visitor-country-detection'),
                __('On the Settings tab here, paste the account ID and the licence key and click "Save & download database". The download takes up to a minute.', 'honeill-visitor-country-detection'),
                __('Under "Check it works", "Your country" should now show where you are. On a home or office network it can say "Unknown"; use the "Look up any IP address" box with a public address such as 81.2.69.160 instead.', 'honeill-visitor-country-detection'),
                __('That\'s it. The database refreshes itself every week, and anything on your site that asks for the visitor\'s country now gets an answer.', 'honeill-visitor-country-detection'),
            ))
            . '<p>' . sprintf(
                /* translators: %s: link to the Settings tab. */
                esc_html__('All of this is on the %s tab.', 'honeill-visitor-country-detection'),
                '<a href="' . esc_url($settings) . '">' . esc_html__('Settings', 'honeill-visitor-country-detection') . '</a>'
            ) . '</p>',
    );

    $sections['settings'] = array(
        'title' => __('Settings explained', 'honeill-visitor-country-detection'),
        'html' => honeill_vcd_help_terms(array(
            __('MaxMind account ID', 'honeill-visitor-country-detection') => __('The number that identifies your MaxMind account. It is sent to MaxMind, with the licence key, each time the database is downloaded.', 'honeill-visitor-country-detection'),
            __('MaxMind licence key', 'honeill-visitor-country-detection') => __('Your permission to download the database. Once saved, only its last four characters are shown; leave the box empty to keep the saved key, or paste a new one to replace it.', 'honeill-visitor-country-detection'),
            __('Save & download database', 'honeill-visitor-country-detection') => __('Saves both and downloads the database straight away.', 'honeill-visitor-country-detection'),
            __('Update database now', 'honeill-visitor-country-detection') => __('Fetches the newest database without waiting for the weekly update. Use it after fixing a failed update.', 'honeill-visitor-country-detection'),
            __('Remove key and delete the database', 'honeill-visitor-country-detection') => __('Removes the licence key. The database is deleted too, because MaxMind\'s licence doesn\'t allow keeping it without a key. Visitors\' countries are unknown until you add a key again.', 'honeill-visitor-country-detection'),
            __('Status', 'honeill-visitor-country-detection') => __('Whether the database is installed, how old MaxMind\'s data is, when it was last updated, when the next update is due, and why the last update failed if it did. "zlib extension" and "Reader library" are two things the plugin needs from the server and from its own files.', 'honeill-visitor-country-detection'),
            __('Check it works', 'honeill-visitor-country-detection') => __('What the plugin detects for you right now, and a box to look up any other IP address. The address is shown back once with its result and isn\'t kept.', 'honeill-visitor-country-detection'),
            __('Usage statistics', 'honeill-visitor-country-detection') => __('Whether this site sends the plugin\'s author basic technical details once a week. Off unless you turn it on. See Privacy and your data below.', 'honeill-visitor-country-detection'),
            __('What to record (Diagnostics tab)', 'honeill-visitor-country-detection') => __('How much the plugin writes to its log. "Errors and warnings" is right for everyday use. Choose "Everything" while you look into a problem; it switches itself off after 24 hours.', 'honeill-visitor-country-detection'),
        ))
            . '<p>' . esc_html__('On a multisite network where the plugin is network-activated, every site shares one licence and one database, kept up to date from the main site, and only network administrators can change them.', 'honeill-visitor-country-detection') . '</p>',
    );

    $sections['troubleshooting'] = array(
        'title' => __('Troubleshooting', 'honeill-visitor-country-detection'),
        'html' => honeill_vcd_help_terms(array(
            __('"Your country" says Unknown', 'honeill-visitor-country-detection') => __('Either no database is installed yet (check Status), or your own address is a private one, which is normal on a home, office or local test network. Look up a public address such as 81.2.69.160 to check the plugin itself is working.', 'honeill-visitor-country-detection'),
            __('"Last update failed"', 'honeill-visitor-country-detection') => __('The message next to it says why. Usually the account ID or licence key is wrong (copy both again from your MaxMind account), MaxMind\'s daily download limit was reached (wait a day), or the server is out of disk space. Fix it, then click "Update database now".', 'honeill-visitor-country-detection'),
            __('"The database hasn\'t been updated for … days"', 'honeill-visitor-country-detection') => __('Weekly updates are failing. MaxMind\'s licence doesn\'t allow an old database to be kept, so after 30 days the plugin deletes it and countries become unknown. Fix the cause under "Last update failed" and click "Update database now".', 'honeill-visitor-country-detection'),
            __('"Next automatic update: Not scheduled"', 'honeill-visitor-country-detection') => __('No licence key is saved, or WordPress\'s scheduler isn\'t running. Save a key, and if it still says this, ask your host whether WP-Cron is disabled on the site.', 'honeill-visitor-country-detection'),
            __('Every visitor gets the same country', 'honeill-visitor-country-detection') => __('A page cache is showing everyone the page it built for the first visitor. Ask your developer to read the country in the browser instead (see For developers), or turn on "Stop pages that read the country in PHP from being page-cached" there.', 'honeill-visitor-country-detection'),
            __('Visitors all appear to be in the country your server or CDN is in', 'honeill-visitor-country-detection') => __('The site is behind a proxy, load balancer or CDN the plugin doesn\'t know about, so it sees that service\'s address. Cloudflare is recognised automatically; any other needs its address ranges adding with the honeill_vcd_trusted_proxies filter (see For developers).', 'honeill-visitor-country-detection'),
            __('The country is wrong for one person', 'honeill-visitor-country-detection') => __('They may be using a VPN or a mobile network that routes through another country, and no IP database is perfect. Use the country to choose what to show, never to decide who is allowed in.', 'honeill-visitor-country-detection'),
            __('The database disappeared', 'honeill-visitor-country-detection') => __('It is deleted when the plugin is deactivated, when the licence key is removed and when it is more than 30 days out of date, as MaxMind\'s licence requires. With a key saved it downloads again by itself, usually within a day, or straight away when you click "Update database now".', 'honeill-visitor-country-detection'),
            __('"That doesn\'t look like a MaxMind account ID and licence key"', 'honeill-visitor-country-detection') => __('Your browser or password manager probably filled the boxes with a saved login. Clear both and paste the details from your MaxMind account.', 'honeill-visitor-country-detection'),
            __('"zlib extension: Missing" or "Reader library: Missing"', 'honeill-visitor-country-detection') => __('Ask your host to enable PHP\'s zlib extension. If the reader library is missing, the plugin\'s files are incomplete: install the plugin again. If you delete it first, you\'ll need to enter your MaxMind details again.', 'honeill-visitor-country-detection'),
        )),
    );

    $sections['privacy'] = array(
        'title' => __('Privacy and your data', 'honeill-visitor-country-detection'),
        'html' => '<p>' . esc_html__('A visitor\'s IP address is looked up on your own server, in the database file. It is never stored, logged or sent to anyone, MaxMind included. When your site is behind Cloudflare, the country Cloudflare reports is used instead.', 'honeill-visitor-country-detection') . '</p>'
            . '<p>' . esc_html__('To download the database, the plugin contacts MaxMind: when you save your key or click "Update database now", then weekly, and when a key is saved but the database is missing. Each request carries your MaxMind account ID and licence key and nothing about your visitors.', 'honeill-visitor-country-detection') . '</p>'
            . '<p>' . esc_html__('An IP address is personal data even when it is only used for a lookup, so suggested wording for your privacy policy is under Settings → Privacy → Policy Guide.', 'honeill-visitor-country-detection') . '</p>'
            . honeill_vcd_help_statistics()
            . '<p>' . esc_html__('Deleting the plugin removes the database, the licence key, its settings and its log. This product includes GeoLite2 Data created by MaxMind, available from https://www.maxmind.com.', 'honeill-visitor-country-detection') . '</p>',
    );

    $sections['developers'] = array(
        'title' => __('For developers', 'honeill-visitor-country-detection'),
        'html' => '<h3>' . esc_html__('In a theme or plugin', 'honeill-visitor-country-detection') . '</h3>'
            . '<p>' . esc_html__('Ask through filters, so your code keeps working when the plugin is switched off: you just get the fallback you passed in.', 'honeill-visitor-country-detection') . '</p>'
            . honeill_vcd_help_code("// 'GB', 'EU' and true or false; '' when the country can't be worked out\n\$country = apply_filters( 'honeill_vcd_country_code', '' );\n\$continent = apply_filters( 'honeill_vcd_continent_code', '' );\n\$in_eu = apply_filters( 'honeill_vcd_in_eu', false );\n\nif ( 'GB' === \$country ) {\n    // the visitor is in the United Kingdom\n}")
            . '<p>' . esc_html__('Ask on the plugins_loaded hook or later, as a theme always does. Any earlier, while plugins are still loading, every visitor\'s country is unknown.', 'honeill-visitor-country-detection') . '</p>'
            . '<p>' . esc_html__('The names used before version 1.10.0 (honeill_visitor_country_detection_…) still work, but are deprecated: move to the honeill_vcd_ names when you next touch the code.', 'honeill-visitor-country-detection') . '</p>'
            . '<h3>' . esc_html__('From JavaScript', 'honeill-visitor-country-detection') . '</h3>'
            . '<p>' . esc_html__('The REST route returns the caller\'s own country and is never cached, so it is safe on page-cached sites.', 'honeill-visitor-country-detection') . '</p>'
            . honeill_vcd_help_code('GET ' . rest_url('honeill-visitor-country-detection/v1/country') . "\n\u{2192} { \"country\": \"GB\", \"continent\": \"EU\", \"in_eu\": false }")
            . '<h3>' . esc_html__('Functions', 'honeill-visitor-country-detection') . '</h3>'
            . honeill_vcd_help_terms(array(
                'honeill_vcd_visitor()' => __('Country, continent and EU membership for the current visitor, cached for the request.', 'honeill-visitor-country-detection'),
                'honeill_vcd_lookup( $ip )' => __('The same for any IP address.', 'honeill-visitor-country-detection'),
                'honeill_vcd_client_ip()' => __('The visitor\'s IP address after proxies and Cloudflare are accounted for.', 'honeill-visitor-country-detection'),
                'honeill_vcd_reader()' => __('The open MaxMind reader, or false, for reading other fields from the database.', 'honeill-visitor-country-detection'),
                'honeill_vcd_db_age_days()' => __('How old the installed database is, or null when there isn\'t one.', 'honeill-visitor-country-detection'),
            ), true)
            . '<h3>' . esc_html__('Hooks', 'honeill-visitor-country-detection') . '</h3>'
            . honeill_vcd_help_terms(array(
                'honeill_vcd_trusted_proxies' => __('Filter: add the address ranges (CIDR) of your own CDN or load balancer, so the visitor behind it is found.', 'honeill-visitor-country-detection'),
                'honeill_vcd_client_ip' => __('Filter: replace the detected visitor IP address.', 'honeill-visitor-country-detection'),
                'honeill_vcd_prevent_page_cache' => __('Filter: override the page-cache switch below.', 'honeill-visitor-country-detection'),
                'honeill_vcd_edition' => __('Filter: "GeoLite2-Country" (the default) or "GeoLite2-City". Add-ons use it to ask for the bigger database.', 'honeill-visitor-country-detection'),
                'honeill_vcd_settings_tabs, honeill_vcd_settings_tab_{slug}' => __('Filter and action: add a tab to this screen and print its content.', 'honeill-visitor-country-detection'),
                'honeill_vcd_help_sections' => __('Filter: add to the sections of this Help tab.', 'honeill-visitor-country-detection'),
            ), true)
            . '<h3>wp-config.php</h3>'
            . '<p>' . esc_html__('Keep the MaxMind details out of the database by defining them. The settings boxes are then replaced by a note.', 'honeill-visitor-country-detection') . '</p>'
            . honeill_vcd_help_code("define( 'HONEILL_VCD_ACCOUNT_ID', '123456' );\ndefine( 'HONEILL_VCD_LICENSE_KEY', 'your-key' );")
            . '<h3>WP-CLI</h3>'
            . honeill_vcd_help_code("wp honeill-country status\nwp honeill-country update\nwp honeill-country lookup 81.2.69.160\nwp honeill-country log\nwp honeill-country log clear")
            . '<p>' . sprintf(
                /* translators: %s: link to the developer documentation. */
                esc_html__('The full reference is in the %s.', 'honeill-visitor-country-detection'),
                '<a href="https://github.com/haydenoneill/honeill-visitor-country-detection#readme">' . esc_html__('developer documentation on GitHub', 'honeill-visitor-country-detection') . '</a>'
            ) . '</p>',
        'after' => 'honeill_vcd_cache_form', // below what add-ons add to this section
    );

    $sections['support'] = array(
        'title' => __('Get help', 'honeill-visitor-country-detection'),
        'html' => honeill_vcd_help_support(add_query_arg('tab', 'logs', $settings)),
    );

    return (array) apply_filters('honeill_vcd_help_sections', $sections);
}

/** The one developer switch: saved by honeill_vcd_handle_cache() in includes/settings.php. */
function honeill_vcd_cache_form() {
    if (!current_user_can('manage_options')) {
        return;
    }
    echo '<h3>' . esc_html__('Page caches', 'honeill-visitor-country-detection') . '</h3>';
    echo '<p>' . esc_html__('If a page cache stores a page that reads the country in PHP, every visitor sees the first visitor\'s result. Read the country from JavaScript instead, or turn this on.', 'honeill-visitor-country-detection') . '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    honeill_vcd_nonce_field('honeill_vcd_cache');
    echo '<input type="hidden" name="action" value="honeill_vcd_cache">';
    echo '<p><label><input type="checkbox" name="no_page_cache" value="1"' . checked(honeill_vcd_prevents_page_cache(), true, false) . ' aria-describedby="honeill-vcd-cache-help"> ' . esc_html__('Stop pages that read the country in PHP from being page-cached', 'honeill-visitor-country-detection') . '</label></p>';
    echo '<p class="description" id="honeill-vcd-cache-help">' . esc_html__('Off by default. Turn it on if your theme shows different content by country in PHP on pages a page cache stores. Those pages are then built for every visit (slower, but always right). A CDN in front of the site goes by a page\'s headers, and those can only be sent before the page begins: there, read the country before anything is printed, or use the REST route. Not needed for the REST route or for the City add-on\'s blocks and shortcode, which are always safe.', 'honeill-visitor-country-detection') . '</p>';
    submit_button(__('Save', 'honeill-visitor-country-detection'), 'secondary', '', false);
    echo '</form>';
}
