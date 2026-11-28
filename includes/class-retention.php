<?php
defined('ABSPATH') || exit;

/** Policy only. All deletion remains in the existing fenced quarantine transaction. */
final class WP_Seed_Pixel_Retention {
    const OPTION = 'wp_seed_pixel_retention';
    const VERSION = 1;

    public static function boot() {
        add_action('admin_post_wp_seed_pixel_retention', array(__CLASS__, 'submit'));
    }

    public static function normalize($value) {
        if (!is_array($value) || array_diff(array_keys($value), array('version', 'mode', 'days'))
            || ($value['version'] ?? null) !== self::VERSION
            || !in_array($value['mode'] ?? '', array('permanent', 'temporary', 'after_success'), true)
            || !is_int($value['days'] ?? null) || $value['days'] < 1 || $value['days'] > 3650) {
            return new WP_Error('RETENTION_INVALID');
        }
        return $value;
    }

    public static function settings() {
        return self::normalize(get_option(self::OPTION, array('version' => self::VERSION, 'mode' => 'permanent', 'days' => 30)));
    }

    public static function configure(array $value) {
        if (!current_user_can('manage_options')) { return new WP_Error('PERMISSION_DENIED'); }
        $value = self::normalize($value);
        if (is_wp_error($value)) { return $value; }
        update_option(self::OPTION, $value, false);
        return get_option(self::OPTION) === $value ? true : new WP_Error('STORE_FAILED');
    }

    public static function freeze(array $policy) {
        // Admission, not a later settings change, determines the lifetime of this recovery.
        if (array_key_exists('retention', $policy)) { return new WP_Error('RETENTION_INVALID'); }
        $settings = self::settings();
        if (is_wp_error($settings)) { return $settings; }
        $policy['retention'] = $settings;
        return $policy;
    }

    public static function decision(array $job, array $item, $view, $now = null) {
        $now = $now ?? time();
        if (($job['status'] ?? '') !== 'completed' || (int) ($job['lease_until'] ?? 0) >= $now) {
            return new WP_Error('RETENTION_JOB_ACTIVE');
        }
        if (!WP_Seed_Pixel_Job_Store::journal_valid($item)
            || !hash_equals($item['snapshot_hash'], hash('sha256', $item['data']))
            || (int) $item['job_id'] !== (int) $job['id']) { return new WP_Error('EVIDENCE_INVALID'); }
        $policy = json_decode($job['policy'], true);
        if (!is_array($policy) || !hash_equals($job['policy_hash'], WP_Seed_Pixel_Policy::hash($policy))) { return new WP_Error('EVIDENCE_INVALID'); }
        if (!isset($policy['retention'])) { return new WP_Error('RETENTION_LEGACY'); }
        $settings = self::normalize($policy['retention']);
        if (is_wp_error($settings)) { return $settings; }
        if ($settings['mode'] === 'permanent') { return new WP_Error('RETENTION_PERMANENT'); }
        if (is_wp_error($view) || empty($view['purge_available'])
            || !in_array($item['stage'], array('retained', 'purge_intent', 'purged'), true)) { return new WP_Error('RETENTION_VALIDATION_REQUIRED'); }
        $created = $view['created'] ?? null;
        if (!is_int($created) || $created <= 0 || $created > $now) { return new WP_Error('EVIDENCE_INVALID'); }
        $due = $created + ($settings['mode'] === 'temporary' ? $settings['days'] * DAY_IN_SECONDS : 0);
        return $now >= $due ? array('eligible' => true, 'due' => $due, 'mode' => $settings['mode']) : new WP_Error('RETENTION_NOT_DUE');
    }

