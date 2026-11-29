<?php
defined('ABSPATH') || exit;

/** Verified updates use the core upgrader; this adapter never changes media or policy. */
final class WP_Seed_Pixel_Updater {
    const ID = 'wp-seed-pixel/wp-seed-pixel.php';
    const SCHEMA = 1;
    const OFFICIAL_MANIFEST = 'https://raw.githubusercontent.com/warzou/wp-seed-pixel/main/updates/managed.json';
    const LEGACY_OFFICIAL_MANIFEST = 'https://raw.githubusercontent.com/warzou/wp-seed-pixel/main/updates/stable.json';
    const MANIFEST_LIMIT = 16384;
    const PACKAGE_LIMIT = 16777216;
    const UPDATE_URI = 'https://github.com/warzou/wp-seed-pixel';
    private static $update_lock = null;
    private static $background_package = false;

    public static function boot() {
        add_filter('update_plugins_github.com', array(__CLASS__, 'native'), 10, 4);
        add_filter('auto_update_plugin', array(__CLASS__, 'background_update_decision'), PHP_INT_MAX, 2);
        add_filter('plugins_api', array(__CLASS__, 'details'), 20, 3);
        add_filter('upgrader_pre_download', array(__CLASS__, 'download'), PHP_INT_MAX, 4);
        add_filter('upgrader_pre_install', array(__CLASS__, 'pre_install'), 10, 2);
        add_action('upgrader_process_complete', array(__CLASS__, 'complete'), 10, 2);
    }

    public static function endpoint() {
        $url = defined('WP_SEED_PIXEL_UPDATE_MANIFEST') ? WP_SEED_PIXEL_UPDATE_MANIFEST : self::OFFICIAL_MANIFEST;
        return self::https($url) ? $url : '';
    }

    private static function official_endpoint($url) {
        return in_array($url, array(self::OFFICIAL_MANIFEST, self::LEGACY_OFFICIAL_MANIFEST), true);
    }

    private static function background_consent_configured() {
        return defined('WP_SEED_PIXEL_ALLOW_AUTOMATIC_UPDATES') && WP_SEED_PIXEL_ALLOW_AUTOMATIC_UPDATES === true;
    }

    private static function background_preference_enabled() {
        return in_array(self::ID, (array) get_site_option('auto_update_plugins', array()), true);
    }

