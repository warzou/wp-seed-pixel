<?php
defined('ABSPATH') || exit;

/** Private admission/validation only. Jobs and Metadata_Graph own every public write. */
final class WP_Seed_Pixel_PNG_Bundle {
    public static function environment_supported($environment,$sapi,$https,$enabled,$storage) {
        return $enabled===true && $storage===true && ($environment==='local'||($environment==='production'&&$sapi==='fpm-fcgi'&&$https===true));
    }
    public static function enabled() {
        return WP_Seed_Pixel_PNG_Import::available() && self::environment_supported(wp_get_environment_type(),PHP_SAPI,
            is_ssl()&&wp_parse_url(home_url(),PHP_URL_SCHEME)==='https',
            defined('WP_SEED_PIXEL_APPROVED_BUNDLES_ENABLED')&&WP_SEED_PIXEL_APPROVED_BUNDLES_ENABLED===true,
            WP_Seed_Pixel_Master_Storage::enabled());
    }
    public static function site() {
        return hash('sha256', home_url().'|'.site_url().'|'.get_current_blog_id().'|'.realpath(ABSPATH));
    }
    public static function hash(array $manifest) { return hash('sha256', wp_json_encode($manifest)); }
    public static function file($path, array $d) {
        if (!is_string($path) || !is_file($path) || is_link($path) || lstat($path)['nlink'] !== 1
            ||fileowner($path)!==fileowner(dirname($path))||(fileperms($path)&0077)
            || !is_string($d['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$d['sha256'])
            || !is_int($d['bytes']??null) || $d['bytes']<1 || $d['bytes']>500000
            || !is_int($d['width']??null) || !is_int($d['height']??null)
            || $d['width']<1 || $d['height']<1 || $d['width']*$d['height']>WP_Seed_Pixel_PNG_Processor::MAX_PIXELS
            || ($d['palette_entries']??null)!==64 || ($d['file']??'')!==$d['sha256'].'.png'
            || filesize($path)!==$d['bytes'] || !hash_equals($d['sha256'],hash_file('sha256',$path))) { return new WP_Error('BUNDLE_FILE_INVALID'); }
        $png=WP_Seed_Pixel_PNG_Processor::inspect($path,true,true); if(is_wp_error($png)){return $png;}
        $palette=0;
        foreach($png['chunks'] as [$type,$raw]) {
            // Conservative initial contract. Unknown colour profiles are refused, never stripped.
            if(!in_array($type,array('IHDR','PLTE','tRNS','IDAT','IEND','sRGB','pHYs'),true)){return new WP_Error('BUNDLE_METADATA_UNSUPPORTED');}
            if($type==='PLTE'){$palette=(strlen($raw)-12)/3;}
        }
        if($png['header']['color']!==3 || $palette!==64 || $png['header']['width']!==$d['width'] || $png['header']['height']!==$d['height']){return new WP_Error('BUNDLE_GEOMETRY_INVALID');}
        if(!class_exists('Imagick')){return new WP_Error('BACKEND_UNAVAILABLE');}
        $im=null; $rgba=hash_init('sha256'); $alpha=hash_init('sha256'); $counts=array('zero'=>0,'partial'=>0,'opaque'=>0);
        try {
            $im=new Imagick($path);
            for($y=0;$y<$d['height'];$y++) {
                $row=$im->exportImagePixels(0,$y,$d['width'],1,'RGBA',Imagick::PIXEL_CHAR);
                hash_update($rgba,pack('C*',...$row)); $a='';
                for($x=0;$x<$d['width'];$x++){$v=$row[$x*4+3];$a.=chr($v);$counts[$v===0?'zero':($v===255?'opaque':'partial')]++;}
                hash_update($alpha,$a);
            }
        } catch(Throwable $e){return new WP_Error('BUNDLE_DECODE_FAILED');}
        finally{if($im){$im->clear();}}
        if(($d['rgba_sha256']??null)!==hash_final($rgba)||($d['alpha_sha256']??null)!==hash_final($alpha)
            ||($d['alpha_counts']??null)!==$counts||!hash_equals($d['sha256'],hash_file('sha256',$path))){return new WP_Error('BUNDLE_PIXELS_INVALID');}
        return $d;
    }
    public static function validate($dir, array $m, $expected_hash, array $before) {
        $root=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0)); if(is_wp_error($root)){return $root;}
        if(!is_string($dir)||is_link($dir)||realpath($dir)!==$dir||!is_dir($dir)||(fileperms($dir)&0077)
            || !preg_match('~^'.preg_quote($root,'~').'/(?:bundle-inbox|import-[0-9]+)-[a-f0-9]{16}$~D',$dir)
            || fileowner($dir)!==fileowner($root)){return new WP_Error('BUNDLE_PATH_INVALID');}
        if(!is_string($expected_hash)||!hash_equals(self::hash($m),$expected_hash)||($m['version']??null)!==1
            ||($m['site']??null)!==self::site()||($m['attachment_id']??null)!==$before['attachment_id']
            ||($m['source_sha256']??null)!==$before['sha256']||($m['before_hash']??null)!==hash('sha256',wp_json_encode($before))
            ||($m['lossy_approved']??null)!==true||($m['metadata_removal_approved']??null)!==true
            ||!is_array($m['files']??null)||count($m['files'])<1||count($m['files'])>40){return new WP_Error('BUNDLE_APPROVAL_INVALID');}
        $meta=maybe_unserialize($before['rows']['_wp_attachment_metadata'][0]??'');
        $sizes=WP_Seed_Pixel_Approved_PNG::plan_sizes($meta,wp_get_registered_image_subsizes(),array('width'=>$m['files'][$before['relative']]['width']??0,'height'=>$m['files'][$before['relative']]['height']??0));
        if(is_wp_error($sizes)){return $sizes;}
        $expected=array($before['relative']=>null); $prefix=dirname($before['relative']);$prefix=$prefix==='.'?'':$prefix.'/';
        foreach($sizes as $size){$relative=$prefix.$size['file'];if(isset($expected[$relative])&&$expected[$relative]!==array($size['width'],$size['height'])){return new WP_Error('BUNDLE_SIZE_ALIAS_INVALID');}$expected[$relative]=array($size['width'],$size['height']);}
        if(array_diff_key($expected,$m['files'])||array_diff_key($m['files'],$expected)){return new WP_Error('BUNDLE_FILES_INCOMPLETE');}
        foreach($m['files'] as $relative=>$d){
            if(!is_array($d)||!is_string($d['file']??null)){return new WP_Error('BUNDLE_FILE_INVALID');}
            $valid=self::file($dir.'/'.($d['file']??''),$d);if(is_wp_error($valid)){return $valid;}
            if($d['width']>$before['width']||$d['height']>$before['height']||($expected[$relative]!==null&&$expected[$relative]!==array($d['width'],$d['height']))){return new WP_Error('BUNDLE_GEOMETRY_INVALID');}
        }
        $master=$m['files'][$before['relative']];
        return $master['bytes']<$before['bytes']?$m:new WP_Error('NO_BENEFIT');
    }
    public static function copy_file($source,$target,array $d) {
        $valid=self::file($source,$d);if(is_wp_error($valid)){return $valid;}
        if(file_exists($target)||is_link($target)){return new WP_Error('CLAIM_CONFLICT');}
        $in=fopen($source,'rb');$out=fopen($target,'xb');if(!$in||!$out){if($in){fclose($in);}return new WP_Error('WRITE_FAILED');}
        try{$n=stream_copy_to_stream($in,$out);$ok=$n===$d['bytes']&&fflush($out)&&(!function_exists('fsync')||fsync($out));}finally{fclose($in);fclose($out);}
        if(!$ok||!chmod($target,0600)){return new WP_Error('WRITE_FAILED');}
        return self::file($target,$d);
    }
    public static function candidate($path,array $descriptor) {
        $v=get_post_meta($descriptor['attachment_id']??0,WP_Seed_Pixel_PNG_Import::META,true);
        if(!is_array($v)||($v['descriptor']??null)!==$descriptor||($v['bundle_hash']??null)!==self::hash($v['bundle_manifest']??array())
            ||($descriptor['bundle_sha256']??null)!==($v['bundle_hash']??null)
            ||$path!==($v['candidate_path']??null)){return new WP_Error('BUNDLE_APPROVAL_INVALID');}
        $m=$v['bundle_manifest'];$d=$m['files'][$v['before']['relative']]??array();
        $valid=self::file($path,$d);return is_wp_error($valid)?$valid:$descriptor;
    }
    public static function derivative(array $authorization,$relative,$width,$height) {
        $id=(int)($authorization['attachment_id']??0);$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        if(!WP_Seed_Pixel_Authority::valid(0)||!WP_Seed_Pixel_Authority::valid($id)
            ||(!WP_Seed_Pixel_PNG_Import::valid_planning($authorization)&&!WP_Seed_Pixel_PNG_Import::valid_approval($authorization))
            ||!is_array($v)||!isset($v['descriptor']['bundle_sha256'])){return new WP_Error('PERMISSION_DENIED');}
        $valid=self::candidate($v['candidate_path'],$v['descriptor']);if(is_wp_error($valid)){return $valid;}
        $d=$v['bundle_manifest']['files'][$relative]??array();
        if(($d['width']??null)!==$width||($d['height']??null)!==$height){return new WP_Error('BUNDLE_GEOMETRY_INVALID');}
        $path=$v['preparation_dir'].'/'.($d['file']??'');$valid=self::file($path,$d);
        return is_wp_error($valid)?$valid:array('path'=>$path,'descriptor'=>$d);
    }
}
