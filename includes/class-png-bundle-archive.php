<?php
defined('ABSPATH') || exit;

/** Untrusted portable ZIP -> private validated review. Never writes a public image. */
final class WP_Seed_Pixel_PNG_Bundle_Archive {
    const MAX_ARCHIVE=20971520;
    const MAX_MANIFEST=131072;
    public static function permitted($id) {
        return WP_Seed_Pixel_PNG_Bundle::enabled()&&current_user_can('manage_options')&&current_user_can('upload_files')
            &&current_user_can('edit_post',$id)&&get_post_type($id)==='attachment'&&get_post_mime_type($id)==='image/png';
    }
    private static function sign(array $r){unset($r['signature']);return hash_hmac('sha256',wp_json_encode($r),wp_salt('auth'));}
    private static function save(array $r) {
        $r['signature']=self::sign($r);$raw=wp_json_encode($r);$path=$r['directory'].'/review.json';$tmp=$path.'.'.bin2hex(random_bytes(8));
        $f=@fopen($tmp,'xb');if(!$f){return new WP_Error('WRITE_FAILED');}
        try{$ok=fwrite($f,$raw)===strlen($raw)&&fflush($f)&&(!function_exists('fsync')||fsync($f));}finally{fclose($f);}
        if(!$ok||!chmod($tmp,0600)||!rename($tmp,$path)||!WP_Seed_Pixel_Master_Storage::sync_directory($r['directory'])){return new WP_Error('WRITE_FAILED');}
        return $r;
    }
    public static function read($token) {
        if(!is_string($token)||!preg_match('/^[a-f0-9]{16}$/D',$token)){return new WP_Error('BUNDLE_REVIEW_INVALID');}
        $root=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($root)){return $root;}
        $dir=$root.'/bundle-inbox-'.$token;$path=$dir.'/review.json';
        if(is_link($dir)||realpath($dir)!==$dir||!is_file($path)||is_link($path)||lstat($path)['nlink']!==1
            ||fileowner($dir)!==fileowner($root)||(fileperms($dir)&0077)||(fileperms($path)&0077)||filesize($path)>1048576){return new WP_Error('BUNDLE_REVIEW_INVALID');}
        $r=json_decode(file_get_contents($path),true);
        if(!is_array($r)||!is_string($r['signature']??null)||!hash_equals(self::sign($r),$r['signature'])
            ||($r['directory']??null)!==$dir||($r['token']??null)!==$token||($r['actor']??null)!==get_current_user_id()
            ||!self::permitted($r['attachment_id']??0)){return new WP_Error('BUNDLE_REVIEW_INVALID');}
        $v=get_post_meta($r['attachment_id'],WP_Seed_Pixel_PNG_Import::META,true);
        if(($r['expires']??0)<time()&&!(($r['approved']??false)===true&&($v['bundle_request_hash']??null)===$r['manifest_hash']&&!empty($v['replacement_job']))){return new WP_Error('BUNDLE_REVIEW_INVALID');}
        return $r;
    }
    private static function entry($d) {
        return is_array($d)&&($d['mime']??null)==='image/png'&&is_string($d['sha256']??null)
            &&preg_match('/^[a-f0-9]{64}$/D',$d['sha256'])&&($d['file']??null)==='files/'.$d['sha256'].'.png'
            &&is_int($d['bytes']??null)&&$d['bytes']>0&&$d['bytes']<=500000&&is_int($d['width']??null)&&is_int($d['height']??null)
            &&$d['width']>0&&$d['height']>0&&$d['width']*$d['height']<=WP_Seed_Pixel_PNG_Processor::MAX_PIXELS
            &&($d['palette_entries']??null)===64;
    }
    public static function analyze($archive,$id) {
        if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
        if(!class_exists('ZipArchive')||!is_string($archive)||!is_file($archive)||is_link($archive)||filesize($archive)<1||filesize($archive)>self::MAX_ARCHIVE){return new WP_Error('BUNDLE_ARCHIVE_INVALID');}
        $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
        $site=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($site)){return $site;}$media=WP_Seed_Pixel_Files::lock($id);if(is_wp_error($media)){WP_Seed_Pixel_Files::unlock($site);return $media;}
        $zip=new ZipArchive();$opened=false;
        try{
            $existing=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
            if(is_array($existing)&&(!in_array($existing['state']??'',array('imported','queued'),true)||!empty($existing['plan_job']))){return new WP_Error('CLAIM_CONFLICT');}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($before)){return $before;}
            $opened=$zip->open($archive,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true;
            if(!$opened||$zip->numFiles<2||$zip->numFiles>41){return new WP_Error('BUNDLE_ARCHIVE_INVALID');}
            $members=array();$expanded=0;
            for($i=0;$i<$zip->numFiles;$i++){
                $s=$zip->statIndex($i);$name=$s['name']??'';
                if(!is_string($name)||($name!=='manifest.json'&&!preg_match('~^files/[a-f0-9]{64}\.png$~D',$name))
                    ||isset($members[$name])||!isset($s['size'])||$s['size']<1||$s['size']>($name==='manifest.json'?self::MAX_MANIFEST:500000)
                    ||!in_array($s['comp_method']??-1,array(0,8),true)||($s['encryption_method']??0)!==0){return new WP_Error('BUNDLE_ARCHIVE_INVALID');}
                $os=$attr=0;if(!$zip->getExternalAttributesIndex($i,$os,$attr)){return new WP_Error('BUNDLE_ARCHIVE_INVALID');}
                $type=($attr>>16)&0170000;if($os===ZipArchive::OPSYS_UNIX&&!in_array($type,array(0,0100000),true)){return new WP_Error('BUNDLE_PATH_INVALID');}
                $expanded+=$s['size'];if($expanded>self::MAX_ARCHIVE){return new WP_Error('BUNDLE_ARCHIVE_TOO_LARGE');}$members[$name]=$s;
            }
            if(!isset($members['manifest.json'])){return new WP_Error('BUNDLE_MANIFEST_INVALID');}
            $raw=$zip->getFromName('manifest.json',self::MAX_MANIFEST+1);$m=is_string($raw)?json_decode($raw,true,32):null;
            // Canonical JSON rejects duplicate keys and alternate interpretations before approval.
            if(!is_array($m)||$raw!==wp_json_encode($m,JSON_UNESCAPED_SLASHES)||($m['format']??null)!=='wp-seed-pixel-approved-png'||($m['version']??null)!==2
                ||($m['source']['sha256']??null)!==$before['sha256']||($m['source']['width']??null)!==$before['width']||($m['source']['height']??null)!==$before['height']||($m['source']['mime']??null)!=='image/png'
                ||($m['processing']['format']??null)!=='png'||($m['processing']['palette_entries']??null)!==64||($m['processing']['max_bytes']??null)!==500000
                ||($m['processing']['lossy']??null)!==true||($m['processing']['metadata']??null)!=='optional-removed'
                ||!self::entry($m['master']??null)||!is_array($m['sizes']??null)||count($m['sizes'])>39){return new WP_Error('BUNDLE_MANIFEST_INVALID');}
            $target=$m['target']??null;if($target!==null&&(!is_array($target)||($target['attachment_id']??null)!==(int)$id||($target['site']??null)!==WP_Seed_Pixel_PNG_Bundle::site())){return new WP_Error('BUNDLE_TARGET_INVALID');}
            $files=array($m['master']['file']=>$m['master']);foreach($m['sizes'] as $name=>$d){
                if(!is_string($name)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$name)||!self::entry($d)){return new WP_Error('BUNDLE_MANIFEST_INVALID');}
                if(isset($files[$d['file']])&&$files[$d['file']]!==$d){return new WP_Error('BUNDLE_MANIFEST_INVALID');}$files[$d['file']]=$d;
            }
            if(count($members)!==count($files)+1||array_diff_key($files,$members)||array_diff_key($members,array_merge($files,array('manifest.json'=>true)))){return new WP_Error('BUNDLE_FILES_INCOMPLETE');}
            $meta=wp_get_attachment_metadata($id);if(array_diff_key($meta['sizes']??array(),$m['sizes'])||array_diff_key($m['sizes'],$meta['sizes']??array())){return new WP_Error('BUNDLE_SIZES_DIFFERENT');}
            $parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
            $space=WP_Seed_Pixel_Storage_Budget::admit($expanded*2+16777216,$parent);if(is_wp_error($space)){return $space;}
            $token=bin2hex(random_bytes(8));$dir=$parent.'/bundle-inbox-'.$token;if(!mkdir($dir,0700)){return new WP_Error('WRITE_FAILED');}
            foreach($files as $name=>$d){
                if($members[$name]['size']!==$d['bytes']){return new WP_Error('BUNDLE_FILE_INVALID');}
                $in=$zip->getStream($name);$out=fopen($dir.'/'.$d['sha256'].'.png','xb');if(!$in||!$out){if($in){fclose($in);}if($out){fclose($out);}return new WP_Error('WRITE_FAILED');}
                $hash=hash_init('sha256');$bytes=0;$ok=true;
                try{while(!feof($in)){$chunk=fread($in,65536);if($chunk===false||($chunk===''&&!feof($in))){$ok=false;break;}$bytes+=strlen($chunk);if($bytes>$d['bytes']||fwrite($out,$chunk)!==strlen($chunk)){$ok=false;break;}hash_update($hash,$chunk);}$ok=$ok&&fflush($out)&&(!function_exists('fsync')||fsync($out));}finally{fclose($in);fclose($out);}
                $path=$dir.'/'.$d['sha256'].'.png';if(!$ok||$bytes!==$d['bytes']||!hash_equals($d['sha256'],hash_final($hash))||!chmod($path,0600)){return new WP_Error('BUNDLE_FILE_INVALID');}
                $d['file']=$d['sha256'].'.png';$valid=WP_Seed_Pixel_PNG_Bundle::file($path,$d);if(is_wp_error($valid)){return $valid;}
            }
            $bound=array('version'=>1,'site'=>WP_Seed_Pixel_PNG_Bundle::site(),'attachment_id'=>(int)$id,'source_sha256'=>$before['sha256'],'before_hash'=>hash('sha256',wp_json_encode($before)),
                'lossy_approved'=>true,'metadata_removal_approved'=>true,'files'=>array());
            $d=$m['master'];$d['file']=$d['sha256'].'.png';$bound['files'][$before['relative']]=$d;$prefix=dirname($before['relative']);$prefix=$prefix==='.'?'':$prefix.'/';
            foreach($meta['sizes']??array() as $name=>$size){$d=$m['sizes'][$name];$d['file']=$d['sha256'].'.png';$relative=$prefix.$size['file'];if(isset($bound['files'][$relative])&&$bound['files'][$relative]!==$d){return new WP_Error('BUNDLE_SIZE_ALIAS_INVALID');}$bound['files'][$relative]=$d;}
            $valid=WP_Seed_Pixel_PNG_Bundle::validate($dir,$bound,WP_Seed_Pixel_PNG_Bundle::hash($bound),$before);if(is_wp_error($valid)){return $valid;}
            $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$before){return new WP_Error('SOURCE_CHANGED');}
            return self::save(array('token'=>$token,'directory'=>$dir,'actor'=>get_current_user_id(),'attachment_id'=>(int)$id,'before'=>$before,'manifest'=>$bound,
                'manifest_hash'=>WP_Seed_Pixel_PNG_Bundle::hash($bound),'archive_sha256'=>hash_file('sha256',$archive),'portable_sha256'=>hash('sha256',$raw),'created'=>time(),'expires'=>time()+3600,'approved'=>false));
        }finally{if($opened){$zip->close();}WP_Seed_Pixel_Files::unlock($media);WP_Seed_Pixel_Files::unlock($site);}
    }
    public static function install($token,$hash,$lossy,$metadata) {
        $r=self::read($token);if(is_wp_error($r)){return $r;}
        if($hash!==$r['manifest_hash']||$lossy!==true||$metadata!==true){return new WP_Error('PNG_CONSENT_REQUIRED');}
        $id=$r['attachment_id'];$site=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($site)){return $site;}$lock=WP_Seed_Pixel_Files::lock($id);if(is_wp_error($lock)){WP_Seed_Pixel_Files::unlock($site);return $lock;}
        try{
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
            if(!is_array($v)||!isset($v['bundle_request_hash'])){
                if(is_array($v)&&(!in_array($v['state']??'',array('imported','queued'),true)||!empty($v['plan_job']))){return new WP_Error('CLAIM_CONFLICT');}
                $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$r['before']){return new WP_Error('SOURCE_CHANGED');}
                $valid=WP_Seed_Pixel_PNG_Bundle::validate($r['directory'],$r['manifest'],$r['manifest_hash'],$fresh);if(is_wp_error($valid)){return $valid;}
                $policy=array('profile'=>'approved-bundle','bundle_hash'=>$r['manifest_hash'],'opaque_strategy'=>'png_only','transparent_strategy'=>'palette','metadata_consent'=>true,'alpha_consent'=>true);
                $grant=WP_Seed_Pixel_PNG_Import_Admission::issue($id,$fresh['sha256'],$policy);if(is_wp_error($grant)){return $grant;}
                $next=array('state'=>'imported','source_sha256'=>$fresh['sha256'],'actor'=>get_current_user_id(),'policy'=>$policy,'grant'=>$grant,'plan_job'=>0,'replacement_job'=>0,
                    'bundle_request_hash'=>$r['manifest_hash'],'audit'=>array(array('event'=>'bundle_explicit_consent','at'=>time(),'actor'=>get_current_user_id(),'archive_sha256'=>$r['archive_sha256'])));
                $saved=is_array($v)?update_post_meta($id,WP_Seed_Pixel_PNG_Import::META,$next,$v):add_post_meta($id,WP_Seed_Pixel_PNG_Import::META,$next,true);
                if(!$saved){return new WP_Error('CLAIM_CONFLICT');}
                wp_clear_scheduled_hook('wp_seed_pixel_png_import',array((int)$id));
            }elseif($v['bundle_request_hash']!==$r['manifest_hash']){return new WP_Error('CLAIM_CONFLICT');}
            $r['approved']=true;$saved=self::save($r);if(is_wp_error($saved)){return $saved;}
        }finally{WP_Seed_Pixel_Files::unlock($lock);WP_Seed_Pixel_Files::unlock($site);}
        return WP_Seed_Pixel_PNG_Import::accept_bundle($id,$r['directory'],$r['manifest'],$r['manifest_hash'],true);
    }
    public static function restore($token) {
        $r=self::read($token);if(is_wp_error($r)){return $r;}
        $v=get_post_meta($r['attachment_id'],WP_Seed_Pixel_PNG_Import::META,true);
        if(($r['approved']??false)!==true||($v['bundle_request_hash']??null)!==$r['manifest_hash']||empty($v['replacement_job'])){return new WP_Error('CLAIM_CONFLICT');}
        return WP_Seed_Pixel_PNG_Import::restore($r['attachment_id']);
    }
    public static function progress($token) {
        $r=self::read($token);if(is_wp_error($r)){return $r;}if($r['approved']!==true){return new WP_Error('PNG_CONSENT_REQUIRED');}
        $id=$r['attachment_id'];$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        if(($v['bundle_request_hash']??null)!==$r['manifest_hash']){return new WP_Error('CLAIM_CONFLICT');}
        if(!isset($v['bundle_hash'])){return WP_Seed_Pixel_PNG_Import::accept_bundle($id,$r['directory'],$r['manifest'],$r['manifest_hash'],true);}
        if($v['state']==='preparing'){return WP_Seed_Pixel_PNG_Import::prepare($id);}
        if($v['state']==='awaiting_confirmation'){return WP_Seed_Pixel_PNG_Import::confirm($id,$v['descriptor']['sha256'],true);}
        if(in_array($v['state'],array('admitting','approved'),true)){
            if(!empty($v['replacement_job'])){$job=WP_Seed_Pixel_Jobs::status($v['replacement_job']);if(!is_wp_error($job)&&(($job['status']??'')==='failed_systemic'||isset($job['states']['recovery_required']))){return WP_Seed_Pixel_PNG_Import::restore($id);}}
            return WP_Seed_Pixel_PNG_Import::step($id);
        }
        return $v;
    }
}