    private static function background_allowed() {
        if (!self::background_consent_configured()) { return false; }
        // WP's request cache can predate a preference change made by another request.
        global $wpdb;
        $name = 'auto_update_plugins';
        if (is_multisite()) {
            $query = $wpdb->prepare("SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s", get_current_network_id(), $name);
        } else {
            $query = $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name);
        }
        $stored = $wpdb->get_var($query);
        if (!is_string($stored) || $wpdb->last_error || !is_serialized($stored)) { return false; }
        $plugins = @unserialize($stored, array('allowed_classes' => false));
        return is_array($plugins) && in_array(self::ID, $plugins, true);
    }

    private static function manual_only() {
        return new WP_Error('pixel_update_manual_only', __('This Pixel update requires a manual installation.', 'wp-seed-pixel'));
    }

    public static function background_update_decision($update, $item) {
        // A null decision is also used by the Plugins screen to render its toggle.
        if (($item->plugin ?? '') === self::ID
            && (!self::background_consent_configured() || ($update !== null && !self::background_preference_enabled()))) {
            return false;
        }
        return $update;
    }

    /** Cache-only presentation: never perform a network request when settings open. */
    public static function source_status() {
        $endpoint = self::endpoint();
        $result = array('configured' => (bool) $endpoint, 'channel' => self::official_endpoint($endpoint) ? 'stable' : 'private', 'state' => 'not_checked', 'version' => '');
        if (!$endpoint) { $result['state'] = 'disabled'; return $result; }
        $cached = get_site_transient('wp_seed_pixel_update_' . substr(hash('sha256', $endpoint), 0, 24));
        if ($cached === false) { return $result; }
        $manifest = is_array($cached) ? self::validate($cached, $endpoint) : false;
        if (!$manifest) { $result['state'] = 'unavailable'; return $result; }
        if ($manifest['channel'] === 'stable' && get_site_transient('wp_seed_pixel_release_' . substr(hash('sha256', $manifest['version'] . $manifest['sha256']), 0, 24)) !== 'published') { return $result; }
        $result['state'] = 'verified'; $result['version'] = $manifest['version']; return $result;
    }

    public static function render_status() {
        if (!current_user_can('manage_options')) { return; }
        $source = self::source_status();
        $labels = array('disabled' => __('Source disabled', 'wp-seed-pixel'), 'not_checked' => __('Not yet verified in this context', 'wp-seed-pixel'),
            'unavailable' => __('Last check unavailable; update refused', 'wp-seed-pixel'), 'verified' => __('Published stable version verified in cache', 'wp-seed-pixel'));
        echo '<h2>' . esc_html__('Plugin updates', 'wp-seed-pixel') . '</h2><p><strong>';
        echo esc_html($source['channel'] === 'stable' ? __('GitHub - official stable releases', 'wp-seed-pixel') : __('Configured private HTTPS distribution', 'wp-seed-pixel')) . '</strong></p><p>';
        echo esc_html($labels[$source['state']]) . ($source['version'] ? ' (' . esc_html($source['version']) . ')' : '') . '</p>';
        echo '<p>' . esc_html__('Opening this panel does not check the network or enable automatic updates.', 'wp-seed-pixel') . '</p>';
        echo '<p><a href="' . esc_url(admin_url('update-core.php')) . '">' . esc_html__('Open WordPress updates', 'wp-seed-pixel') . '</a></p>';
    }

    private static function https($url) {
        if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) { return false; }
        $p = wp_parse_url($url);
        return is_array($p) && ($p['scheme'] ?? '') === 'https' && !empty($p['host'])
            && !isset($p['user'], $p['pass']) && !isset($p['user']) && !isset($p['pass'])
            && !isset($p['fragment']) && !isset($p['query'])
            && (!isset($p['port']) || $p['port'] === 443);
    }

    public static function validate($v, $endpoint) {
        $keys = array('schema', 'slug', 'channel', 'version', 'requires', 'tested', 'requires_php', 'package', 'sha256', 'released', 'notes_url');
        if (!is_array($v) || array_diff(array_keys($v), $keys) || array_diff($keys, array_keys($v))
            || $v['schema'] !== self::SCHEMA || $v['slug'] !== 'wp-seed-pixel'
            || !in_array($v['channel'], array('stable', 'private'), true)) { return false; }
        foreach (array('version', 'requires', 'tested', 'requires_php') as $key) {
            if (!is_string($v[$key]) || !preg_match('/^[0-9]+\.[0-9]+(?:\.[0-9]+)?(?:-(?:alpha|beta|rc|private)\.[0-9]+)?$/D', $v[$key])) { return false; }
        }
        // A private broker is a transport option, not permission to distribute prereleases.
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $v['version'])) { return false; }
        if (!self::https($endpoint) || !self::https($v['package']) || !self::https($v['notes_url'])
            || !preg_match('/\.zip$/D', wp_parse_url($v['package'], PHP_URL_PATH) ?? '')
            || !is_string($v['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $v['sha256'])
            || !is_string($v['released']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v['released'])) { return false; }
        if ($v['channel'] === 'stable') {
            if (!self::official_endpoint($endpoint)
                || $v['package'] !== 'https://github.com/warzou/wp-seed-pixel/releases/download/v' . $v['version'] . '/wp-seed-pixel-' . $v['version'] . '.zip'
                || $v['notes_url'] !== 'https://github.com/warzou/wp-seed-pixel/releases/tag/v' . $v['version']) { return false; }
        } elseif (self::official_endpoint($endpoint)
            || strtolower(wp_parse_url($v['package'], PHP_URL_HOST)) !== strtolower(wp_parse_url($endpoint, PHP_URL_HOST))
            || strtolower(wp_parse_url($v['notes_url'], PHP_URL_HOST)) !== strtolower(wp_parse_url($endpoint, PHP_URL_HOST))) { return false; }
        return $v;
    }

    public static function manifest($fresh = false) {
        $url = self::endpoint();
        if (!$url) { return false; }
        $key = 'wp_seed_pixel_update_' . substr(hash('sha256', $url), 0, 24);
        if (!$fresh && ($cached = get_site_transient($key)) !== false) {
            $m = is_array($cached) ? self::validate($cached, $url) : false;
            return $m && self::published($m, false) ? $m : false;
        }
        // No site URL, user, media, locale or credential is added to this GET.
        $r = wp_safe_remote_get($url, array('timeout' => 10, 'redirection' => 0, 'limit_response_size' => self::MANIFEST_LIMIT + 1,
            'user-agent' => 'WP-Seed-Pixel-Updater/1', 'cookies' => array(), 'headers' => array('Accept-Encoding' => 'identity')));
        $v = false;
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
            $body = wp_remote_retrieve_body($r);
            $length = wp_remote_retrieve_header($r, 'content-length');
            // A valid JSON prefix must not conceal a truncated, oversized response.
            if (is_string($body) && strlen($body) <= self::MANIFEST_LIMIT
                && ($length === '' || (is_scalar($length) && ctype_digit((string) $length) && (int) $length === strlen($body)))) {
                $v = self::validate(json_decode($body, true), $url);
            }
        }
        if ($v && !self::published($v, $fresh)) { $v = false; }
        set_site_transient($key, $v ?: 'unavailable', $v ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS);
        return $v;
    }

    private static function published(array $m, $fresh) {
        if ($m['channel'] === 'private') { return true; } // Explicit same-origin broker asserts publication.
        $key = 'wp_seed_pixel_release_' . substr(hash('sha256', $m['version'] . $m['sha256']), 0, 24);
        if (!$fresh && ($cached = get_site_transient($key)) !== false) { return $cached === 'published'; }
        $url = 'https://api.github.com/repos/warzou/wp-seed-pixel/releases/tags/v' . $m['version'];
        $response = wp_safe_remote_get($url, array('timeout' => 10, 'redirection' => 0, 'limit_response_size' => 65537,
            'cookies' => array(), 'user-agent' => 'WP-Seed-Pixel-Updater/1', 'headers' => array('Accept' => 'application/vnd.github+json')));
        $ok = false;
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = wp_remote_retrieve_body($response);
            $release = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true) : null;
            if (is_array($release) && ($release['draft'] ?? null) === false && ($release['prerelease'] ?? null) === false
                && ($release['tag_name'] ?? '') === 'v' . $m['version'] && !empty($release['published_at'])
                && is_string($release['published_at']) && strtotime($release['published_at']) !== false
                && substr($release['published_at'], 0, 10) === $m['released'] && is_array($release['assets'] ?? null)) {
                $matches = array();
                foreach ($release['assets'] as $asset) {
                    if (!is_array($asset) || ($asset['name'] ?? '') !== 'wp-seed-pixel-' . $m['version'] . '.zip') { continue; }
                    $matches[] = ($asset['browser_download_url'] ?? '') === $m['package']
                        && ($asset['state'] ?? '') === 'uploaded' && is_int($asset['size'] ?? null)
                        && $asset['size'] > 0 && $asset['size'] <= self::PACKAGE_LIMIT
                        && (!isset($asset['digest']) || $asset['digest'] === null || $asset['digest'] === 'sha256:' . $m['sha256']);
                }
                $ok = count($matches) === 1 && $matches[0];
            }
        }
        set_site_transient($key, $ok ? 'published' : 'unavailable', $ok ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS);
        return $ok;
    }

    /** Core constructs the update transient and runs Plugin_Upgrader, not a second installer. */
    public static function native($update, $plugin_data, $plugin_file, $locales) {
        if ($plugin_file !== self::ID || ($plugin_data['UpdateURI'] ?? '') !== self::UPDATE_URI) { return $update; }
        $m = self::manifest();
        if (!$m || version_compare(PHP_VERSION, $m['requires_php'], '<') || version_compare(get_bloginfo('version'), $m['requires'], '<')) { return false; }
        return array('id' => self::UPDATE_URI, 'slug' => 'wp-seed-pixel', 'version' => $m['version'],
            'url' => $m['notes_url'], 'package' => version_compare($m['version'], $plugin_data['Version'] ?? WP_SEED_PIXEL_VERSION, '>') ? $m['package'] : '',
            'requires' => $m['requires'], 'tested' => $m['tested'], 'requires_php' => $m['requires_php'], 'autoupdate' => false,
            'disable_autoupdate' => !self::background_consent_configured());
    }

    public static function pre_install($result, $extra) {
        global $wpdb;
        if (($extra['plugin'] ?? '') !== self::ID || is_wp_error($result)) { return $result; }
        if (self::$background_package && !self::background_allowed()) { return self::manual_only(); }
        if (!self::$update_lock) {
            $lock = WP_Seed_Pixel_Files::lock(0);
            if (is_wp_error($lock)) { return new WP_Error('pixel_update_locked'); }
            self::$update_lock = $lock;
            register_shutdown_function(array(__CLASS__, 'release_lock'));
        }
        if (!WP_Seed_Pixel_Authority::valid(0)) { self::release_lock(); return new WP_Error('pixel_update_locked'); }
        $imports=class_exists('WP_Seed_Pixel_PNG_Import')?WP_Seed_Pixel_PNG_Import::update_pending():false;
        if(is_wp_error($imports)||$imports){self::release_lock();return new WP_Error('pixel_update_jobs_active',__('Finish or recover Pixel operations before updating.','wp-seed-pixel'));}
        if ((int) get_option('wp_seed_pixel_job_schema', 0) === 0) { return $result; }
        if ((int) get_option('wp_seed_pixel_job_schema') !== WP_Seed_Pixel_Job_Store::SCHEMA) { self::release_lock(); return new WP_Error('pixel_update_jobs_unknown'); }
        $busy = $wpdb->get_var('SELECT COUNT(*) FROM ' . WP_Seed_Pixel_Job_Store::table('jobs')
            . " WHERE kind IN ('replace','retire','convert','png_import') AND (status NOT IN ('completed','completed_errors','cancelled') OR lease_until>=" . time() . ')');
        $failed = (bool) $wpdb->last_error;
        $pending = $wpdb->get_var('SELECT COUNT(*) FROM ' . WP_Seed_Pixel_Job_Store::table('items')
            . " WHERE kind='operation' AND (stage IN ('preparing','ready','switch_intent','switched','verified','recovery_required','purge_intent') OR lease_until>=" . time() . ')');
        if ($failed || $wpdb->last_error || $busy === null || $pending === null || (int) $busy || (int) $pending) {
            self::release_lock();
            return new WP_Error('pixel_update_jobs_active', __('Finish or recover Pixel operations before updating.', 'wp-seed-pixel'));
        }
        return $result;
    }

    public static function release_lock() {
        if (self::$update_lock) { WP_Seed_Pixel_Files::unlock(self::$update_lock); self::$update_lock = null; }
    }

    public static function offer($t) {
        if (!is_object($t)) { return $t; }
        unset($t->response[self::ID], $t->no_update[self::ID]);
        $m = self::manifest();
        if (!$m || version_compare(PHP_VERSION, $m['requires_php'], '<')
            || version_compare(get_bloginfo('version'), $m['requires'], '<')) { return $t; }
        $current = $t->checked[self::ID] ?? WP_SEED_PIXEL_VERSION;
        $data = (object) array('slug' => 'wp-seed-pixel', 'plugin' => self::ID, 'new_version' => $m['version'],
            'url' => $m['notes_url'], 'package' => $m['package'], 'requires' => $m['requires'],
            'tested' => $m['tested'], 'requires_php' => $m['requires_php'], 'id' => 'wp-seed-pixel',
            'autoupdate' => false, 'disable_autoupdate' => !self::background_consent_configured());
        if (version_compare($m['version'], $current, '>')) { $t->response[self::ID] = $data; }
        else { $data->package = ''; $t->no_update[self::ID] = $data; }
        return $t;
    }

    public static function details($result, $action, $args) {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'wp-seed-pixel') { return $result; }
        $m = self::manifest();
        if (!$m) { return new WP_Error('pixel_update_unavailable', __('Private update information is unavailable.', 'wp-seed-pixel')); }
        return (object) array('name' => 'WP Seed Pixel', 'slug' => 'wp-seed-pixel', 'version' => $m['version'],
            'requires' => $m['requires'], 'tested' => $m['tested'], 'requires_php' => $m['requires_php'],
            'last_updated' => $m['released'], 'download_link' => $m['package'],
            'sections' => array('description' => esc_html__('Local image optimization and verified recovery.', 'wp-seed-pixel'),
                'changelog' => '<a href="' . esc_url($m['notes_url']) . '">' . esc_html__('Read release notes', 'wp-seed-pixel') . '</a>'));
    }

    public static function archive($file, array $m) {
        if (!class_exists('ZipArchive')) { return new WP_Error('pixel_update_zip', __('ZIP validation is unavailable. Use the verified manual recovery procedure.', 'wp-seed-pixel')); }
        $z = new ZipArchive();
        if ($z->open($file, ZipArchive::CHECKCONS) !== true) { return new WP_Error('pixel_update_zip', __('Invalid update package.', 'wp-seed-pixel')); }
        try {
            if ($z->numFiles < 2 || $z->numFiles > 500) { return new WP_Error('pixel_update_zip'); }
            $seen = array(); $folded = array(); $bytes = 0;
            for ($i = 0; $i < $z->numFiles; ++$i) {
                $s = $z->statIndex($i); $name = $s['name'];
                $opsys = 0; $attr = 0; $z->getExternalAttributesIndex($i, $opsys, $attr);
                if (!preg_match('~^wp-seed-pixel/(?:[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*/?)*$~D', $name)
                    || isset($folded[strtolower($name)]) || (($attr >> 16) & 0170000) === 0120000 || !empty($s['encryption_method'])) { return new WP_Error('pixel_update_zip'); }
                $folded[strtolower($name)] = true;
                $seen[$name] = true; $bytes += $s['size'];
                if (substr($name, -1) !== '/' && !self::package_file(substr($name, strlen('wp-seed-pixel/')))) { return new WP_Error('pixel_update_zip'); }
                if ($bytes > 16 * 1024 * 1024) { return new WP_Error('pixel_update_zip'); }
            }
            $header = $z->getFromName(self::ID);
            if (!is_string($header) || strlen($header) > 65536
                || !preg_match('/^[ \t*]*Plugin Name:\s*WP Seed Pixel\s*$/m', $header)
                || !preg_match('/^[ \t*]*Version:\s*([^\r\n]+)$/m', $header, $match)
                || trim($match[1]) !== $m['version'] || !isset($seen['wp-seed-pixel/includes/class-updater.php'])) { return new WP_Error('pixel_update_identity', __('The package is not the expected Pixel version.', 'wp-seed-pixel')); }
            foreach (array('Requires at least' => 'requires', 'Requires PHP' => 'requires_php') as $label => $key) {
                if (!preg_match('/^[ \t*]*' . preg_quote($label, '/') . ':\s*([^\r\n]+)$/m', $header, $value)
                    || trim($value[1]) !== $m[$key]) { return new WP_Error('pixel_update_identity'); }
            }
            foreach (array('class-quarantine.php', 'class-master-storage.php', 'class-job-store.php', 'class-metadata-graph-transaction.php', 'class-approved-png.php', 'class-approved-png-authorization.php') as $required) {
                if (!isset($seen['wp-seed-pixel/includes/' . $required])) { return new WP_Error('pixel_update_recovery_missing'); }
            }
            return true;
        } finally { $z->close(); }
    }

    private static function package_file($name) {
        if (in_array($name, array('wp-seed-pixel.php', 'uninstall.php', 'README.md', 'readme.txt', 'CHANGELOG.md', 'LICENSE', 'SECURITY.md', 'CONTRIBUTING.md'), true)) { return true; }
        return (bool) preg_match('~^(?:includes/[A-Za-z0-9_-]+\.php|assets/[A-Za-z0-9_./-]+\.(?:css|js)|docs/[A-Za-z0-9_./-]+\.md|languages/[A-Za-z0-9_-]+\.(?:po|mo|pot)|screenshots/[A-Za-z0-9_-]+\.png)$~D', $name);
    }

    public static function download($reply, $package, $upgrader, $extra) {
        if (($extra['plugin'] ?? '') !== self::ID) { return $reply; }
        self::$background_package = false;
        if (is_wp_error($reply)) { return $reply; }
        $skin = $upgrader->skin ?? null;
        // WordPress uses an automatic skin subclass for interactive AJAX updates too.
        $background = $skin instanceof Automatic_Upgrader_Skin && !($skin instanceof WP_Ajax_Upgrader_Skin);
        if ($background && !self::background_allowed()) { return self::manual_only(); }
        $m = self::manifest(true);
        if (!$m || $package !== $m['package'] || !version_compare($m['version'], WP_SEED_PIXEL_VERSION, '>')
            || version_compare(PHP_VERSION, $m['requires_php'], '<')
            || version_compare(get_bloginfo('version'), $m['requires'], '<')) { return new WP_Error('pixel_update_untrusted', __('Update metadata or compatibility could not be verified.', 'wp-seed-pixel')); }
        // Verification happens before core unpacks or removes the old plugin directory.
        if (!function_exists('wp_tempnam')) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
        $file = wp_tempnam('wp-seed-pixel-update.zip');
        if (!$file) { return new WP_Error('pixel_update_temp'); }
        $accepted = false;
        try {
            $r = self::package_request($package, $file, $m['channel'] === 'stable');
            if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 || !is_file($file)
                || filesize($file) > self::PACKAGE_LIMIT
                || !hash_equals($m['sha256'], hash_file('sha256', $file))) { return new WP_Error('pixel_update_integrity', __('Update package integrity check failed. Nothing was installed.', 'wp-seed-pixel')); }
            $ok = self::archive($file, $m);
            if (is_wp_error($ok)) { return $ok; }
            // Carry native background context to upgrader_pre_install, which has no skin argument.
            self::$background_package = $background;
            $accepted = true;
            return $file;
        } finally { if (!$accepted && is_file($file)) { unlink($file); } }
    }

    private static function asset_location($url) {
        if (!is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) { return false; }
        $p = wp_parse_url($url);
        return is_array($p) && ($p['scheme'] ?? '') === 'https'
            && ($p['host'] ?? '') === 'release-assets.githubusercontent.com'
            && !isset($p['user']) && !isset($p['pass']) && !isset($p['fragment'])
            && (!isset($p['port']) || $p['port'] === 443)
            && preg_match('~^/github-production-release-asset/[0-9]+/[A-Za-z0-9-]+$~D', $p['path'] ?? '');
    }

    private static function package_request($url, $file, $official) {
        $args = array('timeout' => 60, 'redirection' => 0, 'stream' => true, 'filename' => $file,
            'limit_response_size' => self::PACKAGE_LIMIT + 1, 'user-agent' => 'WP-Seed-Pixel-Updater/1', 'cookies' => array());
        $r = wp_safe_remote_get($url, $args);
        if ($official && !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 302) {
            $location = wp_remote_retrieve_header($r, 'location');
            if (!self::asset_location($location)) { return new WP_Error('pixel_update_redirect'); }
            // Signed queries exist only in memory; no automatic or third-hop redirects.
            $r = wp_safe_remote_get($location, $args);
        }
        return $r;
    }

    public static function complete($upgrader, $extra) {
        if (($extra['type'] ?? '') !== 'plugin' || ($extra['action'] ?? '') !== 'update'
            || (($extra['plugin'] ?? '') !== self::ID && !in_array(self::ID, $extra['plugins'] ?? array(), true))) { return; }
        self::$background_package = false;
        self::release_lock();
        if (self::endpoint()) { delete_site_transient('wp_seed_pixel_update_' . substr(hash('sha256', self::endpoint()), 0, 24)); }
    }
}
