<?php
defined('ABSPATH') || exit;

/** Normal-user facade; all writes still belong to Jobs and its fenced lifecycle. */
final class WP_Seed_Pixel_Workflow {
    public static function message($code) {
        if (str_starts_with((string)$code,'APPROVED_PNG_AUTHORIZATION_')) { return __('Autorisation PNG absente, invalide ou expirée. Aucun garde-fou global ne sera désactivé.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_PUBLIC_VERIFY_REQUIRED' || $code === 'APPROVED_PNG_PUBLIC_VERIFY_FAILED') { return __('Vérifiez les fichiers publics avant toute suppression de récupération. La récupération reste conservée.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_REFERENCES_CHANGED') { return __('Les références WordPress ont changé depuis le précontrôle. L’opération est arrêtée.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_UNAVAILABLE') { return __('Remplacement PNG indisponible : candidat local approuvé non configuré ou validation non disponible.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_LOCAL_ONLY') { return __('Remplacement PNG réservé à un environnement WordPress local ; transaction non certifiée pour un site distant.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_CONSENT_REQUIRED') { return __('Confirmez la perte visuelle, la suppression des métadonnées et la réduction de résolution pour ce PNG. Rechargez les détails si le fichier a changé.', 'wp-seed-pixel'); }
        if ($code === 'APPROVED_PNG_MANIFEST_INVALID' || $code === 'APPROVED_PNG_SIZES_INVALID') { return __('Le candidat PNG ou ses tailles associées ne correspond pas à l’approbation ; aucun remplacement autorisé.', 'wp-seed-pixel'); }
        if ($code === 'PNG_CONSENT_REQUIRED') { return __('Explicit consent is required for this exact PNG. Reload the media details if the source changed.', 'wp-seed-pixel'); }
        if ($code === 'METADATA_PROVENANCE') { return __('Provenance metadata was detected. Automatic removal is blocked; explicit per-image consent is required.', 'wp-seed-pixel'); }
        if ($code === 'METADATA_RECOVERY_RETAINED') { return __('Automatic optimization is blocked by the metadata review. No optimization has been completed; review the provenance details.', 'wp-seed-pixel'); }
        if ($code === 'INVENTORY_INCOMPLETE') { return __('Pixel could not verify every related file. The image is unchanged; check its technical inventory before retrying.', 'wp-seed-pixel'); }
        if ($code === 'CANDIDATE_INVALID' || $code === 'VERIFY_FAILED') { return __('The optimized file did not pass the safety checks. The original has been preserved.', 'wp-seed-pixel'); }
        if ($code === 'NEEDS_REVIEW' || $code === '') { return __('Pixel could not confirm that this image can be optimized safely. The original is unchanged; review the technical details before retrying.', 'wp-seed-pixel'); }
        if (in_array($code, array('LOW_DISK', 'QUOTA_UNKNOWN', 'CEILING_EXCEEDED'), true)) {
            return __('Insufficient verified temporary space to optimize safely. No image was changed.', 'wp-seed-pixel');
        }
        if (in_array($code, array('UNSUPPORTED_STORAGE', 'NOT_PREPARED', 'HOST_UNSUPPORTED', 'WEBROOT_UNKNOWN', 'PRIVATE_PARENT_UNAVAILABLE', 'FILESYSTEM_MISMATCH', 'FOREIGN_DIRECTORY', 'IDENTITY_CHANGED', 'UNSAFE_LOCATION', 'SETUP_INTERRUPTED', 'HOST_MANAGED', 'HOST_DISABLED', 'WRITE_FAILED'), true)) {
            return __('The original cannot be kept safely for restoration. Optimization is blocked; see advanced diagnostics.', 'wp-seed-pixel');
        }
        return WP_Seed_Pixel_Host_Admin::reason($code);
    }

    /** Explicit, source-bound action; never enrolled in an automatic or bulk run. */
    public static function png_start($id, $confirmed, $sha256) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) { return new WP_Error('PERMISSION_DENIED'); }
        if (!WP_Seed_Pixel_Approved_PNG_Authorization::local()) { return new WP_Error('PERMISSION_DENIED'); }
        if ($confirmed !== true || !is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)
            || get_post_mime_type($id) !== 'image/png') { return new WP_Error('PNG_CONSENT_REQUIRED'); }
        $ready = self::prepare(); if (is_wp_error($ready)) { return $ready; }
        $capacity = self::capacity(array($id)); if (is_wp_error($capacity)) { return $capacity; }
        return WP_Seed_Pixel_Jobs::replace_one($id, array('master' => 'replace_verified', 'metadata' => 'strip_optional_png'), $capacity, '', $sha256);
    }

    public static function png_step($id, $job_id) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) { return new WP_Error('PERMISSION_DENIED'); }
        if (!WP_Seed_Pixel_Approved_PNG_Authorization::local()) { return new WP_Error('PERMISSION_DENIED'); }
        $job = WP_Seed_Pixel_Job_Store::job($job_id);
        $policy = $job ? json_decode($job['policy'], true) : null;
        global $wpdb;
        $ids = $job ? $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM ' . WP_Seed_Pixel_Job_Store::table('items') . " WHERE job_id=%d AND kind='operation'", $job_id)) : array();
        if (!$job || $job['kind'] !== 'replace' || ($policy['intent']['metadata'] ?? '') !== 'strip_optional_png'
            || count($ids) !== 1 || (int) $ids[0] !== (int) $id) { return new WP_Error('JOB_REQUIRED'); }
        return WP_Seed_Pixel_Jobs::step($job_id);
    }
    /** Only trusted PHP configuration can select the staged candidate. Never accept a request path. */
    public static function approved_png_candidate($id) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) { return new WP_Error('PERMISSION_DENIED'); }
        $authorization = WP_Seed_Pixel_Approved_PNG_Authorization::current($id);
        if (is_wp_error($authorization)) { return $authorization; }
        if ((int) $id !== 6841 || get_post_type($id) !== 'attachment' || get_post_mime_type($id) !== 'image/png' || is_multisite()
            || !class_exists('WP_Seed_Pixel_Approved_PNG') || !is_callable(array('WP_Seed_Pixel_Approved_PNG', 'validate'))
            || !is_callable(array('WP_Seed_Pixel_Jobs', 'replace_approved_png'))) { return new WP_Error('APPROVED_PNG_UNAVAILABLE'); }
        $path = WP_Seed_Pixel_Approved_PNG_Authorization::candidate($authorization);
        if (is_wp_error($path)) { return $path; }
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false || realpath($path) !== $path
            || !is_file($path) || !is_readable($path)) { return new WP_Error('APPROVED_PNG_UNAVAILABLE'); }
        for ($cursor = $path; dirname($cursor) !== $cursor; $cursor = dirname($cursor)) {
            if (is_link($cursor)) { return new WP_Error('APPROVED_PNG_UNAVAILABLE'); }
        }
        $stat = @lstat($path); $info = @getimagesize($path);
        if (!$stat || $stat['nlink'] !== 1 || $stat['size'] !== WP_Seed_Pixel_Approved_PNG::BYTES || !$info
            || $info[0] !== WP_Seed_Pixel_Approved_PNG::WIDTH || $info[1] !== WP_Seed_Pixel_Approved_PNG::HEIGHT
            || ($info['mime'] ?? '') !== 'image/png') { return new WP_Error('APPROVED_PNG_UNAVAILABLE'); }
        $checked = WP_Seed_Pixel_Approved_PNG::validate($path, self::approved_png_manifest(WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256));
        if (is_wp_error($checked)) { return $checked; }
        return $path;
    }

    private static function approved_png_manifest($sha256) {
        return array('attachment_id' => WP_Seed_Pixel_Approved_PNG::ATTACHMENT_ID,
            'source_sha256' => $sha256, 'candidate_sha256' => WP_Seed_Pixel_Approved_PNG::CANDIDATE_SHA256,
            'candidate_bytes' => WP_Seed_Pixel_Approved_PNG::BYTES,
            'candidate_dimensions' => array(WP_Seed_Pixel_Approved_PNG::WIDTH, WP_Seed_Pixel_Approved_PNG::HEIGHT),
            'palette_entries' => WP_Seed_Pixel_Approved_PNG::PALETTE_ENTRIES,
            'lossless' => false, 'metadata_removal_approved' => true, 'processor' => WP_Seed_Pixel_Approved_PNG::VERSION);
    }

    public static function approved_png_start($id, $confirmed, $sha256) {
        $path = self::approved_png_candidate($id); if (is_wp_error($path)) { return $path; }
        if ($confirmed !== true || !is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) { return new WP_Error('APPROVED_PNG_CONSENT_REQUIRED'); }
        $authorization = WP_Seed_Pixel_Approved_PNG_Authorization::current($id);
        if (is_wp_error($authorization)) { return $authorization; }
        if ($authorization['mode'] === 'production') {
            if (!hash_equals(WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256, $sha256)) { return new WP_Error('APPROVED_PNG_CONSENT_REQUIRED'); }
            return self::approved_png_response(WP_Seed_Pixel_Jobs::replace_approved_png((int)$id,$path,
                self::approved_png_manifest($sha256),$authorization['document']['capacity_bytes']));
        }
        $before = WP_Seed_Pixel_Master_Adapter::snapshot((int) $id, false, true); if (is_wp_error($before)) { return $before; }
        if (!hash_equals($before['sha256'], $sha256) || !hash_equals(WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256, $sha256)) { return new WP_Error('APPROVED_PNG_CONSENT_REQUIRED'); }
        $manifest = self::approved_png_manifest($before['sha256']);
        $ready = self::prepare(); if (is_wp_error($ready)) { return $ready; }
        $peak = WP_Seed_Pixel_Master_Storage::peak($before); if (is_wp_error($peak)) { return $peak; }
        $graph = WP_Seed_Pixel_Metadata_Public_Graph::plan($before); if (is_wp_error($graph)) { return $graph; }
        $configured = WP_Seed_Pixel_Future_Uploads::settings()['capacity_bytes'];
        $capacity = $configured > 0 ? $configured : max($peak, WP_Seed_Pixel_Metadata_Graph_Transaction::capacity($graph));
        return self::approved_png_response(WP_Seed_Pixel_Jobs::replace_approved_png((int) $id, $path, $manifest, $capacity));
    }

    public static function approved_png_step($id, $job_id) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) { return new WP_Error('PERMISSION_DENIED'); }
        $job = WP_Seed_Pixel_Job_Store::job($job_id);
        $policy = $job ? json_decode($job['policy'], true) : null;
        if (!WP_Seed_Pixel_Approved_PNG_Authorization::resume($policy['approved_png_authorization'] ?? array('mode'=>'local'))) { return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID'); }
        global $wpdb;
        $ids = $job ? $wpdb->get_col($wpdb->prepare('SELECT attachment_id FROM ' . WP_Seed_Pixel_Job_Store::table('items') . " WHERE job_id=%d AND kind='operation'", $job_id)) : array();
        if ((int) $id !== 6841 || !class_exists('WP_Seed_Pixel_Approved_PNG') || !$job || $job['kind'] !== 'replace'
            || ($policy['approved_png']['processor'] ?? null) !== WP_Seed_Pixel_Approved_PNG::VERSION
            || ($policy['approved_png']['sha256'] ?? null) !== WP_Seed_Pixel_Approved_PNG::CANDIDATE_SHA256
            || ($policy['approved_png']['source_sha256'] ?? null) !== WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256
            || ($policy['approved_png']['attachment_id'] ?? null) !== WP_Seed_Pixel_Approved_PNG::ATTACHMENT_ID
            || !is_string($job['policy_hash'] ?? null) || !hash_equals($job['policy_hash'], WP_Seed_Pixel_Policy::hash($policy))
            || !empty($policy['future_upload_generation']) || !empty($policy['bulk']) || !empty($policy['effective']['purge'])
            || !is_array($ids) || count($ids) !== 1 || (int) $ids[0] !== (int) $id) { return new WP_Error('JOB_REQUIRED'); }
        return self::approved_png_response(WP_Seed_Pixel_Jobs::step($job_id));
    }

    private static function approved_png_response($result) {
        if (is_wp_error($result)) { return $result; }
        return is_array($result) ? array_intersect_key($result, array_flip(array('id', 'status', 'error_code'))) : new WP_Error('JOB_REQUIRED');
    }

    public static function prepare() {
        if (!current_user_can('manage_options')) { return new WP_Error('PERMISSION_DENIED'); }
        if (!WP_Seed_Pixel_Quarantine::enabled()) {
            $r = WP_Seed_Pixel_Recovery_Setup::prepare();
            if (is_wp_error($r)) { return $r; }
            WP_Seed_Pixel_Recovery_Setup::apply();
        }
        return WP_Seed_Pixel_Quarantine::enabled() ? true : new WP_Error('UNSUPPORTED_STORAGE');
    }

    public static function capacity(array $ids) {
        $capacity = 1;
        foreach ($ids as $id) {
            if (!in_array(get_post_mime_type($id), array('image/jpeg', 'image/png'), true)) { continue; }
            $before = WP_Seed_Pixel_Master_Adapter::snapshot((int) $id);
            // Invalid sources are classified by the coordinator, never admitted here.
            if (is_wp_error($before)) { continue; }
            $peak = WP_Seed_Pixel_Master_Storage::peak($before);
            if (is_wp_error($peak)) { return $peak; }
            $capacity = max($capacity, $peak);
        }
        $configured = WP_Seed_Pixel_Future_Uploads::settings()['capacity_bytes'];
        // A previously chosen per-operation ceiling remains a real restriction.
        return $configured > 0 ? $configured : $capacity;
    }

    public static function original($id, $action, $generation = '', $confirmed = false) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)
            || !in_array($action, array('restore', 'purge', 'verify_public'), true)) { return new WP_Error('PERMISSION_DENIED'); }
        $witness = get_post_meta($id, '_seed_pixel_master_state', true);
        $item = is_array($witness) ? WP_Seed_Pixel_Job_Store::item((int) ($witness['item_id'] ?? 0)) : null;
        if (!$witness && $action === 'restore' && (int)$id === 6841) {
            $pending = WP_Seed_Pixel_Media::operation($id);
            $data = $pending ? json_decode($pending['data'],true) : null;
            if ($pending && $pending['stage'] === 'recovery_required' && WP_Seed_Pixel_Metadata_Graph_Transaction::is_item($pending)
                && ($data['approved_png_authorization']['mode'] ?? '') === 'production'
                && WP_Seed_Pixel_Approved_PNG_Authorization::resume($data['approved_png_authorization'])) {
                $item = $pending; $witness = array('item_id'=>(int)$item['id'],'job_id'=>(int)$item['job_id']);
            }
        }
        if (!$item || (int) $item['attachment_id'] !== (int) $id
            || (int) $item['job_id'] !== (int) ($witness['job_id'] ?? 0)) { return new WP_Error('EVIDENCE_INVALID'); }
        $approval = $action === 'purge' ? array('version' => WP_Seed_Pixel_Quarantine::AUTHORIZATION,
            'generation' => $generation, 'irreversible' => $confirmed === true) : array();
        return WP_Seed_Pixel_Jobs::quarantine_action((int) $item['job_id'], $action, $approval, (int) $item['id']);
    }
}
