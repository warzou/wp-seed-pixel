<?php
declare(strict_types=1);

$root = getenv('PIXEL_MANAGED_LAB');
$phase = $argv[1] ?? '';
if (!$root || !preg_match('~^/tmp/pixel-managed\.[A-Za-z0-9]+$~D', $root) || realpath($root) !== $root
    || @file_get_contents($root . '/sandbox.marker') !== "pixel-managed-local-only\n"
    || !in_array($phase, array('seed', 'install', 'managed', 'revoke', 'rollback', 'restored'), true)) {
    throw new RuntimeException('A disposable Pixel release lab is required');
}
if ($phase === 'seed') { define('WP_INSTALLING', true); }
if ($phase === 'revoke') { define('WP_SEED_PIXEL_ALLOW_AUTOMATIC_UPDATES', true); }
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
add_filter('pre_wp_mail', '__return_true');
$checks = array();
function expect($pass, string $label): void {
    global $checks;
    if (!$pass) { throw new RuntimeException($label); }
    $checks[] = $label;
}
function tree_hashes(string $folder): array {
    if (!is_dir($folder)) { return array(); }
    $hashes = array();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        $hashes[substr($file->getPathname(), strlen($folder) + 1)] = hash_file('sha256', $file->getPathname());
    }
    ksort($hashes);
    return $hashes;
}
function verify_code(string $path): void {
    $zip = new ZipArchive();
    expect($zip->open($path, ZipArchive::RDONLY) === true, 'verified archive can be read');
    $files = array();
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $name = $zip->getNameIndex($i);
        if (substr($name, -1) !== '/') {
            $files[substr($name, strlen('wp-seed-pixel/'))] = hash('sha256', $zip->getFromIndex($i));
        }
    }
    $zip->close();
    ksort($files);
    expect(tree_hashes(WP_PLUGIN_DIR . '/wp-seed-pixel') === $files, 'all installed bytes match the archive');
}
function snapshot(): array {
    global $wpdb, $root;
    $data = array();
    foreach (array('jobs', 'items') as $kind) {
        $data[$kind] = $wpdb->get_results('SELECT * FROM ' . WP_Seed_Pixel_Job_Store::table($kind) . ' ORDER BY id', ARRAY_A);
    }
    $data['options'] = $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options}
        WHERE option_name LIKE 'wp_seed_pixel_%' OR option_name IN ('auto_update_plugins', 'active_plugins') ORDER BY option_name", ARRAY_A);
    $data['posts'] = $wpdb->get_results("SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A);
    $data['postmeta'] = $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A);
    $data['media_files'] = tree_hashes($root . '/wordpress/wp-content/uploads');
    $data['recovery_files'] = tree_hashes($root . '/recovery');
    return $data;
}
function reply(string $body = '', array $headers = array(), int $code = 200): array {
    return array('response' => array('code' => $code), 'body' => $body, 'headers' => $headers, 'cookies' => array());
}
$id = 'wp-seed-pixel/wp-seed-pixel.php';
$stable = 'https://raw.githubusercontent.com/warzou/wp-seed-pixel/main/updates/stable.json';
$managed = 'https://raw.githubusercontent.com/warzou/wp-seed-pixel/main/updates/managed.json';
$legacy_manifest = json_decode(file_get_contents(dirname(__DIR__) . '/updates/stable.json'), true, 32, JSON_THROW_ON_ERROR);
$candidate = $root . '/candidate.zip';
$official = $root . '/official.zip';
$manifest = json_decode(file_get_contents($root . '/managed.json'), true, 32, JSON_THROW_ON_ERROR);
$served = $manifest;
$future = $manifest;
$future['version'] = '0.8.2';
$future['package'] = str_replace('0.8.1', '0.8.2', $future['package']);
$future['notes_url'] = str_replace('0.8.1', '0.8.2', $future['notes_url']);
$future['sha256'] = hash_file('sha256', $root . '/future.zip');
$requests = array();
$transfers = 0;
$revoke_during_transfer = false;
add_filter('pre_http_request', static function ($pre, $args, $url) use (
    $root, $managed, $stable, $legacy_manifest, &$served, $future, &$requests, &$transfers, &$revoke_during_transfer, $wpdb
) {
    $requests[] = $url;
    if ($url === $stable) { return reply(wp_json_encode($legacy_manifest)); }
    if ($url === $managed) { return reply(wp_json_encode($served)); }
    $github_release = 'https://api.github.com/repos/warzou/wp-seed-pixel/releases/tags/v';
    if (in_array($url, array($github_release . $served['version'], $github_release . $legacy_manifest['version']), true)) {
        $release = $url === $github_release . $legacy_manifest['version'] ? $legacy_manifest : $served;
        return reply(wp_json_encode(array('tag_name' => 'v' . $release['version'], 'draft' => false, 'prerelease' => false,
            'published_at' => $release['released'] . 'T12:00:00Z', 'assets' => array(array(
                'name' => basename($release['package']), 'state' => 'uploaded', 'browser_download_url' => $release['package'],
                'size' => $release === $legacy_manifest ? 1 : filesize($root . ($release['version'] === '0.8.2' ? '/future.zip' : '/candidate.zip')),
                'digest' => 'sha256:' . $release['sha256'],
            )))));
    }
    if (str_starts_with($url, 'https://api.wordpress.org/plugins/update-check/')) {
        return reply('{"plugins":{},"no_update":{},"translations":[]}');
    }
    if ($url === $future['package']) {
        return reply('', array('location' => 'https://release-assets.githubusercontent.com/github-production-release-asset/123/pixel-fixture'), 302);
    }
    if ($url === 'https://release-assets.githubusercontent.com/github-production-release-asset/123/pixel-fixture' && !empty($args['stream'])) {
        ++$transfers;
        if (!copy($root . '/future.zip', $args['filename'])) { throw new RuntimeException('Fixture transfer failed'); }
        if ($revoke_during_transfer) {
            // Mimic a second request changing SQL while WordPress still caches this request's opt-in.
            $saved = $wpdb->update($wpdb->options, array('option_value' => serialize(array('example/example.php'))),
                array('option_name' => 'auto_update_plugins'));
            if ($saved !== 1 || !in_array('wp-seed-pixel/wp-seed-pixel.php', get_site_option('auto_update_plugins'), true)) {
                throw new RuntimeException('Fixture did not create a stale opt-in cache');
            }
        }
        return reply();
    }
    return new WP_Error('pixel_lab_network_denied');
}, PHP_INT_MAX, 3);

