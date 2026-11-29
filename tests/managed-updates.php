<?php
declare(strict_types=1);

$root = getenv('PIXEL_MANAGED_LAB');
$mode = $argv[1] ?? '';
if (!$root || !preg_match('~^/tmp/pixel-managed\.[A-Za-z0-9]+$~D', $root) || realpath($root) !== $root
    || @file_get_contents($root . '/sandbox.marker') !== "pixel-managed-local-only\n"
    || !in_array($mode, array('bootstrap', 'legacy', 'manual', 'consent'), true)) {
    throw new RuntimeException('A disposable Pixel distribution lab is required');
}
if ($mode === 'consent') { define('WP_SEED_PIXEL_ALLOW_AUTOMATIC_UPDATES', true); }
if ($mode === 'bootstrap') { define('WP_INSTALLING', true); }
require $root . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/update.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
global $wpdb;
if (DB_NAME !== 'pixel_managed_test' || DB_HOST !== 'localhost:' . $root . '/mysql.sock'
    || $wpdb->prefix !== 'pixel_lab_' || WP_HOME !== 'http://pixel-managed.test') {
    throw new RuntimeException('Local lab identity mismatch');
}
$checks = array();
function expect($pass, string $label): void {
    global $checks;
    if (!$pass) { throw new RuntimeException($label); }
    $checks[] = $label;
}
function reply(string $body = ''): array {
    return array('response' => array('code' => 200), 'body' => $body, 'headers' => array(), 'cookies' => array());
}
function runtime_hashes(string $folder): array {
    $hashes = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        $hashes[substr($file->getPathname(), strlen($folder) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($hashes);
    return $hashes;
}

add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', static function () { return new WP_Error('pixel_test_external_blocked'); }, PHP_INT_MAX - 1);
$id = 'wp-seed-pixel/wp-seed-pixel.php';
if ($mode === 'bootstrap') {
    expect(!is_blog_installed(), 'new synthetic database');
    wp_install('Pixel managed update test', 'pixel-test', 'pixel-test@example.invalid', false, '', wp_generate_password(36));
    wp_set_current_user(1);
    expect(null === activate_plugin($id), 'activate only the local fixture');
    expect(WP_Seed_Pixel_Job_Store::install() === true, 'Pixel synthetic job schema');
    echo wp_json_encode($checks) . "\n";
    exit;
}

wp_set_current_user(1);
expect(is_plugin_active($id) && WP_SEED_PIXEL_VERSION === '0.7.0', 'older client fixture loaded');
$manifest = array(
    'schema' => 1, 'slug' => 'wp-seed-pixel', 'channel' => 'stable', 'version' => '0.8.0',
    'requires' => '6.6', 'tested' => '7.1', 'requires_php' => '8.1',
    'package' => 'https://github.com/warzou/wp-seed-pixel/releases/download/v0.8.0/wp-seed-pixel-0.8.0.zip',
    'sha256' => 'a9ca63e36c2ae260c5e2c7a6c74abb32ba926d4c07a7e54c274c18ddeb25aa69',
    'released' => '2026-11-28', 'notes_url' => 'https://github.com/warzou/wp-seed-pixel/releases/tag/v0.8.0',
);
$approved = $root . '/official.zip';
expect(hash_file('sha256', $approved) === $manifest['sha256'], 'approved ZIP SHA-256');
$release = array('draft' => false, 'prerelease' => false, 'tag_name' => 'v0.8.0', 'published_at' => '2026-11-28T14:22:51Z',
    'assets' => array(array('name' => 'wp-seed-pixel-0.8.0.zip', 'state' => 'uploaded',
        'size' => filesize($approved), 'browser_download_url' => $manifest['package'])));
$transport = 'valid';
$package_reads = 0;
add_filter('pre_http_request', static function ($result, $args, $url) use (&$manifest, $release, $approved, &$transport, &$package_reads) {
    if ($url === WP_Seed_Pixel_Updater::OFFICIAL_MANIFEST) { return reply(wp_json_encode($manifest)); }
    if ($url === 'https://api.github.com/repos/warzou/wp-seed-pixel/releases/tags/v0.8.0') { return reply(wp_json_encode($release)); }
    if (str_starts_with($url, 'https://api.wordpress.org/plugins/update-check/')) {
        return reply('{"plugins":{},"no_update":{},"translations":[]}');
    }
    if ($url === $manifest['package'] && !empty($args['stream'])) {
        ++$package_reads;
        file_put_contents($args['filename'], $transport === 'valid' ? file_get_contents($approved) : 'corrupt fixture');
        return reply();
    }
    return $result;
}, PHP_INT_MAX, 3);
if ($mode === 'legacy') {
    $legacy = WP_Seed_Pixel_Updater::OFFICIAL_MANIFEST;
    expect(str_ends_with($legacy, '/stable.json'), 'released 0.7.0 polls only the legacy feed');
    $managed = str_replace('/stable.json', '/managed.json', $legacy);
    expect(WP_Seed_Pixel_Updater::validate($manifest, $managed) === false, 'released legacy adapter rejects the managed URL');
    expect(WP_Seed_Pixel_Updater::validate($manifest + array('manual_only' => true), $legacy) === false, 'released legacy adapter rejects a new manual-only field');
    delete_site_transient('update_plugins');
    wp_update_plugins();
    $entry = get_site_transient('update_plugins')->response[$id] ?? null;
    expect($entry && $entry->package === $manifest['package'], 'legacy WordPress gets an installable offer when its feed advances');
    $updater = new WP_Automatic_Updater();
    update_site_option('auto_update_plugins', array());
    expect($updater->should_update('plugin', $entry, WP_PLUGIN_DIR) === false, 'legacy native preference off');
    update_site_option('auto_update_plugins', array($id));
    expect($updater->should_update('plugin', $entry, WP_PLUGIN_DIR) === true, 'legacy native preference can install without a manual click');
    update_site_option('auto_update_plugins', array());
    add_filter('auto_update_plugin', static function ($value, $item) use ($id) { return ($item->plugin ?? '') === $id ? true : $value; }, 20, 2);
    expect($updater->should_update('plugin', $entry, WP_PLUGIN_DIR) === true, 'legacy forcing filter can install without a manual click');
    expect($package_reads === 0, 'legacy test does not download or install anything');
    echo wp_json_encode($checks, JSON_PRETTY_PRINT) . "\n";
    exit;
}
expect(WP_Seed_Pixel_Updater::endpoint() === WP_Seed_Pixel_Updater::OFFICIAL_MANIFEST
    && str_ends_with(WP_Seed_Pixel_Updater::OFFICIAL_MANIFEST, '/managed.json'), 'versioned clients use the independent managed feed');
expect(WP_Seed_Pixel_Updater::validate($manifest, WP_Seed_Pixel_Updater::LEGACY_OFFICIAL_MANIFEST) === $manifest, 'explicit legacy URL remains supported');
$unknown = $manifest + array('manual_only' => true);
expect(WP_Seed_Pixel_Updater::validate($unknown, WP_Seed_Pixel_Updater::OFFICIAL_MANIFEST) === false, 'schema rejects undocumented flags');

delete_site_transient('update_plugins');
wp_update_plugins();
$offer = get_site_transient('update_plugins')->response[$id] ?? null;
expect($offer && $offer->new_version === '0.8.0' && $offer->package === $manifest['package'], 'WordPress detects the managed offer for manual use');
$data = array('UpdateURI' => WP_Seed_Pixel_Updater::UPDATE_URI, 'Version' => '0.8.0');
expect(WP_Seed_Pixel_Updater::native(false, $data, $id, array())['package'] === '', 'up-to-date client has no package to install');
foreach (array('requires', 'requires_php') as $field) {
    $previous = $manifest[$field];
    $manifest[$field] = '99.0';
    WP_Seed_Pixel_Updater::manifest(true);
    expect(WP_Seed_Pixel_Updater::native(false, $data, $id, array()) === false, $field . ' compatibility refusal');
    $manifest[$field] = $previous;
}
WP_Seed_Pixel_Updater::manifest(true);

$updater = new WP_Automatic_Updater();
update_site_option('auto_update_plugins', array());
expect($updater->should_update('plugin', $offer, WP_PLUGIN_DIR) === false, 'native core preference off');
$allowed = $mode === 'consent';
expect(wp_is_auto_update_forced_for_item('plugin', null, $offer) === ($allowed ? null : false),
    'Plugins screen keeps its toggle after config consent and shows a veto otherwise');
update_site_option('auto_update_plugins', array($id));
$data['Version'] = '0.7.0';
$fresh = (object) WP_Seed_Pixel_Updater::native(false, $data, $id, array());
$fresh->plugin = $id;
$fresh->new_version = $fresh->version;
expect($updater->should_update('plugin', $fresh, WP_PLUGIN_DIR) === $allowed, 'WordPress preference requires explicit Pixel consent');
$force = static function ($value, $item) use ($id) { return ($item->plugin ?? '') === $id ? true : $value; };
add_filter('auto_update_plugin', $force, 20, 2);
expect($updater->should_update('plugin', $fresh, WP_PLUGIN_DIR) === $allowed, 'ordinary forcing filter respects Pixel consent');
remove_filter('auto_update_plugin', $force, 20);
if ($allowed) {
    $file = WP_Seed_Pixel_Updater::download(false, $manifest['package'], new Plugin_Upgrader(new Automatic_Upgrader_Skin()), array('plugin' => $id));
    expect(is_string($file) && hash_file('sha256', $file) === $manifest['sha256'], 'dual consent permits verified native download');
    if (is_string($file)) { unlink($file); }
    update_site_option('auto_update_plugins', array());
    $reads = $package_reads;
    $revoked = WP_Seed_Pixel_Updater::download(false, $manifest['package'], new Plugin_Upgrader(new Automatic_Upgrader_Skin()), array('plugin' => $id));
    expect(is_wp_error($revoked) && $revoked->get_error_code() === 'pixel_update_manual_only'
        && $package_reads === $reads, 'turning off the WordPress preference revokes consent before download');
    echo wp_json_encode($checks, JSON_PRETTY_PRINT) . "\n";
    exit;
}

// Reproduce a filter registered later at the same priority as the Pixel veto.
add_filter('auto_update_plugin', $force, PHP_INT_MAX, 2);
expect($updater->should_update('plugin', $fresh, WP_PLUGIN_DIR) === true, 'late filter can override the core decision');
$auto = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
$before = runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel');
$last_download_error = null;
add_filter('upgrader_pre_download', static function ($reply, $package, $upgrader, $extra) use (&$last_download_error, $id) {
    if (($extra['plugin'] ?? '') === $id) {
        $last_download_error = is_wp_error($reply) ? $reply->get_error_code() : null;
    }
    return $reply;
}, PHP_INT_MAX, 4);
$auto_result = $auto->upgrade($id, array('clear_update_cache' => false));
expect($auto_result !== true && $last_download_error === 'pixel_update_manual_only'
    && $package_reads === 0 && runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $before,
    'late opt-in fails before download or replacement (' . ($last_download_error ?? 'no download hook') . ')');
remove_filter('auto_update_plugin', $force, PHP_INT_MAX);

$manual = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
$restore_offer = static function () use ($id, $offer) {
    set_site_transient('update_plugins', (object) array(
        'last_checked' => time(), 'checked' => array($id => '0.7.0'), 'response' => array($id => $offer)
    ));
};
$restore_offer();
$transport = 'corrupt';
$bad = $manual->upgrade($id, array('clear_update_cache' => false));
expect($bad !== true && $last_download_error === 'pixel_update_integrity'
    && runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $before,
    'corrupt package leaves active code intact (' . ($last_download_error ?? 'no download hook') . ')');
$transport = 'valid';
$original_sha = $manifest['sha256'];
$manifest['sha256'] = str_repeat('0', 64);
$restore_offer();
$bad = $manual->upgrade($id, array('clear_update_cache' => false));
expect($bad !== true && $last_download_error === 'pixel_update_integrity', 'incorrect manifest digest rejected');
$manifest['sha256'] = $original_sha;

$jobs = WP_Seed_Pixel_Job_Store::table('jobs');
expect($wpdb->insert($jobs, array('kind' => 'replace', 'status' => 'running', 'actor' => 1, 'created' => time())) === 1, 'synthetic running job exists');
$job = (int) $wpdb->insert_id;
$manual = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
$restore_offer();
$busy = $manual->upgrade($id, array('clear_update_cache' => false));
expect($busy !== true && $manual->skin->get_errors()->get_error_code() === 'pixel_update_jobs_active'
    && runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $before, 'job guard blocks manual replacement');
expect($wpdb->update($jobs, array('status' => 'completed'), array('id' => $job)) === 1, 'fixture job completed');
file_put_contents($root . '/recovery/witness', 'synthetic retained original');
$uploads = wp_upload_dir();
expect(!$uploads['error'], 'local media directory is available');
$media = $uploads['path'] . '/pixel-fixture.jpg';
file_put_contents($media, 'synthetic media bytes');
$items = WP_Seed_Pixel_Job_Store::table('items');
$snapshot = static function () use ($wpdb, $jobs, $items, $root, $media) {
    return array(
        $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'wp_seed_pixel_%' ORDER BY option_name", ARRAY_A),
        $wpdb->get_results("SELECT * FROM $jobs ORDER BY id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM $items ORDER BY id", ARRAY_A),
        hash_file('sha256', $media), hash_file('sha256', $root . '/recovery/witness')
    );
};
$state = $snapshot();
$manual = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
$restore_offer();
expect($manual->upgrade($id, array('clear_update_cache' => false)) === true, 'native manual update succeeds from managed feed');
$zip = new ZipArchive();
expect($zip->open($approved, ZipArchive::RDONLY) === true, 'read exact official archive for comparison');
$expected = array();
for ($i = 0; $i < $zip->numFiles; ++$i) {
    $name = $zip->getNameIndex($i);
    if (substr($name, -1) !== '/') {
        $expected[substr($name, strlen('wp-seed-pixel/'))] = hash('sha256', $zip->getFromIndex($i));
    }
}
$zip->close();
ksort($expected);
expect(runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $expected && $snapshot() === $state, 'official version installed byte for byte with witnesses preserved');
expect($manual->install($root . '/rollback.zip', array('overwrite_package' => true)) === true, 'native rollback ZIP succeeds');
if (!is_plugin_active($id)) { expect(null === activate_plugin($id), 'runtime reactivated after rollback'); }
expect(is_plugin_active($id) && runtime_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $before
    && $snapshot() === $state, 'exact code and data restored by rollback');
echo wp_json_encode($checks, JSON_PRETTY_PRINT) . "\n";
