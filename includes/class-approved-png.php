<?php
defined('ABSPATH') || exit;

/** One source-bound human approval; not a general PNG optimization policy. */
final class WP_Seed_Pixel_Approved_PNG {
    const VERSION = 'approved-png-1';
    const ATTACHMENT_ID = 6841;
    const SOURCE_SHA256 = '57bc582087197e66e7ffecfd8301b25ca7214e7be1af25cf999cb158c4395ced';
    const CANDIDATE_SHA256 = 'ba787213c4bfb0363675754812bb47b03329ccc58eacaeb47a970dee1ef7f49b';
    const BYTES = 276596;
    const WIDTH = 750;
    const HEIGHT = 937;
    const PALETTE_ENTRIES = 64;

    /** The caller must also compare the live source with SOURCE_SHA256 before mutation. */
    public static function validate($path, array $manifest) {
        if (!isset($manifest['source_sha256']) || $manifest['source_sha256'] !== self::SOURCE_SHA256) {
            return new WP_Error('SOURCE_CHANGED');
        }
        $fields = array(
            array(array('attachment_id'), self::ATTACHMENT_ID),
            array(array('candidate_sha256', 'sha256'), self::CANDIDATE_SHA256),
            array(array('candidate_bytes', 'bytes'), self::BYTES),
            array(array('palette_entries', 'palette'), self::PALETTE_ENTRIES),
        );
        foreach ($fields as $field) {
            $found = false;
            foreach ($field[0] as $key) {
                if (!array_key_exists($key, $manifest)) { continue; }
                if ($manifest[$key] !== $field[1]) { return new WP_Error('APPROVED_PNG_MANIFEST_INVALID'); }
                $found = true;
            }
            if (!$found) { return new WP_Error('APPROVED_PNG_MANIFEST_INVALID'); }
        }
        $dimensions = array_key_exists('candidate_dimensions', $manifest);
        if (($dimensions && $manifest['candidate_dimensions'] !== array(self::WIDTH, self::HEIGHT))
            || ((!$dimensions || array_key_exists('width', $manifest) || array_key_exists('height', $manifest))
                && (($manifest['width'] ?? null) !== self::WIDTH || ($manifest['height'] ?? null) !== self::HEIGHT))) {
            return new WP_Error('APPROVED_PNG_MANIFEST_INVALID');
        }
        foreach (array('lossless' => false, 'metadata_removal_approved' => true) as $key => $expected) {
            if (!array_key_exists($key, $manifest) || $manifest[$key] !== $expected) { return new WP_Error('APPROVED_PNG_MANIFEST_INVALID'); }
        }
        if (array_key_exists('processor', $manifest) && $manifest['processor'] !== self::VERSION) { return new WP_Error('APPROVED_PNG_MANIFEST_INVALID'); }
        if (!is_string($path) || $path === '' || !is_file($path) || is_link($path)) {
            return new WP_Error('CANDIDATE_INVALID');
        }
        $handle = @fopen($path, 'rb');
        if (!$handle) { return new WP_Error('CANDIDATE_INVALID'); }
        fclose($handle);
        clearstatcache(true, $path);
        $png = WP_Seed_Pixel_PNG_Processor::inspect($path, true);
        if (is_wp_error($png)) { return $png; }
        if ($png['bytes'] !== self::BYTES || $png['header']['width'] !== self::WIDTH
            || $png['header']['height'] !== self::HEIGHT || $png['header']['color'] !== 3) {
            return new WP_Error('CANDIDATE_INVALID');
        }
        $palette = 0; $transparent = false;
        foreach ($png['chunks'] as $chunk) {
            // The pinned file retains its approved colour and pixel-density information.
            if (!in_array($chunk[0], array('IHDR', 'sRGB', 'gAMA', 'pHYs', 'PLTE', 'tRNS', 'IDAT', 'IEND'), true)) {
                return new WP_Error('CANDIDATE_INVALID');
            }
            $data = substr($chunk[1], 8, -4);
            if ($chunk[0] === 'PLTE') { $palette = (int) (strlen($data) / 3); }
            if ($chunk[0] === 'tRNS') {
                for ($i = 0; $i < strlen($data); $i++) {
                    if (ord($data[$i]) < 255) { $transparent = true; break; }
                }
            }
        }
        if ($palette !== self::PALETTE_ENTRIES || !$transparent
            || @hash_file('sha256', $path) !== self::CANDIDATE_SHA256) {
            return new WP_Error('CANDIDATE_INVALID');
        }
        return array(
            'attachment_id' => self::ATTACHMENT_ID, 'source_sha256' => self::SOURCE_SHA256,
            'sha256' => self::CANDIDATE_SHA256, 'bytes' => self::BYTES,
            'width' => self::WIDTH, 'height' => self::HEIGHT,
            'palette_entries' => self::PALETTE_ENTRIES, 'metadata_removal_approved' => true,
            'backend' => 'Human-approved PNG', 'quality' => null,
            'metric' => array('lossless' => false, 'palette_entries' => $palette, 'transparency' => true),
            'processor' => self::VERSION, 'lossless' => false,
        );
    }

