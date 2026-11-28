<?php
defined('ABSPATH') || exit;

/** Source-bound admission, with a separate policy for explicit media-library actions. */
final class WP_Seed_Pixel_PNG_Import_Admission {
    public static function available() {
        if (WP_Seed_Pixel_PNG_Import::local()) { return true; }
        return wp_get_environment_type() === 'production'
            && defined('WP_SEED_PIXEL_PNG_IMPORT_ENABLED') && WP_SEED_PIXEL_PNG_IMPORT_ENABLED === true
            && wp_parse_url(home_url(), PHP_URL_SCHEME) === 'https'
            && WP_Seed_Pixel_Master_Storage::enabled();
    }
    public static function manual_available() {
        return WP_Seed_Pixel_Master_Storage::enabled() && (WP_Seed_Pixel_PNG_Import::local()
            || (wp_get_environment_type() === 'production' && is_ssl()
                && wp_parse_url(home_url(), PHP_URL_SCHEME) === 'https'));
    }
    public static function manual(array $v) { return ($v['policy']['entry'] ?? '') === 'media'; }
    private static function site() {
        return hash('sha256', home_url().'|'.site_url().'|'.get_current_blog_id().'|'.realpath(ABSPATH));
    }
    private static function signature(array $v) {
        unset($v['signature']);
        return hash_hmac('sha256', wp_json_encode($v), wp_salt('auth'));
    }
    public static function issue($id, $sha, array $policy) {
        if (!(($policy['entry'] ?? '') === 'media' ? self::manual_available() : self::available()) || !current_user_can('manage_options') || !current_user_can('upload_files')
            || !current_user_can('edit_post', $id) || get_post_type($id) !== 'attachment'
            || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)) { return new WP_Error('PERMISSION_DENIED'); }
        $file = WP_Seed_Pixel_Files::path(get_attached_file($id,($policy['entry']??'')==='media'));
        if (is_wp_error($file) || is_link($file) || !is_file($file) || lstat($file)['nlink'] !== 1
            || hash_file('sha256', $file) !== $sha || get_post_mime_type($id) !== 'image/png') { return new WP_Error('SOURCE_CHANGED'); }
        $v = array('version'=>1, 'site'=>self::site(), 'attachment_id'=>(int)$id, 'actor'=>get_current_user_id(),
            'source_sha256'=>$sha, 'policy_hash'=>hash('sha256', wp_json_encode($policy)),
            'operation_id'=>bin2hex(random_bytes(16)), 'issued_at'=>time(), 'expires_at'=>time()+3600);
        $v['signature'] = self::signature($v);
        return $v;
    }
    public static function valid($id, array $v, $continuation = false, $cancellation = false) {
        $manual = self::manual($v);
        if (!$manual && WP_Seed_Pixel_PNG_Import::local() && !isset($v['grant'])) { return true; }
        $g = $v['grant'] ?? null;
        if (!($manual ? self::manual_available() : self::available()) || !is_array($g) || !is_string($g['signature'] ?? null)
            || !hash_equals(self::signature($g), $g['signature']) || ($g['version'] ?? 0) !== 1
            || ($g['site'] ?? '') !== self::site() || ($g['attachment_id'] ?? 0) !== (int)$id
            || ($g['actor'] ?? 0) !== (int)($v['actor'] ?? 0)
            || ($g['source_sha256'] ?? '') !== ($v['source_sha256'] ?? null)
            || ($g['policy_hash'] ?? '') !== hash('sha256', wp_json_encode($v['policy'] ?? array()))
            || !is_int($g['expires_at'] ?? null) || !is_int($g['issued_at'] ?? null)
            || $g['issued_at'] > time() || $g['expires_at'] - $g['issued_at'] !== 3600) { return false; }
        // A durable admitted transaction may finish/restore after the admission window.
        $reserved=$v['authorization']??null;
        $durable=is_array($reserved)&&($v['state']??'')==='admitting'
            &&is_string($reserved['signature']??null)&&hash_equals(self::signature($reserved),$reserved['signature'])
            &&($reserved['mode']??'')==='native_import_local'&&($reserved['attachment_id']??0)===(int)$id
            &&($reserved['source_sha256']??'')===$g['source_sha256']&&($reserved['policy_hash']??'')===$g['policy_hash'];
        return $g['expires_at'] >= time() || ($continuation && (!empty($v['replacement_job'])||$durable))
            || ($cancellation && empty($v['replacement_job']) && ($v['state']??'')!=='admitting');
    }
}
