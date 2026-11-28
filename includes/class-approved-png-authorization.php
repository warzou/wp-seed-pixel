<?php
defined('ABSPATH') || exit;

/** A private, hash-pinned operation grant. Never a global optimizer permission. */
final class WP_Seed_Pixel_Approved_PNG_Authorization {
    const VERSION = 'approved-png-production-1';
    const FILE = 'approved-png-6841.json';
    const CANDIDATE = 'approved-png-6841.png';

    public static function local() {
        return wp_get_environment_type() === 'local'
            && in_array(wp_parse_url(home_url(), PHP_URL_HOST), array('localhost','127.0.0.1','::1'), true);
    }
    private static function permitted($id) {
        return (int) $id === 6841 && current_user_can('manage_options') && current_user_can('edit_post', 6841)
            && !is_multisite() && get_post_type(6841) === 'attachment' && get_post_mime_type(6841) === 'image/png';
    }
    public static function signature(array $value) {
        $sort = static function (&$v) use (&$sort) {
            if (!is_array($v)) { return; }
            if (!array_is_list($v)) { ksort($v); }
            foreach ($v as &$child) { $sort($child); } unset($child);
        };
        $sort($value); return hash('sha256', wp_json_encode($value));
    }
    public static function site() {
        global $wpdb;
        return array('home'=>untrailingslashit(home_url()),'siteurl'=>untrailingslashit(site_url()),
            'root'=>realpath(ABSPATH),'uploads'=>realpath(wp_upload_dir(null,false)['basedir']),
            'prefix'=>$wpdb->prefix,'blog_id'=>(int) get_current_blog_id(),
            'database_sha256'=>hash('sha256',(string)DB_HOST."\0".(string)DB_NAME));
    }
    public static function pins() {
        return array('attachment_id'=>6841,'source_sha256'=>WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256,
            'candidate_sha256'=>WP_Seed_Pixel_Approved_PNG::CANDIDATE_SHA256,'candidate_bytes'=>276596,
            'candidate_dimensions'=>array(750,937),'palette_entries'=>64,'lossless'=>false,
            'metadata_removal_approved'=>true,'processor'=>WP_Seed_Pixel_Approved_PNG::VERSION);
    }
    private static function editorial() {
        global $wpdb;
        $post=$wpdb->get_row("SELECT ID,post_type,post_status,post_title,post_excerpt,post_content,post_parent,post_name,post_author,guid,post_mime_type,post_modified,post_modified_gmt,menu_order FROM {$wpdb->posts} WHERE ID=6841",ARRAY_A);
        if(!$post || $wpdb->last_error){return new WP_Error('SOURCE_CHANGED');}
        $alt=$wpdb->get_col("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=6841 AND meta_key='_wp_attachment_image_alt' ORDER BY meta_id");
        if($wpdb->last_error){return new WP_Error('STORE_FAILED');}
        $terms=$wpdb->get_col("SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id=6841 ORDER BY term_taxonomy_id");
        if($wpdb->last_error){return new WP_Error('STORE_FAILED');}
        return self::signature(array('post'=>$post,'alt'=>$alt,'terms'=>$terms));
    }
    /** Hash only matching references, never export texts or option values. */
    public static function references(array $before) {
        global $wpdb;
        $needle='%'.$wpdb->esc_like(pathinfo(basename($before['relative']),PATHINFO_FILENAME)).'%';
        $regex='(^|[^0-9])6841([^0-9]|$)'; $out=array();
        $queries=array(
            'posts'=>$wpdb->prepare("SELECT ID,post_type,post_status,SHA2(post_content,256) AS content_sha256 FROM {$wpdb->posts} WHERE post_content LIKE %s OR post_content REGEXP %s ORDER BY ID LIMIT 1001",$needle,$regex),
            'meta'=>$wpdb->prepare("SELECT meta_id,post_id,meta_key,SHA2(meta_value,256) AS value_sha256 FROM {$wpdb->postmeta} WHERE post_id<>6841 AND (meta_value LIKE %s OR meta_value REGEXP %s) ORDER BY meta_id LIMIT 1001",$needle,$regex),
            'options'=>$wpdb->prepare("SELECT option_id,option_name,SHA2(option_value,256) AS value_sha256 FROM {$wpdb->options} WHERE LEFT(option_name,11)<>'_transient_' AND LEFT(option_name,16)<>'_site_transient_' AND (option_value LIKE %s OR option_value REGEXP %s) ORDER BY option_id LIMIT 1001",$needle,$regex),
        );
        foreach($queries as $key=>$query){
            $rows=$wpdb->get_results($query,ARRAY_A);
            if($wpdb->last_error || !is_array($rows) || count($rows)>1000){return new WP_Error('APPROVED_PNG_REFERENCE_LIMIT');}
            $out[$key]=self::signature($rows);
        }
        return self::signature($out);
    }
    public static function complete(array $before) {
        $meta=maybe_unserialize($before['rows']['_wp_attachment_metadata'][0]??'');
        $names=array('medium','large','thumbnail','medium_large','et-pb-post-main-image','et-pb-post-main-image-fullwidth',
            'et-pb-portfolio-image','et-pb-portfolio-module-image','et-pb-portfolio-image-single',
            'et-pb-gallery-module-image-portrait','et-pb-image--responsive--tablet','et-pb-image--responsive--phone');
        $actual=array_keys($meta['sizes']??array()); sort($actual); sort($names);
        if($actual!==$names || count($before['files']??array())!==13){return false;}
        if(array_diff($names,array_keys(wp_get_registered_image_subsizes()))){return false;}
        $prefix=dirname($before['relative']); $prefix=$prefix==='.'?'':$prefix.'/';
        $mapped=array($before['relative']=>true);
        foreach($meta['sizes'] as $s){$mapped[$prefix.$s['file']]=true;}
        if(count($mapped)!==13 || array_diff_key($before['files'],$mapped) || array_diff_key($mapped,$before['files'])){return false;}
        foreach($before['files'] as $relative=>$file){
            $roles=$file['roles']??array();
            if(!$roles || array_diff($roles,array('operational','wp_sizes'))
                || !in_array($relative===$before['relative']?'operational':'wp_sizes',$roles,true)){return false;}
        }
        return true;
    }
    public static function document_valid(array $doc, array $site) {
        $keys=array_fill_keys(array('version','operation_id','attachment_id','site','approval','issued_at','expires_at','capacity_bytes','before_signature','references_signature','editorial_signature','registered_sizes_signature'),true);
        if(array_diff_key($doc,$keys)){return false;}
        if(($doc['version']??'')!==self::VERSION || ($doc['attachment_id']??0)!==6841
            || !is_string($doc['operation_id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$doc['operation_id'])
            || !is_array($doc['site']??null) || self::signature($doc['site'])!==self::signature($site)
            || !is_array($doc['approval']??null) || self::signature($doc['approval'])!==self::signature(self::pins())
            || !is_int($doc['issued_at']??null) || !is_int($doc['expires_at']??null)
            || !is_int($doc['capacity_bytes']??null) || $doc['capacity_bytes']<1 || $doc['capacity_bytes']>1073741824
            || $doc['expires_at']<=$doc['issued_at'] || $doc['expires_at']-$doc['issued_at']>86400){return false;}
        foreach(array('before_signature','references_signature','editorial_signature','registered_sizes_signature') as $key){
            if(!is_string($doc[$key]??null) || !preg_match('/^[a-f0-9]{64}$/D',$doc[$key])){return false;}
        }
        return true;
    }
    /** Read-only draft; an operator must review and pin these exact bytes separately. */
    public static function draft($id) {
        if(!self::permitted($id) || !WP_Seed_Pixel_Master_Storage::enabled()){return new WP_Error('PERMISSION_DENIED');}
        $site=WP_Seed_Pixel_Files::lock(0); if(is_wp_error($site)){return $site;} $image=null;
        try {
            $image=WP_Seed_Pixel_Files::lock(6841); if(is_wp_error($image)){return $image;}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot(6841,false,true); if(is_wp_error($before)){return $before;}
            if($before['sha256']!==WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256 || !self::complete($before)){return new WP_Error('SOURCE_CHANGED');}
            $refs=self::references($before); if(is_wp_error($refs)){return $refs;}
            $editorial=self::editorial(); if(is_wp_error($editorial)){return $editorial;}
            return array('version'=>self::VERSION,'operation_id'=>bin2hex(random_bytes(16)),'attachment_id'=>6841,
                'site'=>self::site(),'approval'=>self::pins(),'issued_at'=>time(),'expires_at'=>time()+3600,
                'capacity_bytes'=>array_sum(array_column($before['files'],'bytes'))*4+16777216+$before['width']*$before['height']*8,
                'before_signature'=>self::signature($before),'references_signature'=>$refs,'editorial_signature'=>$editorial,
                'registered_sizes_signature'=>self::signature(wp_get_registered_image_subsizes()));
        } finally {if($image && !is_wp_error($image)){WP_Seed_Pixel_Files::unlock($image);} WP_Seed_Pixel_Files::unlock($site);}
    }
    private static function root() {
        if(!WP_Seed_Pixel_Master_Storage::enabled() || !defined('WP_SEED_PIXEL_RECOVERY_ROOT')){return false;}
        $root=realpath(WP_SEED_PIXEL_RECOVERY_ROOT); $web=realpath(ABSPATH); $uploads=realpath(wp_upload_dir(null,false)['basedir']);
        if(!$root || !$web || !$uploads || realpath(WP_SEED_PIXEL_RECOVERY_ROOT)!==WP_SEED_PIXEL_RECOVERY_ROOT
            || $root===$web || str_starts_with($root,$web.'/') || $root===$uploads || str_starts_with($root,$uploads.'/')
            || (fileperms($root)&0077) || !function_exists('posix_geteuid') || fileowner($root)!==posix_geteuid()){return false;}
        for($p=$root; dirname($p)!==$p; $p=dirname($p)){if(is_link($p)){return false;}}
        return $root;
    }
    private static function private_file($path,$root,$max) {
        clearstatcache(true,$path); $s=@lstat($path);
        return $s && realpath($path)===$path && dirname($path)===$root && !is_link($path) && is_file($path)
            && $s['nlink']===1 && $s['uid']===posix_geteuid() && !($s['mode']&0077) && $s['size']>0 && $s['size']<=$max;
    }
    public static function current($id) {
        if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
        if(self::local()){return array('mode'=>'local');}
        if(wp_get_environment_type()!=='production' || !defined('WP_SEED_PIXEL_APPROVED_PNG_AUTHORIZATION_SHA256')
            || !is_string(WP_SEED_PIXEL_APPROVED_PNG_AUTHORIZATION_SHA256)
            || !preg_match('/^[a-f0-9]{64}$/D',WP_SEED_PIXEL_APPROVED_PNG_AUTHORIZATION_SHA256)){return new WP_Error('APPROVED_PNG_AUTHORIZATION_REQUIRED');}
        $root=self::root(); $path=$root ? $root.'/'.self::FILE : '';
        if(!$root || !self::private_file($path,$root,1048576)){return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        $bytes=file_get_contents($path);
        if(!hash_equals(WP_SEED_PIXEL_APPROVED_PNG_AUTHORIZATION_SHA256,hash('sha256',$bytes))){return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        $doc=json_decode($bytes,true);
        if(!is_array($doc) || !self::document_valid($doc,self::site())){return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        return array('mode'=>'production','document'=>$doc,'sha256'=>hash('sha256',$bytes));
    }
    public static function candidate(array $auth) {
        if(($auth['mode']??'')==='local'){return apply_filters('wp_seed_pixel_approved_png_candidate','',6841);}
        $root=self::root(); $path=$root ? $root.'/'.self::CANDIDATE : '';
        return $root && self::private_file($path,$root,276596) ? $path : new WP_Error('APPROVED_PNG_UNAVAILABLE');
    }
    /** The immutable job binding remains usable for rollback after the grant expires/is removed. */
    public static function resume(array $auth) {
        if(($auth['mode']??'')==='local'){return self::local();}
        return ($auth['mode']??'')==='production' && wp_get_environment_type()==='production'
            && self::permitted(6841) && is_string($auth['sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$auth['sha256'])
            && is_array($auth['document']??null) && self::document_valid($auth['document'],self::site());
    }
    public static function before(array $auth,array $before,$admission=false) {
        if(!self::resume($auth)){return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        if($auth['mode']==='local'){return true;}
        $d=$auth['document'];
        if($admission && ($d['issued_at']>time()+60 || $d['expires_at']<time())){return new WP_Error('APPROVED_PNG_AUTHORIZATION_EXPIRED');}
        if(!self::complete($before) || self::signature($before)!==$d['before_signature']
            || self::signature(wp_get_registered_image_subsizes())!==$d['registered_sizes_signature']){return new WP_Error('SOURCE_CHANGED');}
        return self::references_unchanged($auth,$before);
    }
    public static function references_unchanged(array $auth,array $before) {
        if(($auth['mode']??'')!=='production'){return true;}
        $editorial=self::editorial(); if(is_wp_error($editorial)){return $editorial;}
        if($editorial!==$auth['document']['editorial_signature']){return new WP_Error('SOURCE_CHANGED');}
        $refs=self::references($before);
        return !is_wp_error($refs) && $refs===$auth['document']['references_signature'] ? true : new WP_Error('APPROVED_PNG_REFERENCES_CHANGED');
    }
}