    /** Called again inside the native site/image locks, immediately before its purge intent. */
    public static function guard(array $job, array $item) {
        global $wpdb;
        if ($job['status'] !== 'completed' || (int) $job['lease_until'] >= time()) { return new WP_Error('RETENTION_JOB_ACTIVE'); }
        $pending = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . WP_Seed_Pixel_Job_Store::table('items')
            . " WHERE job_id=%d AND kind='operation' AND stage NOT IN ('retained','purged','rolled_back','skipped') AND id<>%d", $job['id'], $item['id']));
        if ($wpdb->last_error || $pending === null || (int) $pending !== 0) { return new WP_Error('RETENTION_VALIDATION_REQUIRED'); }
        $policy = json_decode($job['policy'], true);
        // Preserve the old, explicit, individual manual workflow; no retroactive policy or bulk purge.
        if (is_array($policy) && !array_key_exists('retention', $policy)) { return true; }
        if ($item['stage'] === 'purged') { return true; } // Native receipt/physical absence still verified downstream.
        $view = WP_Seed_Pixel_Quarantine::inspect($item);
        return self::decision($job, $item, $view);
    }

    public static function inventory($page = 1) {
        global $wpdb;
        $out = array('rows' => array(), 'bytes' => 0, 'files' => 0, 'media' => 0, 'eligible_bytes' => 0, 'unknown' => 0, 'more' => false);
        $media = array();
        if (!WP_Seed_Pixel_Quarantine::enabled() || !current_user_can('manage_options')
            || (int) get_option('wp_seed_pixel_job_schema') !== WP_Seed_Pixel_Job_Store::SCHEMA) { return $out; }
        $page = max(1, min(100000, (int) $page));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . WP_Seed_Pixel_Job_Store::table('items')
            . " WHERE kind='operation' AND action IN ('replace','retire') AND stage IN ('retained','purge_intent','recovery_required') ORDER BY id DESC LIMIT 21 OFFSET %d", ($page - 1) * 20), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) { $out['unknown']++; return $out; }
        $out['more'] = count($rows) > 20;
        foreach (array_slice($rows, 0, 20) as $item) {
            if (!current_user_can('edit_post', $item['attachment_id'])) { $out['unknown']++; continue; }
            $media[(int) $item['attachment_id']] = true;
            $view = WP_Seed_Pixel_Quarantine::inspect($item);
            $job = WP_Seed_Pixel_Job_Store::job($item['job_id']);
            $decision = $job ? self::decision($job, $item, $view) : new WP_Error('EVIDENCE_INVALID');
            $files = null;
            if (!is_wp_error($view)) {
                $out['bytes'] += (int) $view['quarantine_bytes'];
                $record = WP_Seed_Pixel_Quarantine::record($item);
                if (is_wp_error($record)) { $out['unknown']++; $decision = $record; }
                if (!is_wp_error($record) && !empty($view['rollback_available'])) {
                    $files = isset($record['graph_version']) ? count($record['before']['files']) : 1;
                    $out['files'] += $files;
                }
                if (!is_wp_error($decision)) { $out['eligible_bytes'] += (int) $view['quarantine_bytes']; }
            } else { $out['unknown']++; }
            $out['rows'][] = array('item' => $item, 'view' => $view, 'decision' => $decision, 'files' => $files);
        }
        $out['media'] = count($media);
        return $out;
    }

    public static function submit() {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !current_user_can('manage_options')) { wp_die('Permission denied.', '', array('response' => 403)); }
        check_admin_referer('wp_seed_pixel_retention');
        $mode = is_string($_POST['retention_mode'] ?? null) ? wp_unslash($_POST['retention_mode']) : '';
        $days = $_POST['retention_days'] ?? '';
        $result = self::configure(array('version' => self::VERSION, 'mode' => $mode,
            'days' => is_string($days) && preg_match('/^[1-9][0-9]{0,3}$/D', $days) ? (int) $days : 0));
        if (is_wp_error($result)) { wp_die(esc_html($result->get_error_code()), '', array('response' => 409)); }
        wp_safe_redirect(admin_url('upload.php?page=wp-seed-pixel&retention_saved=1')); exit;
    }

    public static function render() {
        if (!current_user_can('manage_options')) { return; }
        $settings = self::settings();
        if (is_wp_error($settings)) { echo '<p role="alert">RETENTION_INVALID</p>'; return; }
        echo '<h2>' . esc_html__('Recovery retention', 'wp-seed-pixel') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('wp_seed_pixel_retention');
        echo '<input type="hidden" name="action" value="wp_seed_pixel_retention">';
        echo '<fieldset><legend>' . esc_html__('For future operations', 'wp-seed-pixel') . '</legend>';
        foreach (array('permanent' => __('Keep permanently', 'wp-seed-pixel'), 'temporary' => __('Keep temporarily', 'wp-seed-pixel'), 'after_success' => __('Delete after complete validation', 'wp-seed-pixel')) as $mode => $label) {
            echo '<p><label><input type="radio" name="retention_mode" value="' . esc_attr($mode) . '" ' . checked($settings['mode'], $mode, false) . '> ' . esc_html($label) . '</label></p>';
        }
        echo '</fieldset><p><label for="pixel-retention-days">' . esc_html__('Temporary retention (days)', 'wp-seed-pixel') . '</label> <input id="pixel-retention-days" type="number" name="retention_days" min="1" max="3650" value="' . (int) $settings['days'] . '" required></p>';
        echo '<p>' . esc_html__('Existing recoveries are unchanged. Deletion always requires individual confirmation after validation. After deletion, Pixel cannot restore that version.', 'wp-seed-pixel') . '</p>';
        submit_button(__('Save retention policy', 'wp-seed-pixel'), 'secondary'); echo '</form>';
        $page = max(1, absint($_GET['recovery_page'] ?? 1)); $inventory = self::inventory($page);
        echo '<h3>' . esc_html__('Recovery storage', 'wp-seed-pixel') . '</h3><p>';
        echo esc_html(sprintf(__('Page %1$d: %2$d recoverable files; %3$s retained; %4$s eligible for deletion; %5$d entries need review.', 'wp-seed-pixel'), $page, $inventory['files'], size_format($inventory['bytes']), size_format($inventory['eligible_bytes']), $inventory['unknown']));
        echo '</p><p>' . esc_html(sprintf(__('Distinct media on this page: %d', 'wp-seed-pixel'), $inventory['media']));
        echo '</p><p>' . esc_html__('Verified entries on this page only, not a site-wide total. Hosting and WordPress backups are excluded.', 'wp-seed-pixel') . '</p>';
        foreach ($inventory['rows'] as $row) {
            $item = $row['item']; $view = $row['view']; $decision = $row['decision'];
            echo '<p><strong>' . esc_html(get_the_title($item['attachment_id'])) . ' (#' . (int) $item['attachment_id'] . ')</strong> &mdash; ';
            echo esc_html(is_wp_error($decision) ? self::message($decision->get_error_code()) : __('Eligible: explicit deletion required', 'wp-seed-pixel')) . '</p>';
            if (is_wp_error($decision) || is_wp_error($view)) { continue; }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'; wp_nonce_field('wp_seed_pixel_quarantine');
            foreach (array('action' => 'wp_seed_pixel_quarantine', 'operation' => 'purge', 'job_id' => $item['job_id'], 'item_id' => $item['id'], 'generation' => $view['generation']) as $key => $value) { echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">'; }
            echo '<p><label><input type="checkbox" name="irreversible" value="1" required> ' . esc_html__('Permanently delete this recovery; restoration will be impossible.', 'wp-seed-pixel') . '</label></p>';
            submit_button($item['stage'] === 'purge_intent' ? __('Resume permanent deletion', 'wp-seed-pixel') : __('Delete this recovery permanently', 'wp-seed-pixel'), 'secondary'); echo '</form>';
        }
        foreach (array(-1 => __('Previous', 'wp-seed-pixel'), 1 => __('Next', 'wp-seed-pixel')) as $direction => $label) {
            if (($direction < 0 && $page > 1) || ($direction > 0 && $inventory['more'])) {
                echo '<a class="button" href="' . esc_url(add_query_arg(array('page' => 'wp-seed-pixel', 'recovery_page' => $page + $direction), admin_url('upload.php'))) . '">' . esc_html($label) . '</a> ';
            }
        }
    }

    private static function message($code) {
        $messages = array('RETENTION_LEGACY' => __('Historical recovery: retained; no retroactive deletion', 'wp-seed-pixel'),
            'RETENTION_PERMANENT' => __('Permanent retention', 'wp-seed-pixel'), 'RETENTION_NOT_DUE' => __('Retention period not yet elapsed', 'wp-seed-pixel'),
            'RETENTION_JOB_ACTIVE' => __('Operation not fully completed', 'wp-seed-pixel'), 'RETENTION_VALIDATION_REQUIRED' => __('Validation or recovery required', 'wp-seed-pixel'));
        return $messages[$code] ?? __('Inconsistent evidence: deletion refused', 'wp-seed-pixel');
    }
}