if ($phase === 'seed') {
    expect(!is_blog_installed(), 'new isolated database');
    wp_install('Pixel stable migration lab', 'pixel-lab', 'pixel-lab@example.invalid', false, '', wp_generate_password(36));
    wp_set_current_user(1);
    expect(null === activate_plugin($id), 'activate exact 0.8.0 baseline');
    expect(WP_Seed_Pixel_Job_Store::install() === true, 'create baseline job schema');
    $asset = wp_upload_bits('pixel-witness.png', null, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR42mNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==', true));
    expect(empty($asset['error']), 'local PNG witness');
    $attachment = wp_insert_attachment(array('post_title' => 'Pixel witness', 'post_status' => 'inherit', 'post_mime_type' => 'image/png'), $asset['file'], 0, true);
    expect(is_int($attachment) && $attachment > 0, 'attachment row created');
    wp_update_attachment_metadata($attachment, array('width' => 1, 'height' => 1, 'file' => _wp_relative_upload_path($asset['file']), 'sizes' => array()));
    $jobs = WP_Seed_Pixel_Job_Store::table('jobs');
    expect($wpdb->insert($jobs, array('kind' => 'replace', 'status' => 'completed', 'actor' => 1, 'created' => time())) === 1, 'historical job fixture');
    expect($wpdb->insert(WP_Seed_Pixel_Job_Store::table('items'), array('job_id' => $wpdb->insert_id, 'kind' => 'operation',
        'item_key' => 'fixture', 'attachment_id' => $attachment, 'stage' => 'retained', 'data' => '{}', 'journal' => '{"witness":true}')) === 1, 'retained job item fixture');
    mkdir($root . '/recovery/item-1', 0700);
    expect(copy($asset['file'], $root . '/recovery/item-1/original.png'), 'private original witness');
    file_put_contents($root . '/recovery/item-1/journal.json', '{"witness":true}');
    update_option('wp_seed_pixel_settings', array('automatic' => true, 'preset' => 'balanced'), false);
    update_option('wp_seed_pixel_future_uploads', array('mode' => 'off'), false);
    update_option('wp_seed_pixel_metadata_uploads', array('enabled' => false, 'actor_id' => 1, 'cutoff_id' => $attachment, 'generation' => str_repeat('a', 48)), false);
    update_site_option('auto_update_plugins', array('example/example.php'));
    verify_code($official);
    file_put_contents($root . '/snapshot.json', wp_json_encode(snapshot()));
} else {
    wp_set_current_user(1);
    $before = json_decode(file_get_contents($root . '/snapshot.json'), true, 64, JSON_THROW_ON_ERROR);
    $legacy = in_array($phase, array('install', 'restored'), true);
    expect(is_plugin_active($id) && WP_SEED_PIXEL_VERSION === ($legacy ? '0.8.0' : '0.8.1'), 'expected active runtime in a new request');
    expect(WP_SEED_PIXEL_ENGINE_VERSION === '0.3.1' && snapshot() === $before, 'settings, jobs/items, SQL media, files, recoveries and preferences unchanged');
    $check_updates = static function () {
        delete_site_transient('update_plugins');
        wp_update_plugins();
        return get_site_transient('update_plugins');
    };
    $upgrader = new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin());
    switch ($phase) {
        case 'install':
        case 'restored':
            expect(WP_Seed_Pixel_Updater::endpoint() === $stable, 'actual 0.8.0 uses legacy feed');
            expect((WP_Seed_Pixel_Updater::manifest(true)['version'] ?? '') === '0.7.0', 'fresh legacy manifest still announces 0.7.0');
            $offers = $check_updates();
            expect(in_array($stable, $requests, true) && !in_array($managed, $requests, true) && empty($offers->response[$id]), '0.8.0 does not discover 0.8.1');
            verify_code($official);
            if ($phase === 'restored') { break; }
            expect(hash_file('sha256', $candidate) === $manifest['sha256'] && WP_Seed_Pixel_Updater::archive($candidate, $manifest) === true, 'old verifier accepts the pinned 0.8.1 ZIP');
            expect($upgrader->install($candidate, array('overwrite_package' => true)) === true, 'native upload replacement 0.8.0 to 0.8.1');
            if (!is_plugin_active($id)) { expect(null === activate_plugin($id), 'standard reactivation after upload'); }
            verify_code($candidate);
            break;
        case 'managed':
            verify_code($candidate);
            expect(WP_Seed_Pixel_Updater::endpoint() === $managed, 'installed 0.8.1 uses only the managed channel by default');
            $current = $check_updates();
            expect(empty($current->response[$id]) && ($current->no_update[$id]->new_version ?? '') === '0.8.1', 'managed 0.8.1 correctly reports current version');
            $served = $future;
            expect(WP_Seed_Pixel_Updater::manifest(true) === $future, 'newer release metadata and digest accepted');
            $updates = $check_updates();
            $offer = $updates->response[$id] ?? null;
            expect(($offer->new_version ?? '') === '0.8.2' && !in_array($stable, $requests, true), 'future offer is visible in the native WordPress list');
            $force = static function ($value, $item) use ($id) { return ($item->plugin ?? '') === $id ? true : $value; };
            add_filter('auto_update_plugin', $force, 20, 2);
            expect((new WP_Automatic_Updater())->should_update('plugin', $offer, WP_PLUGIN_DIR) === false, 'WordPress filter alone cannot authorize automatic updates');
            remove_filter('auto_update_plugin', $force, 20);
            $extra = array('plugin' => $id, 'action' => 'update', 'type' => 'plugin');
            $package = $upgrader->download_package($future['package'], false, $extra);
            expect(is_string($package) && hash_file('sha256', $package) === $future['sha256'], 'interactive Ajax updater downloads and verifies the future offer');
            unlink($package);
            $automatic = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
            $blocked = $automatic->download_package($future['package'], false, $extra);
            expect(is_wp_error($blocked) && $blocked->get_error_code() === 'pixel_update_manual_only' && $transfers === 1, 'background download refused without consent');
            break;
        case 'revoke':
            $served = $future;
            $check_updates();
            update_site_option('auto_update_plugins', array('example/example.php', $id));
            expect(in_array($id, get_site_option('auto_update_plugins'), true), 'native preference selected in the disposable fixture');
            $revoke_during_transfer = true;
            $error = null;
            add_filter('upgrader_pre_install', static function ($result) use (&$error) {
                $error = is_wp_error($result) ? $result->get_error_code() : null;
                return $result;
            }, PHP_INT_MAX);
            $automatic = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
            $result = $automatic->upgrade($id, array('clear_update_cache' => false));
            expect($result !== true && $error === 'pixel_update_manual_only' && $transfers === 1, 'revocation after download and before replacement is enforced despite a stale cache');
            verify_code($candidate);
            break;
        case 'rollback':
            expect($upgrader->install($official, array('overwrite_package' => true)) === true, 'native rollback to original 0.8.0 ZIP');
            if (!is_plugin_active($id)) { expect(null === activate_plugin($id), 'standard reactivation after rollback'); }
            verify_code($official);
            break;
    }
    expect(snapshot() === $before, 'post-operation data and update preferences match baseline exactly');
}
echo wp_json_encode(array('phase' => $phase, 'wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION, 'checks' => $checks), JSON_PRETTY_PRINT) . "\n";
