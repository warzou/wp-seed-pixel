<?php
/**
 * Plugin Name: WP Seed Pixel
 * Description: Local image optimization, storage analysis and verified recovery jobs.
 * Version: 0.8.1
 * Build: 0.8.1
 * Update URI: https://github.com/warzou/wp-seed-pixel
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Author: WP Seed
 * License: GPL-2.0-or-later
 * Text Domain: wp-seed-pixel
 */
defined('ABSPATH') || exit;
define('WP_SEED_PIXEL_VERSION', '0.8.1');
define('WP_SEED_PIXEL_BUILD', '0.8.1');
// The existing JPEG/PNG engines retain their certified generation identity.
define('WP_SEED_PIXEL_ENGINE_VERSION', '0.3.1');
define('WP_SEED_PIXEL_FILE', __FILE__);
foreach (array('presets', 'authority', 'files', 'color', 'store', 'adaptive', 'engine', 'batch', 'media', 'admin', 'analyzer', 'scan', 'storage-admin', 'policy', 'job-store', 'job-executor', 'png-processor', 'master-processor', 'master-adapter', 'storage-budget', 'master-storage', 'master-executor', 'quarantine', 'original-executor', 'jobs', 'jobs-admin', 'future-uploads', 'plugin') as $component) {
    require_once __DIR__ . '/includes/class-' . $component . '.php';
}
require_once __DIR__ . '/includes/api.php';
require_once __DIR__ . '/includes/class-quarantine-admin.php';
require_once __DIR__ . '/includes/class-retention.php';
WP_Seed_Pixel_Retention::boot();
require_once __DIR__ . '/includes/class-bulk-admin.php';
require_once __DIR__ . '/includes/class-host-admin.php';
require_once __DIR__ . '/includes/class-recovery-setup.php';
require_once __DIR__ . '/includes/class-migration-evidence.php';
require_once __DIR__ . '/includes/class-migration-binding.php';
require_once __DIR__ . '/includes/class-migration-cli.php';
WP_Seed_Pixel_Recovery_Setup::apply();
require_once __DIR__ . '/includes/class-selected-admin.php';
require_once __DIR__ . '/includes/class-workflow.php';
require_once __DIR__ . '/includes/class-format-processor.php';
require_once __DIR__ . '/includes/class-png-strategy.php';
require_once __DIR__ . '/includes/class-format-conversion.php';
require_once __DIR__ . '/includes/class-format-admin.php';
WP_Seed_Pixel_Format_Admin::boot();
require_once __DIR__ . '/includes/class-metadata.php';
require_once __DIR__ . '/includes/class-approved-png.php';
require_once __DIR__ . '/includes/class-approved-png-authorization.php';
require_once __DIR__ . '/includes/class-metadata-public-graph.php';
require_once __DIR__ . '/includes/class-metadata-graph-transaction.php';
require_once __DIR__ . '/includes/class-metadata-admin.php';
WP_Seed_Pixel_Metadata_Admin::boot();
require_once __DIR__ . '/includes/class-metadata-uploads.php';
WP_Seed_Pixel_Metadata_Uploads::boot();
require_once __DIR__ . '/includes/class-png-checkpoint.php';
require_once __DIR__ . '/includes/class-png-import-processor.php';
require_once __DIR__ . '/includes/class-png-import-admission.php';
require_once __DIR__ . '/includes/class-png-bundle.php';
require_once __DIR__ . '/includes/class-png-bundle-archive.php';
require_once __DIR__ . '/includes/class-png-bundle-admin.php';
require_once __DIR__ . '/includes/class-png-import.php';
require_once __DIR__ . '/includes/class-png-import-methods.php';
require_once __DIR__ . '/includes/class-png-import-admin.php';
WP_Seed_Pixel_PNG_Import::boot();
WP_Seed_Pixel_PNG_Bundle_Admin::boot();
add_action('plugins_loaded', array('WP_Seed_Pixel_Host_Admin', 'boot'));
add_action('plugins_loaded', array('WP_Seed_Pixel_Bulk_Admin', 'boot'));
add_action('plugins_loaded', array('WP_Seed_Pixel_Quarantine_Admin', 'boot'));
require_once __DIR__ . '/includes/class-i18n.php';
require_once __DIR__ . '/includes/class-updater.php';
WP_Seed_Pixel_Updater::boot();
add_action('plugins_loaded', array('WP_Seed_Pixel_Plugin', 'boot'));
register_activation_hook(__FILE__, array('WP_Seed_Pixel_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('WP_Seed_Pixel_Plugin', 'deactivate'));