    /** Pure plan, keyed by existing size name. No registration changes or filesystem writes. */
    public static function plan_sizes(array $metadata, array $registered, array $dimensions = array()) {
        $master_width = $dimensions['width'] ?? self::WIDTH;
        $master_height = $dimensions['height'] ?? self::HEIGHT;
        if (!is_int($master_width) || !is_int($master_height) || $master_width < 1 || $master_height < 1) {
            return new WP_Error('APPROVED_PNG_SIZES_INVALID');
        }
        $sizes = $metadata['sizes'] ?? array();
        if (!is_array($sizes)) { return new WP_Error('APPROVED_PNG_SIZES_INVALID'); }
        $plan = array();
        foreach ($sizes as $name => $size) {
            if (!is_string($name) || $name === '' || !is_array($size)
                || !is_string($size['file'] ?? null) || !preg_match('/^[^\/\\\\:\x00]+\.png$/iD', $size['file'])
                || !is_int($size['width'] ?? null) || $size['width'] < 1
                || !is_int($size['height'] ?? null) || $size['height'] < 1
                || (isset($size['mime-type']) && $size['mime-type'] !== 'image/png')) {
                return new WP_Error('APPROVED_PNG_SIZES_INVALID');
            }
            if (array_key_exists('crop', $size)) { $crop = $size['crop']; }
            elseif (isset($registered[$name]) && is_array($registered[$name]) && array_key_exists('crop', $registered[$name])) {
                $crop = $registered[$name]['crop'];
            } else {
                // Old sizes can outlive registration. A one-pixel rounding difference is not a crop.
                $old_width = $metadata['width'] ?? $master_width;
                $old_height = $metadata['height'] ?? $master_height;
                if (!is_int($old_width) || !is_int($old_height) || $old_width < 1 || $old_height < 1) {
                    return new WP_Error('APPROVED_PNG_SIZES_INVALID');
                }
                $scale = min($size['width'] / $old_width, $size['height'] / $old_height);
                $crop = abs($size['width'] - round($old_width * $scale)) > 1
                    || abs($size['height'] - round($old_height * $scale)) > 1;
            }
            if (!is_bool($crop) && !(is_array($crop) && array_keys($crop) === array(0, 1)
                && in_array($crop[0], array('left', 'center', 'right'), true)
                && in_array($crop[1], array('top', 'center', 'bottom'), true))) {
                return new WP_Error('APPROVED_PNG_SIZES_INVALID');
            }
            if ($crop) {
                $scale = min(1, $master_width / $size['width'], $master_height / $size['height']);
                $width = max(1, (int) round($size['width'] * $scale));
                $height = max(1, (int) round($size['height'] * $scale));
            } else {
                $scale = min(1, $size['width'] / $master_width, $size['height'] / $master_height);
                $width = max(1, (int) round($master_width * $scale));
                $height = max(1, (int) round($master_height * $scale));
            }
            $plan[$name] = array('file' => $size['file'], 'width' => $width, 'height' => $height,
                'crop' => $crop, 'mime-type' => 'image/png');
        }
        return $plan;
    }
}
