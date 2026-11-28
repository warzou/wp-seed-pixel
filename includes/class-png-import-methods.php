<?php
defined('ABSPATH') || exit;

/** Method routing only; encoding, publication and recovery remain in existing engines. */
final class WP_Seed_Pixel_PNG_Import_Methods {
    public static function delegated(array $v) { return !WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&in_array($v['method']??'',array('lossless','jpeg'),true); }
    public static function needed($id) {
        $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);$p=$v['policy']??array();
        return is_array($v)&&empty($v['planning_authorization'])&&(self::delegated($v)||(($p['profile']??'')==='editorial'
            &&(($p['opaque_strategy']??'')==='compare'||($p['transparent_strategy']??'')==='lossless')));
    }
    private static function allowed($id,$cancel=false) {
        return WP_Seed_Pixel_PNG_Import::permitted($id,$cancel);
    }
    private static function locks($id) {
        $a=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($a)){return $a;}$b=WP_Seed_Pixel_Files::lock($id);
        if(is_wp_error($b)){WP_Seed_Pixel_Files::unlock($a);return $b;}return array($a,$b);
    }
    private static function unlock(array $l){WP_Seed_Pixel_Files::unlock($l[1]);WP_Seed_Pixel_Files::unlock($l[0]);}
    private static function store($id,array $v,$state,$error='') {
        $held=WP_Seed_Pixel_Authority::valid(0)&&WP_Seed_Pixel_Authority::valid($id);
        $locks=$held?null:self::locks($id);if(is_wp_error($locks)){return $locks;}
        try{
        $old=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        if(!is_array($old)||($old['state']??'')!==($v['state']??'')||($old['source_sha256']??'')!==($v['source_sha256']??'')
            ||($old['grant']??null)!==($v['grant']??null)||($old['policy']??null)!==($v['policy']??null)){return new WP_Error('CLAIM_CONFLICT');}
        foreach(array('descriptor','authorization','delegate') as $key){if(isset($old[$key])&&$old[$key]!==($v[$key]??null)){return new WP_Error('CLAIM_CONFLICT');}}
        $v['state']=$state;if($error){$v['error']=$error;}else{unset($v['error']);}
        if($old!==$v&&!update_post_meta($id,WP_Seed_Pixel_PNG_Import::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
        if(!empty($v['plan_job'])){global $wpdb;$status=in_array($state,array('applied','restored','cancelled','unchanged'),true)?'completed':($state==='review'?'completed_errors':'paused');
            $wpdb->update(WP_Seed_Pixel_Job_Store::table('jobs'),array('status'=>$status,'updated'=>time()),array('id'=>$v['plan_job'],'kind'=>'png_import','source_id'=>$id));}
        return $error?new WP_Error($error):$v;
        }finally{if($locks){self::unlock($locks);}}
    }
    private static function sign(array $a){unset($a['signature']);return hash_hmac('sha256',wp_json_encode($a),wp_salt('auth'));}
    public static function prepare($id) {
        if(!self::allowed($id)){return new WP_Error('PERMISSION_DENIED');}
        $locks=self::locks($id);if(is_wp_error($locks)){return $locks;}$palette=false;$jpeg=false;
        try{
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);$p=$v['policy'];$current=WP_Seed_Pixel_PNG_Import::settings();
            if(!empty($v['replacement_job'])||in_array($v['state'],array('awaiting_confirmation','admitting','approved','applied','restored','cancelled','unchanged'),true)){return $v;}
            if(!self::allowed($id)){return new WP_Error('PERMISSION_DENIED');}
            $manual=WP_Seed_Pixel_PNG_Import_Admission::manual($v);
            if(!$manual&&(!$current['enabled']||!in_array($v['source_sha256'],$current['source_hashes'],true))){return self::store($id,$v,'review','POLICY_REVOKED');}
            $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($before)){return self::store($id,$v,'review',$before->get_error_code());}
            if($before['sha256']!==$v['source_sha256']||($manual&&$before!==$v['before'])){return self::store($id,$v,'review','SOURCE_CHANGED');}
            $source=get_attached_file($id,$manual);
            if($manual){$content=array('effective_alpha'=>false);}
            else{$content=WP_Seed_Pixel_PNG_Processor::content($source);if(is_wp_error($content)){return self::store($id,$v,'review',$content->get_error_code());}}
            $palette=$content['effective_alpha']&&$p['transparent_strategy']==='palette';
            if(!$content['effective_alpha']&&$p['opaque_strategy']==='png_only'){$palette=$p['transparent_strategy']==='palette';}
            if(!$palette){
                $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
                if(empty($v['plan_job'])){$v['plan_job']=WP_Seed_Pixel_Job_Store::insert_job('png_import',$id,array('source_sha256'=>$before['sha256'],'import_policy'=>$p),1);if(is_wp_error($v['plan_job'])){return $v['plan_job'];}}
                $parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
                $dir=$parent.'/method-'.$id.'-'.bin2hex(random_bytes(8));if(!mkdir($dir,0700)){return new WP_Error('WRITE_FAILED');}
                $v['before']=$before;$v['method']='lossless';
                if(!$content['effective_alpha']&&$p['opaque_strategy']==='compare'){
                    $compare=$dir.'/compare';mkdir($compare,0700);
                    $selection=WP_Seed_Pixel_PNG_Strategy::preview(get_attached_file($id),$compare,array('enabled'=>true,'quality'=>$p['quality'],'max_width'=>0),$p['metadata_consent']?$before['sha256']:'');
                    if(is_wp_error($selection)){return self::store($id,$v,'review',$selection->get_error_code());}
                    $v['format_proposal']=$selection;$jpeg=$selection['decision']==='jpeg_proposed';if($jpeg){$v['method']='jpeg';}
                }
                if($p['max_width']>0&&$before['width']>$p['max_width']){return self::store($id,$v,'review','DIMENSION_CONFLICT');}
                if(!$jpeg){
                    $path=$dir.'/candidate.png';$result=WP_Seed_Pixel_PNG_Processor::create($source,$path,array(
                        'intent'=>array('dimensions'=>'keep','metadata'=>'preserve_required'),'refilter'=>$manual));
                    if(is_wp_error($result)){return self::store($id,$v,$result->get_error_code()==='NO_BENEFIT'?'unchanged':'review',$result->get_error_code()==='NO_BENEFIT'?'':$result->get_error_code());}
                    $after=WP_Seed_Pixel_Master_Adapter::metadata($before,$result);
                    if(is_wp_error($after)){return self::store($id,$v,'review',$after->get_error_code());}
                    if($before['bytes']-$result['bytes']<65536+4*strlen(wp_json_encode(array($before,$after)))){return self::store($id,$v,'unchanged');}
                    if($p['target_bytes']&&$result['bytes']>$p['target_bytes']){return self::store($id,$v,'review','TARGET_UNREACHABLE');}
                    $v['candidate_path']=$path;$v['descriptor']=array('method'=>'lossless','attachment_id'=>(int)$id,'source_sha256'=>$before['sha256'],
                        'sha256'=>$result['sha256'],'bytes'=>$result['bytes'],'width'=>$result['width'],'height'=>$result['height'],'lossless'=>true,'metadata_removal_approved'=>false,'palette_entries'=>0);
                    if (!empty($result['refiltered'])) { $v['descriptor']['refiltered']=true; }
                    $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$before){return self::store($id,$v,'review','SOURCE_CHANGED');}
                    if($manual){
                        $v['descriptor']['media_manual']=true;
                        return WP_Seed_Pixel_PNG_Import::stage_candidate($id,$v);
                    }
                    return self::store($id,$v,'awaiting_confirmation');
                }
                $stored=self::store($id,$v,'preparing');if(is_wp_error($stored)){return $stored;}
            }
        }finally{self::unlock($locks);}
        if($palette){return WP_Seed_Pixel_PNG_Import::prepare($id,true);}
        // The conversion lifecycle acquires its own locks; never nest/fake ownership.
        $op=$v['grant']['operation_id']??substr(hash('sha256',$v['source_sha256'].'|'.$id),0,32);
        $result=WP_Seed_Pixel_Format_Conversion::analyze($id,$op);
        if(!is_wp_error($result)){
            $profile=array('high'=>'best','balanced'=>'good','maximum'=>'web')[$p['quality']];
            if(($result['selected_profile']??'')!==$profile){$result=WP_Seed_Pixel_Format_Conversion::select_profile($id,$result['generation'],$profile);}
        }
        $locks=self::locks($id);if(is_wp_error($locks)){return $locks;}
        try{
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
            if($v['state']!=='preparing'||$v['method']!=='jpeg'){return new WP_Error('CLAIM_CONFLICT');}
            $bundle=WP_Seed_Pixel_Format_Conversion::record($id);
            if(is_array($bundle)){$v['delegate']=array('job_id'=>(int)$bundle['item']['job_id'],'generation'=>$bundle['record']['generation']);}
            if(is_wp_error($result)){return self::store($id,$v,'review',$result->get_error_code());}
            if(!$bundle||is_wp_error($bundle)||$bundle['record']['before']!==$v['before']||!WP_Seed_Pixel_Format_Processor::quality_passed($result['candidate'])){return self::store($id,$v,'review','QUALITY_REJECTED');}
            $c=$result['candidate'];if($p['target_bytes']&&$c['bytes']>$p['target_bytes']){return self::store($id,$v,'review','TARGET_UNREACHABLE');}
            $v['delegate']['profile']=$result['selected_profile'];$v['candidate_path']=$bundle['directory'].'/new-master.jpg';
            $v['descriptor']=array('method'=>'jpeg','attachment_id'=>(int)$id,'source_sha256'=>$v['source_sha256'],'sha256'=>$c['sha256'],'bytes'=>$c['bytes'],'width'=>$c['width'],'height'=>$c['height'],'lossless'=>false,'metadata_removal_approved'=>(bool)$c['provenance_lost'],'palette_entries'=>0);
            return self::store($id,$v,'awaiting_confirmation');
        }finally{self::unlock($locks);}
    }
    public static function validate($path,array $d) {
        $root=defined('WP_SEED_PIXEL_RECOVERY_ROOT')?realpath(WP_SEED_PIXEL_RECOVERY_ROOT):false;$real=is_string($path)?realpath($path):false;
        if(!$root||!$real||!str_starts_with($real,$root.'/')||is_link($path)||!is_file($path)||lstat($path)['nlink']!==1
            ||!in_array($d['method']??'',array('lossless','jpeg'),true)||hash_file('sha256',$path)!==($d['sha256']??null)||filesize($path)!==($d['bytes']??null)){return new WP_Error('CANDIDATE_INVALID');}
        $i=getimagesize($path);return $i&&$i[0]===$d['width']&&$i[1]===$d['height']&&$i[2]===($d['method']==='jpeg'?IMAGETYPE_JPEG:IMAGETYPE_PNG)?$d:new WP_Error('CANDIDATE_INVALID');
    }
    public static function confirm($id,$sha,$confirmed) {
        if(!self::allowed($id)||$confirmed!==true){return new WP_Error('PERMISSION_DENIED');}
        $locks=self::locks($id);if(is_wp_error($locks)){return $locks;}
        try{
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
            if(in_array($v['state'],array('applied','restored'),true)){return WP_Seed_Pixel_Jobs::status($v['replacement_job']);}
            if(($v['descriptor']['sha256']??'')!==$sha){return new WP_Error('PNG_CONSENT_REQUIRED');}
            if($v['state']==='awaiting_confirmation'){
                $p=WP_Seed_Pixel_PNG_Import::settings();if(!$p['enabled']||!in_array($v['source_sha256'],$p['source_hashes'],true)){return new WP_Error('POLICY_REVOKED');}
                $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$v['before']){return new WP_Error('SOURCE_CHANGED');}
                $valid=self::validate($v['candidate_path'],$v['descriptor']);if(is_wp_error($valid)){return $valid;}
                $a=array('mode'=>'native_import_local','attachment_id'=>(int)$id,'source_sha256'=>$v['source_sha256'],'before_hash'=>hash('sha256',wp_json_encode($fresh)),
                    'descriptor_hash'=>hash('sha256',wp_json_encode($v['descriptor'])),'policy_hash'=>hash('sha256',wp_json_encode($v['policy'])));$a['signature']=self::sign($a);
                $old=$v;$v['state']='admitting';$v['authorization']=$a;$v['audit'][]=array('event'=>'method_confirmed','method'=>$v['method'],'at'=>time(),'actor'=>get_current_user_id());
                if(!update_post_meta($id,WP_Seed_Pixel_PNG_Import::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
            }elseif(!in_array($v['state'],array('admitting','approved'),true)||!WP_Seed_Pixel_PNG_Import::valid_approval($v['authorization']??null)){return new WP_Error('CLAIM_CONFLICT');}
        }finally{self::unlock($locks);}
        do_action('wp_seed_pixel_png_import_reserved',(int)$id);
        if($v['method']==='jpeg'){
            $r=WP_Seed_Pixel_Format_Conversion::convert($id,$v['delegate']['generation'],true,!empty($v['policy']['metadata_consent']),$v['delegate']['profile'],false);
            if(is_wp_error($r)){return $r;}$v['replacement_job']=$r['job_id'];$stored=self::store($id,$v,'applied');return is_wp_error($stored)?$stored:WP_Seed_Pixel_Jobs::status($r['job_id']);
        }
        $r=WP_Seed_Pixel_Jobs::replace_import_lossless($id,$v['descriptor'],536870912,$v['authorization']);if(is_wp_error($r)){return $r;}
        $v['replacement_job']=(int)$r['id'];$stored=self::store($id,$v,'approved');return is_wp_error($stored)?$stored:$r;
    }
    public static function step($id) {
        if(!self::allowed($id)){return new WP_Error('PERMISSION_DENIED');}$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        if($v['method']==='jpeg'||empty($v['replacement_job'])){
            if(!in_array($v['state'],array('admitting','approved','applied','restored'),true)){return new WP_Error('PNG_CONSENT_REQUIRED');}
            return self::confirm($id,$v['descriptor']['sha256'],true);
        }
        $r=WP_Seed_Pixel_Jobs::step($v['replacement_job']);if(is_wp_error($r)){return $r;}
        if(($r['status']??'')==='completed'){global $wpdb;$stage=$wpdb->get_var($wpdb->prepare('SELECT stage FROM '.WP_Seed_Pixel_Job_Store::table('items')." WHERE job_id=%d AND attachment_id=%d AND kind='operation'",$v['replacement_job'],$id));$stored=self::store($id,$v,$stage==='rolled_back'?'restored':'applied');if(is_wp_error($stored)){return $stored;}}
        elseif(in_array($r['status']??'',array('completed_errors','failed_systemic','cancelled'),true)){return self::store($id,$v,'review','REPLACEMENT_REVIEW');}
        return $r;
    }
    public static function restore($id) {
        if(!self::allowed($id)){return new WP_Error('PERMISSION_DENIED');}$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        $r=$v['method']==='jpeg'?WP_Seed_Pixel_Format_Conversion::restore($id,$v['delegate']['generation']):WP_Seed_Pixel_Jobs::restore_master($v['replacement_job']??0);
        if(!is_wp_error($r)){$stored=self::store($id,$v,'restored');if(is_wp_error($stored)){return $stored;}}return $r;
    }
    public static function cancel($id) {
        if(!self::allowed($id,true)){return new WP_Error('PERMISSION_DENIED');}$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
        if(!empty($v['replacement_job'])||$v['state']==='admitting'){return new WP_Error('JOB_REQUIRED');}
        if($v['method']==='jpeg'&&!empty($v['delegate'])){$r=WP_Seed_Pixel_Format_Conversion::discard($id,$v['delegate']['generation']);if(is_wp_error($r)){return $r;}}
        wp_clear_scheduled_hook('wp_seed_pixel_png_import',array((int)$id));return self::store($id,$v,'cancelled');
    }
}
