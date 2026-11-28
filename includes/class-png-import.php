<?php
defined('ABSPATH') || exit;

/** Opt-in source-scoped coordinator. Pixel Jobs remains the only publication engine. */
final class WP_Seed_Pixel_PNG_Import {
    const OPTION='wp_seed_pixel_png_import';
    const META='_seed_pixel_png_import';
    private static $seen=array();
    private static $automatic_unit=false;
    public static function local() { return wp_get_environment_type()==='local' && in_array(wp_parse_url(home_url(),PHP_URL_HOST),array('localhost','127.0.0.1','::1'),true); }
    public static function available() { return WP_Seed_Pixel_PNG_Import_Admission::available(); }
    public static function boot() {
        add_filter('wp_handle_upload',array(__CLASS__,'uploaded'),70,2);
        add_action('add_attachment',array(__CLASS__,'created'),1);
        add_filter('wp_generate_attachment_metadata',array(__CLASS__,'generated'),PHP_INT_MAX,3);
        add_action('wp_seed_pixel_png_import',array(__CLASS__,'scheduled'));
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_post_wp_seed_pixel_png_import',array(__CLASS__,'action'));
        add_action('admin_post_wp_seed_pixel_png_preview',array(__CLASS__,'preview'));
        add_filter('manage_media_columns',static function($columns){$columns['pixel_png_import']='Pixel PNG';return $columns;});
        add_action('manage_media_custom_column',static function($column,$id){if($column==='pixel_png_import'){$v=get_post_meta($id,self::META,true);if(is_array($v)){echo esc_html($v['state']??'');}}},10,2);
    }
    public static function settings() {
        $defaults=array('enabled'=>false,'source_hashes'=>array(),'opaque_strategy'=>'compare','transparent_strategy'=>'lossless','max_width'=>0,'palette'=>0,'target_bytes'=>0,'quality'=>'high','metadata_consent'=>false,'alpha_consent'=>false,'backend'=>array(),'profile'=>'legacy');
        $v=get_option(self::OPTION,array());return is_array($v)?array_merge($defaults,$v):$defaults;
    }
    public static function configure(array $p) {
        if(!self::available()||!current_user_can('manage_options')){return new WP_Error('PERMISSION_DENIED');}
        $d=self::settings();if(array_diff_key($p,$d)){return new WP_Error('POLICY_INVALID');}$v=array_merge($d,$p);
        if(!in_array($v['profile'],array('legacy','pilot-q64','editorial'),true)||!is_array($v['backend'])){return new WP_Error('POLICY_INVALID');}
        if(!self::local()&&($v['backend']['type']??'')!=='imagick'){return new WP_Error('BACKEND_UNAVAILABLE');}
        if(!is_bool($v['enabled'])||!is_bool($v['metadata_consent'])||!is_bool($v['alpha_consent'])||!is_array($v['source_hashes'])||count($v['source_hashes'])>100
            ||!in_array($v['opaque_strategy'],array('compare','png_only'),true)||!in_array($v['transparent_strategy'],array('lossless','palette'),true)
            ||!in_array($v['quality'],array('high','balanced','maximum'),true)||!is_int($v['max_width'])||$v['max_width']<0||$v['max_width']>8192
            ||!is_int($v['palette'])||!in_array($v['palette'],array(0,64,128,192,256),true)||!is_int($v['target_bytes'])||$v['target_bytes']<0||$v['target_bytes']>16777216){return new WP_Error('POLICY_INVALID');}
        foreach($v['source_hashes'] as $hash){if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)){return new WP_Error('POLICY_INVALID');}}
        // An empty scope enrolls nothing; the upload form can explicitly add one source.
        update_option(self::OPTION,$v,false);return get_option(self::OPTION)===$v?$v:new WP_Error('STORE_FAILED');
    }
    public static function uploaded($upload,$context='upload') {
        if(!self::available()||!in_array($context,array('upload','sideload'),true)||!is_array($upload)||!empty($upload['error'])||empty($upload['file'])){return $upload;}
        $p=self::settings();if(!$p['enabled']||!current_user_can('manage_options')){return $upload;}
        $path=WP_Seed_Pixel_Files::path($upload['file']);$info=is_wp_error($path)?false:@getimagesize($path);
        if($info&&$info[2]===IMAGETYPE_PNG&&in_array(hash_file('sha256',$path),$p['source_hashes'],true)){self::$seen[wp_normalize_path($path)]=array('policy'=>$p,'source_sha256'=>hash_file('sha256',$path));}
        return $upload;
    }
    public static function created($id) {
        $path=wp_normalize_path((string)get_attached_file($id));$entry=self::$seen[$path]??null;unset(self::$seen[$path]);
        if(!$entry||!current_user_can('edit_post',$id)||!hash_equals($entry['source_sha256'],hash_file('sha256',$path))){return;}
        $site=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($site)){return;}
        try{
            $grant=WP_Seed_Pixel_PNG_Import_Admission::issue($id,$entry['source_sha256'],$entry['policy']);
            if(is_wp_error($grant)){return;}
            add_post_meta($id,self::META,array('state'=>'imported','source_sha256'=>$entry['source_sha256'],'policy'=>$entry['policy'],'actor'=>get_current_user_id(),'plan_job'=>0,'replacement_job'=>0,'grant'=>$grant,'audit'=>array(array('event'=>'import_admitted','at'=>time(),'actor'=>get_current_user_id()))),true);
        }finally{WP_Seed_Pixel_Files::unlock($site);}
    }
    public static function owns($id) {$v=get_post_meta($id,self::META,true);return is_array($v)
        &&(!WP_Seed_Pixel_PNG_Import_Admission::manual($v)||!in_array($v['state']??'',array('cancelled','unchanged','restored'),true))
        &&WP_Seed_Pixel_PNG_Import_Admission::valid($id,$v,true);}
    public static function generated($metadata,$id,$context='update') {
        $v=get_post_meta($id,self::META,true);
        if(self::owns($id)&&$context==='create'&&is_array($v)&&$v['state']==='imported'){
            $v['state']='queued';update_post_meta($id,self::META,$v);
            if(!wp_next_scheduled('wp_seed_pixel_png_import',array((int)$id))){wp_schedule_single_event(time()+15,'wp_seed_pixel_png_import',array((int)$id));}
        }
        return $metadata;
    }
    public static function scheduled($id) {
        if(!wp_doing_cron()||!doing_action('wp_seed_pixel_png_import')||!is_int($id)||$id<1){return;}
        $v=get_post_meta($id,self::META,true);if(!is_array($v)){return;}
        if(self::automatic($v)){self::run_automatic($id,$v);return;}
        if(!self::available()||WP_Seed_Pixel_PNG_Import_Admission::manual($v)){return;}
        $old=get_current_user_id();$actor=(int)($v['actor']??0);
        if(($old&&$old!==$actor)||!self::worker_can($actor,$id)||!WP_Seed_Pixel_PNG_Import_Admission::valid($id,$v,true)){return;}
        try{
            wp_set_current_user($actor);
            if(($v['state']??'')==='admitting'&&!empty($v['derivative_stage'])&&self::valid_approval($v['authorization']??null)){$r=self::confirm((int)$id,$v['descriptor']['sha256'],true);if(!is_wp_error($r)&&($r['state']??'')==='admitting'){self::schedule((int)$id);}return;}
            if(($v['state']??'')==='admitting'){$r=self::reconcile((int)$id);if(is_wp_error($r)){return;}$v=$r;}
            if(($v['state']??'')==='approved'){
                $r=self::step((int)$id);if(!is_wp_error($r)&&!in_array($r['status']??'',array('completed','completed_errors','cancelled','failed_systemic'),true)){self::schedule((int)$id);}
            }else{$r=self::prepare((int)$id);if(!is_wp_error($r)&&($r['state']??'')==='preparing'){self::schedule((int)$id);}}
        }finally{wp_set_current_user($old);}
    }
    private static function schedule($id){return wp_next_scheduled('wp_seed_pixel_png_import',array($id))||wp_schedule_single_event(time()+15,'wp_seed_pixel_png_import',array($id));}
    public static function permitted($id,$cancellation=false){
        $v=get_post_meta($id,self::META,true);
        return current_user_can('manage_options')&&current_user_can('upload_files')&&current_user_can('edit_post',$id)
            &&is_array($v)&&(!WP_Seed_Pixel_PNG_Import_Admission::manual($v)||(int)$v['actor']===get_current_user_id()
                ||(self::automatic($v)&&in_array($v['state']??'',array('applied','restored'),true)&&!empty($v['replacement_job'])))
            &&WP_Seed_Pixel_PNG_Import_Admission::valid($id,$v,true,$cancellation);
    }
    public static function manual_eligible($id) {
        return WP_Seed_Pixel_PNG_Import_Admission::manual_available() && get_post_type($id)==='attachment'
            && get_post_mime_type($id)==='image/png' && current_user_can('manage_options')
            && current_user_can('upload_files') && current_user_can('edit_post',$id);
    }
    public static function media_policy() {
        $defaults=array('lossy'=>true,'auto_lossy'=>false,'auto_metadata'=>false,'revision'=>'','target_bytes'=>500000,'palette'=>256,'resize'=>true,
            'priority'=>'balanced','min_psnr'=>0,'alpha'=>'bounded','warn_visual'=>true);
        $saved=get_option('wp_seed_pixel_media_png_policy',array());
        if (is_array($saved)&&in_array($saved['priority']??null,array('weight','fidelity'),true)) {
            $saved['priority']='balanced'; // Do not turn a legacy priority into a new aggressive opt-in.
        }
        $checked=is_array($saved)?self::media_options($saved,$defaults):null;
        if(!is_array($checked)){return $defaults;}
        if(is_string($saved['revision']??null)&&preg_match('/^[a-f0-9]{32}$/D',$saved['revision'])){$checked['revision']=$saved['revision'];}
        else{$checked['auto_lossy']=false;$checked['auto_metadata']=false;}
        return $checked;
    }
    private static function media_options(array $input,array $defaults) {
        $p=$defaults;
        foreach(array('lossy','auto_lossy','auto_metadata','resize','warn_visual') as $key){
            if(!array_key_exists($key,$input)){continue;}
            if(!in_array($input[$key],array(true,false,'0','1'),true)){return new WP_Error('POLICY_INVALID');}
            $p[$key]=(bool)$input[$key];
        }
        foreach(array('target_bytes'=>array(10000,16777216),'palette'=>array(16,256),'min_psnr'=>array(0,60)) as $key=>[$min,$max]){
            if(!array_key_exists($key,$input)){continue;}
            $v=$input[$key];
            if(!(is_int($v)||(is_string($v)&&ctype_digit($v)))||(int)$v<$min||(int)$v>$max){return new WP_Error('POLICY_INVALID');}
            $p[$key]=(int)$v;
        }
        foreach(array('priority'=>array('balanced','aggressive','strict'),'alpha'=>array('bounded','mask','exact')) as $key=>$values){
            if(!array_key_exists($key,$input)){continue;}
            if(!in_array($input[$key],$values,true)){return new WP_Error('POLICY_INVALID');}
            $p[$key]=$input[$key];
        }
        return $p;
    }
    public static function save_media_policy(array $input) {
        if(!WP_Seed_Pixel_PNG_Import_Admission::manual_available()||!current_user_can('manage_options')){return new WP_Error('PERMISSION_DENIED');}
        $lock=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($lock)){return $lock;}
        try{
            $old=self::media_policy();$p=self::media_options($input,$old);if(is_wp_error($p)){return $p;}
            if($p===$old){return $old;}
            $p['revision']=bin2hex(random_bytes(16));
            update_option('wp_seed_pixel_media_png_policy',$p,false);
            return get_option('wp_seed_pixel_media_png_policy')===$p?$p:new WP_Error('STORE_FAILED');
        }finally{WP_Seed_Pixel_Files::unlock($lock);}
    }
    public static function automatic_policy(array $settings) {
        $p=self::media_policy();
        return $settings['mode']==='process'&&in_array('png',$settings['formats'],true)
            &&($p['priority']==='strict'||($p['lossy']&&$p['auto_lossy']))&&!empty($p['revision'])?$p:null;
    }
    public static function automatic(array $v) {
        return WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&isset($v['policy']['automatic_generation']);
    }
    private static function worker_can($actor,$id) {
        return $actor>0&&get_post_type($id)==='attachment'&&get_post_mime_type($id)==='image/png'
            &&user_can($actor,'manage_options')&&user_can($actor,'upload_files')&&user_can($actor,'edit_post',$id);
    }
    private static function automatic_current(array $v) {
        $s=WP_Seed_Pixel_Future_Uploads::settings();$p=$v['policy'];
        return $s['generation']===$p['automatic_generation']&&$s['actor_id']===(int)$v['actor']
            &&self::automatic_policy($s)===($p['media_options']??null);
    }
    public static function automatic_graph_policy(array $authorization) {
        $v=get_post_meta((int)($authorization['attachment_id']??0),self::META,true);
        if(!is_array($v)||!self::automatic($v)
            ||($authorization!==($v['authorization']??null)&&$authorization!==($v['planning_authorization']??null))){return null;}
        return (bool)($v['policy']['media_options']['auto_metadata']??false);
    }
    private static function run_automatic($id,array $v) {
        $state=$v['state']??'';$actor=(int)($v['actor']??0);$old=get_current_user_id();
        if(!in_array($state,array('queued','preparing','awaiting_confirmation','admitting','approved'),true)
            ||($old&&$old!==$actor)||!WP_Seed_Pixel_PNG_Import_Admission::valid($id,$v,true,true)){return;}
        $durable=in_array($state,array('admitting','approved'),true);
        if(!self::worker_can($actor,$id)||(!$durable&&!self::automatic_current($v))
            ||!WP_Seed_Pixel_PNG_Import_Admission::valid($id,$v,true)){
            if(!$durable){self::automatic_stop($id,$v,'AUTO_POLICY_REVOKED');}
            return;
        }
        // Persist the next tick before any heavy work; a killed FPM worker cannot lose the wake-up.
        if(!self::schedule($id)){self::automatic_stop($id,$v,'AUTO_SCHEDULE_FAILED');return;}
        if(self::$automatic_unit){return;}
        self::$automatic_unit=true;
        try{
            wp_set_current_user($actor);
            if($state==='approved'){$r=self::step($id);}
            elseif($state==='awaiting_confirmation'||$state==='admitting'){$r=self::confirm($id,$v['descriptor']['sha256'],true,true);}
            else{$r=self::prepare($id);}
        }finally{wp_set_current_user($old);}
        if(is_wp_error($r)&&!in_array($r->get_error_code(),array('LOCKED','pixel_locked','CHECKPOINT_PENDING','CLAIM_CONFLICT'),true)){
            $fresh=get_post_meta($id,self::META,true);
            if(is_array($fresh)){self::automatic_stop($id,$fresh,$r->get_error_code());}
        }
    }
    private static function automatic_stop($id,array $v,$code) {
        $locks=self::lock($id);if(is_wp_error($locks)){self::schedule($id);return;}
        try{
            if(self::automatic($v)&&get_post_meta($id,self::META,true)===$v
                &&in_array($v['state']??'',array('queued','preparing','awaiting_confirmation'),true)){self::fail($id,$v,$code);}
        }finally{self::unlock($locks);}
    }
    public static function start_automatic($id,array $settings,array $marker) {
        if(!wp_doing_cron()||!doing_action('wp_seed_pixel_future_job')||!self::worker_can(get_current_user_id(),$id)
            ||get_current_user_id()!==$settings['actor_id']||!self::automatic_policy($settings)
            ||!WP_Seed_Pixel_Future_Uploads::valid_auto_marker($id,$settings,$marker)){return new WP_Error('AUTO_POLICY_REVOKED');}
        if(self::$automatic_unit){return new WP_Error('LOCKED');}
        self::$automatic_unit=true;
        if(!self::schedule($id)){return new WP_Error('AUTO_SCHEDULE_FAILED');}
        $p=self::automatic_policy($settings);
        return self::start_media($id,array('png_method'=>'palette','prepare_metadata'=>'1','prepare_lossy'=>'1'),$p,$settings,$marker);
    }
    public static function manual_processor_allowed($id) {
        return is_int($id)&&$id>0&&WP_Seed_Pixel_Authority::valid(0)&&WP_Seed_Pixel_Authority::valid($id)
            &&self::permitted($id)&&WP_Seed_Pixel_PNG_Import_Admission::manual((array)get_post_meta($id,self::META,true));
    }
    public static function reviewed_alpha($id) {
        $pins=defined('WP_SEED_PIXEL_REVIEWED_ALPHA')?WP_SEED_PIXEL_REVIEWED_ALPHA:array();
        $pin=is_array($pins)?($pins[(int)$id]??null):null;
        if(!is_array($pin)||array_keys($pin)!==array('source_sha256','sha256','bytes','width','height','palette_entries')){return null;}
        foreach(array('source_sha256','sha256') as $k){if(!is_string($pin[$k])||!preg_match('/^[a-f0-9]{64}$/D',$pin[$k])){return null;}}
        foreach(array('bytes'=>500000,'width'=>4096,'height'=>4096,'palette_entries'=>256) as $k=>$limit){
            if(!is_int($pin[$k])||$pin[$k]<1||$pin[$k]>$limit){return null;}
        }
        return $pin;
    }
    private static function reviewed_alpha_retained() {
        $retention=WP_Seed_Pixel_Retention::settings();
        return is_array($retention)&&($retention['mode']??null)==='permanent';
    }
    public static function start_manual($id, array $input, $upload=null) {
        return self::start_media($id,$input,null,array(),array(),$upload);
    }
    private static function start_media($id,array $input,$auto=null,array $settings=array(),array $marker=array(),$upload=null) {
        if(!self::manual_eligible($id)){return new WP_Error('PERMISSION_DENIED');}
        $method=$input['png_method']??'';
        if(!in_array($method,array('lossless','palette'),true)){return new WP_Error('POLICY_INVALID');}
        $width=$target=0;$palette=0;$options=self::media_policy();
        if($method==='palette'){
            $options=self::media_options(array_intersect_key($input,array_flip(array('target_bytes','palette','resize','priority','min_psnr','alpha'))),$options);
            if(is_wp_error($options)){return $options;}
            if($options['priority']!=='strict'){
                if(!$options['lossy']){return new WP_Error('LOSSY_DISABLED');}
                if(($input['prepare_metadata']??'')!=='1'||($input['prepare_lossy']??'')!=='1'){return new WP_Error('PNG_CONSENT_REQUIRED');}
            }
            $raw=$input['max_width']??'';
            if(!is_string($raw)||($raw!==''&&(!ctype_digit($raw)||(int)$raw<320||(int)$raw>4096))){return new WP_Error('POLICY_INVALID');}
            $width=(int)$raw;$target=$options['target_bytes'];$palette=$options['palette'];
            if($width&&!$options['resize']){return new WP_Error('DIMENSION_CONFLICT');}
        }
        $locks=self::lock($id);if(is_wp_error($locks)){return $locks;}
        try{
            global $wpdb;
            $old=get_post_meta($id,self::META,true);
            if($auto!==null&&(WP_Seed_Pixel_Future_Uploads::settings()!==$settings||self::automatic_policy($settings)!==$auto
                ||!WP_Seed_Pixel_Future_Uploads::valid_auto_marker($id,$settings,$marker))){return new WP_Error('AUTO_POLICY_REVOKED');}
            if($auto!==null&&is_array($old)&&self::automatic($old)&&($old['policy']['automatic_generation']??null)===$settings['generation']){return $old;}
            if($auto!==null&&$old){return new WP_Error('CLAIM_CONFLICT');}
            if($old&&(!is_array($old)||!WP_Seed_Pixel_PNG_Import_Admission::manual($old)
                ||!self::permitted($id,true)||!in_array($old['state']??'',array('cancelled','unchanged'),true)||!empty($old['replacement_job']))){
                return new WP_Error('CLAIM_CONFLICT');
            }
            if(!self::manual_metadata_available($id)){return new WP_Error('METADATA_RECOVERY_RETAINED');}
            $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
            $items=WP_Seed_Pixel_Job_Store::table('items');
            $active=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $items WHERE attachment_id=%d AND kind='operation' AND stage NOT IN ('purged','rolled_back','cancelled','skipped','failed')",$id));
            if($wpdb->last_error||$active===null||(int)$active!==0){return new WP_Error('CLAIM_CONFLICT');}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($before)){return $before;}
            $review=null;
            if($upload!==null){
                $pin=self::reviewed_alpha($id);
                if(!$pin||!is_array($upload)||!current_user_can('upload_files')||$auto!==null||$method!=='palette'||$options['priority']!=='balanced'
                    ||$options['alpha']!=='bounded'||!$options['resize']||$options['min_psnr']!==0||$target!==500000||$palette!==256||$width!==$pin['width']
                    ||$pin['source_sha256']!==$before['sha256']||$pin['width']>$before['width']||$pin['height']>$before['height']
                    ||$pin['bytes']>=$before['bytes']||!self::reviewed_alpha_retained()){
                    return new WP_Error('CANDIDATE_INVALID');
                }
                $tmp=$upload['tmp_name']??null;
                if(($upload['error']??null)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_uploaded_file($tmp)){return new WP_Error('CANDIDATE_INVALID');}
                $review=$pin+array('attachment_id'=>(int)$id,'target_bytes'=>$target,'lossless'=>false,'metadata_removal_approved'=>true,
                    'processor'=>'native-import-png64-1','media_manual'=>true);
                $checked=self::validate_candidate($tmp,$review);if(is_wp_error($checked)){return $checked;}
                $parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
                $space=WP_Seed_Pixel_Storage_Budget::admit(16777216+$pin['bytes'],$parent);if(is_wp_error($space)){return $space;}
                $dir=$parent.'/import-'.(int)$id.'-'.bin2hex(random_bytes(8));$path=$dir.'/reviewed.png';
                if(!mkdir($dir,0700)||!move_uploaded_file($tmp,$path)||!chmod($path,0600)){return new WP_Error('WRITE_FAILED');}
                $checked=self::validate_candidate($path,$review);if(is_wp_error($checked)){return $checked;}
            }
            if($auto!==null){
                if($before['sha256']!==$marker['auto_png']['source']||WP_Seed_Pixel_Metadata_Uploads::blocks_optimizer($id)){return new WP_Error('SOURCE_CHANGED');}
                $scan=WP_Seed_Pixel_Metadata_Public_Graph::plan($before);
                if(is_wp_error($scan)){return $scan;}
                if(!$scan['admissible']){return new WP_Error($scan['blockers'][0]['code']);}
                if($auto['priority']!=='strict'&&!$auto['auto_metadata']&&!$scan['no_op']){return new WP_Error('AUTO_METADATA_CONSENT');}
                $options=$auto;$target=$auto['target_bytes'];$palette=$auto['palette'];
                $capacity=$settings['capacity_bytes']?:WP_Seed_Pixel_Workflow::capacity(array($id));
                if(is_wp_error($capacity)){return $capacity;}
            }
            $p=array('entry'=>'media','profile'=>'editorial','opaque_strategy'=>'png_only','transparent_strategy'=>$method,
                'max_width'=>$width,'palette'=>$palette,'target_bytes'=>$target,'quality'=>'balanced',
                'metadata_consent'=>$method==='palette','alpha_consent'=>$method==='palette','backend'=>array('type'=>'imagick'),
                'media_options'=>$options);
            if($auto!==null){$p['automatic_generation']=$settings['generation'];$p['automatic_capacity']=$capacity;}
            if($review!==null){$p['reviewed_alpha']=$pin;}
            $grant=WP_Seed_Pixel_PNG_Import_Admission::issue($id,$before['sha256'],$p);if(is_wp_error($grant)){return $grant;}
            $v=array('state'=>'queued','actor'=>get_current_user_id(),'source_sha256'=>$before['sha256'],'policy'=>$p,'grant'=>$grant,'before'=>$before);
            if($review!==null){$v+=array('preparation_dir'=>$dir,'candidate_path'=>$path,'descriptor'=>$review);}
            $ok=$old?update_post_meta($id,self::META,$v,$old):add_post_meta($id,self::META,$v,true);
            return $ok?$v:new WP_Error('CLAIM_CONFLICT');
        }finally{self::unlock($locks);}
    }
    private static function manual_metadata_available($id){
        if(!WP_Seed_Pixel_Metadata_Uploads::blocks_optimizer($id)){return true;}
        // A current provenance refusal that never started a job has no recovery to protect.
        $v=get_post_meta($id,WP_Seed_Pixel_Metadata_Uploads::META,true);
        return is_array($v)&&($v['job_id']??null)===0&&WP_Seed_Pixel_Metadata_Uploads::review_reason($id)==='METADATA_PROVENANCE';
    }
    private static function lock($id) {
        $site=WP_Seed_Pixel_Files::lock(0);if(is_wp_error($site)){return $site;}
        $image=WP_Seed_Pixel_Files::lock($id);if(is_wp_error($image)){WP_Seed_Pixel_Files::unlock($site);return $image;}
        return array($site,$image);
    }
    private static function unlock(array $locks) {WP_Seed_Pixel_Files::unlock($locks[1]);WP_Seed_Pixel_Files::unlock($locks[0]);}
    public static function update_pending() {
        global $wpdb;
        $rows=$wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s LIMIT 1001",self::META));
        if($wpdb->last_error||count($rows)>1000){return new WP_Error('pixel_update_jobs_unknown');}
        foreach($rows as $row){$v=maybe_unserialize($row);if(!is_array($v)||!in_array($v['state']??'',array('imported','queued','preparing','admitting','approved','awaiting_confirmation','applied','review','cancelled','restored','unchanged'),true)){return new WP_Error('pixel_update_jobs_unknown');}if(in_array($v['state'],array('imported','queued','preparing','admitting','approved'),true)){return true;}}
        return false;
    }
    private static function plan_status($id,array $v,$status) {
        if(empty($v['plan_job'])){return;}
        global $wpdb;
        $wpdb->update(WP_Seed_Pixel_Job_Store::table('jobs'),array('status'=>$status,'updated'=>time()),array('id'=>(int)$v['plan_job'],'kind'=>'png_import','source_id'=>(int)$id));
    }
    private static function fail($id,array $v,$code) {$v['state']='review';$v['error']=$code;update_post_meta($id,self::META,$v);self::plan_status($id,$v,'completed_errors');return new WP_Error($code);}
    private static function image_policy(array $p){return array_intersect_key($p,array_flip(array('opaque_strategy','transparent_strategy','max_width','palette','target_bytes','quality','metadata_consent','alpha_consent','backend','profile')));}
    private static function policy_current(array $v) {
        if(self::automatic($v)){return self::permitted((int)$v['grant']['attachment_id'])&&self::automatic_current($v);}
        if(WP_Seed_Pixel_PNG_Import_Admission::manual($v)){
            $id=(int)($v['grant']['attachment_id']??0);
            return self::permitted($id)&&(!isset($v['policy']['reviewed_alpha'])||($v['policy']['reviewed_alpha']===self::reviewed_alpha($id)
                &&self::reviewed_alpha_retained()));
        }
        if(($v['policy']['profile']??'')==='approved-bundle'){
            return WP_Seed_Pixel_PNG_Bundle::enabled()&&($v['policy']['bundle_hash']??null)===($v['bundle_request_hash']??null);
        }
        $current=self::settings();return $current['enabled']&&$current['metadata_consent']&&$current['alpha_consent']
            &&in_array($v['source_sha256'],$current['source_hashes'],true)&&self::image_policy($v['policy'])===self::image_policy($current);
    }
    public static function processor_policy(array $p,$sha,$derivative=false,$id=0) {
        $editorial=($p['profile']??'legacy')==='editorial';
        if($editorial&&$p['transparent_strategy']!=='palette'){return new WP_Error('POLICY_PREVIEW_ONLY');}
        if(!$editorial&&($p['opaque_strategy']!=='png_only'||$p['transparent_strategy']!=='palette'||$p['palette']!==64||$p['target_bytes']!==500000)){return new WP_Error('POLICY_PREVIEW_ONLY');}
        if(!$p['metadata_consent']||!$p['alpha_consent']){return new WP_Error('PNG_CONSENT_REQUIRED');}
        $colors=$p['palette']?:array('high'=>256,'balanced'=>128,'maximum'=>64)[$p['quality']];
        if(($p['entry']??'')==='media'){
            $o=$p['media_options']??null;
            $options=array('manual_id'=>(int)$id);
            if($o){
                if($derivative&&isset($p['reviewed_alpha'])){
                    // Reserve a low-opacity ramp only for derivatives of explicitly reviewed masters.
                    $colors=min($colors,240);$options['protect_weak_alpha']=true;
                }
                return $options+array('png_only'=>true,'palette'=>$colors,'target_bytes'=>$p['target_bytes'],
                    'resize_allowed'=>!$derivative&&$o['resize'],'max_width'=>$derivative?0:$p['max_width'],
                    'metadata_approval'=>$sha,'alpha_loss_approved'=>true,'backend'=>$p['backend'],
                    'dithers'=>array(0.0,0.15),'min_psnr'=>$o['min_psnr']?:null,'priority'=>$o['priority'],
                    'alpha_mode'=>$o['alpha'],'progressive'=>true,'derivative'=>$derivative);
            }
        }
        return array('png_only'=>true,'palette'=>$colors,'target_bytes'=>$p['target_bytes'],'resize_allowed'=>!$derivative&&(($p['entry']??'')!=='media'||$p['max_width']>0),
            'max_width'=>$derivative?0:$p['max_width'],'metadata_approval'=>$sha,'alpha_loss_approved'=>true,'backend'=>$p['backend'],
            'dithers'=>array(0.15),'min_psnr'=>$editorial?array('high'=>40,'balanced'=>32,'maximum'=>24)[$p['quality']]:null)+($options??array());
    }
    public static function prepare($id,$palette_only=false) {
        if(!$palette_only&&WP_Seed_Pixel_PNG_Import_Methods::needed($id)){return WP_Seed_Pixel_PNG_Import_Methods::prepare($id);}
        if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
        $lock=self::lock($id);if(is_wp_error($lock)){return $lock;}
        try{
            if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
            $v=get_post_meta($id,self::META,true);if(!empty($v['replacement_job'])||in_array($v['state'],array('awaiting_confirmation','admitting','approved','applied','cancelled','restored','unchanged'),true)){return $v;}
            if(($v['policy']['profile']??'')==='approved-bundle'&&!isset($v['bundle_hash'])){return $v;}
            if(isset($v['bundle_hash'])){if(!self::policy_current($v)){return new WP_Error('POLICY_REVOKED');}return self::finish_private_graph($id,$v);}
            $current=self::settings();$manual=WP_Seed_Pixel_PNG_Import_Admission::manual($v);
            if(self::automatic($v)&&!self::automatic_current($v)){return self::fail($id,$v,'AUTO_POLICY_REVOKED');}
            if(!$manual&&(!$current['enabled']||!in_array($v['source_sha256'],$current['source_hashes'],true))){return self::fail($id,$v,'POLICY_REVOKED');}
            $p=$v['policy'];
            if(isset($p['reviewed_alpha'])&&!self::policy_current($v)){return self::fail($id,$v,'POLICY_REVOKED');}
            if(!$manual&&self::image_policy($p)!==self::image_policy($current)){return self::fail($id,$v,'POLICY_CHANGED');}
            if(isset($v['planning_authorization'])){return self::finish_private_graph($id,$v);}
            $processorPolicy=self::processor_policy($p,$v['source_sha256'],false,$id);
            if(is_wp_error($processorPolicy)){return self::fail($id,$v,$processorPolicy->get_error_code());}
            $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($before)){return self::fail($id,$v,$before->get_error_code());}
            if(!hash_equals($v['source_sha256'],$before['sha256'])){return self::fail($id,$v,'SOURCE_CHANGED');}
            if(isset($v['before'])&&$v['before']!==$before){return self::fail($id,$v,'SOURCE_CHANGED');}
            $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
            if(empty($v['plan_job'])){$job=WP_Seed_Pixel_Job_Store::insert_job('png_import',$id,array('version'=>1,'source_sha256'=>$v['source_sha256'],'import_policy'=>$p),1);if(is_wp_error($job)){return $job;}$v['plan_job']=$job;}
            $v['state']='preparing';$v['before']=$before;update_post_meta($id,self::META,$v);self::plan_status($id,$v,'running');
            $parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return self::fail($id,$v,$parent->get_error_code());}
            $dir=$v['preparation_dir']??($parent.'/import-'.(int)$id.'-'.bin2hex(random_bytes(8)));
            if(!isset($v['preparation_dir'])){if(!mkdir($dir,0700)){return self::fail($id,$v,'WRITE_FAILED');}$v['preparation_dir']=$dir;update_post_meta($id,self::META,$v);}
            if(!preg_match('~^'.preg_quote($parent,'~').'/import-'.(int)$id.'-[a-f0-9]{16}$~D',$dir)){return self::fail($id,$v,'CHECKPOINT_PATH');}
            if(isset($p['reviewed_alpha'])){
                if(($v['candidate_path']??null)!==$dir.'/reviewed.png'||($v['descriptor']['sha256']??null)!==$p['reviewed_alpha']['sha256']){
                    return self::fail($id,$v,'CANDIDATE_INVALID');
                }
                $checked=self::validate_candidate($v['candidate_path'],$v['descriptor']);
                return is_wp_error($checked)?self::fail($id,$v,$checked->get_error_code()):self::stage_candidate($id,$v);
            }
            $processorPolicy['checkpoint']=array('attachment_id'=>(int)$id,'job_id'=>(int)$v['plan_job'],'before_hash'=>hash('sha256',wp_json_encode($before)),'policy_hash'=>hash('sha256',wp_json_encode($v['policy'])));
            $r=WP_Seed_Pixel_PNG_Import_Processor::prepare(get_attached_file($id,$manual),$dir,$processorPolicy);
            if(is_wp_error($r)&&$r->get_error_code()==='CHECKPOINT_PENDING'){self::plan_status($id,$v,'paused');return $v;}
            if(is_wp_error($r)){
                $code=$r->get_error_code();
                if($manual&&$code==='PNG_IMPORT_PREPARATION_FAILED'){
                    $reason=explode(':',$r->get_error_message(),2)[0];
                    if(in_array($reason,array('QUALITY_FLOOR_NOT_MET','ALPHA_VALIDATION_FAILED','PALETTE_HAS_NO_REQUIRED_ALPHA_CLASS','OPAQUE_ALPHA_CHANGED'),true)){$code='QUALITY_REJECTED';}
                    elseif(in_array($reason,array('TARGET_UNREACHABLE','SEARCH_BUDGET_EXCEEDED','FINAL_VALIDATION_FAILED'),true)){$code=$reason;}
                }
                return self::fail($id,$v,$code);
            }
            $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$before){return self::fail($id,$v,'SOURCE_CHANGED');}
            $s=$r['selected'];$v['preparation']=$r;
            if($s['bytes']>=$before['bytes']){
                unset($v['preparation']['selected']['path']);
                $v['state']='unchanged';update_post_meta($id,self::META,$v);self::plan_status($id,$v,'completed');return $v;
            }
            $v['candidate_path']=$s['path'];
            $lossless=($s['decision']??'')==='lossless_target';
            $v['descriptor']=array('attachment_id'=>(int)$id,'source_sha256'=>$before['sha256'],'sha256'=>$s['sha256'],'bytes'=>$s['bytes'],'width'=>$s['width'],'height'=>$s['height'],'palette_entries'=>$s['palette_entries'],'target_bytes'=>$processorPolicy['target_bytes'],'lossless'=>$lossless,'metadata_removal_approved'=>!$lossless,'processor'=>'native-import-png64-1');
            if($lossless){
                $v['descriptor']['method']='lossless';$v['method']='lossless';
                if(!empty($s['refiltered'])){$v['descriptor']['refiltered']=true;}
            }
            if($manual){$v['descriptor']['media_manual']=true;}
            return self::stage_candidate($id,$v);
        }finally{self::unlock($lock);}
    }
    public static function stage_candidate($id,array $v){
        if(!self::permitted($id)||!WP_Seed_Pixel_Authority::valid(0)||!WP_Seed_Pixel_Authority::valid($id)){return new WP_Error('PERMISSION_DENIED');}
        $old=get_post_meta($id,self::META,true);
        if(($old['grant']??null)!==($v['grant']??null)||($old['policy']??null)!==$v['policy']){return new WP_Error('CLAIM_CONFLICT');}
        if(WP_Seed_Pixel_PNG_Import_Admission::manual($v)
            &&(($v['descriptor']['media_manual']??false)!==true
                ||(($v['descriptor']['lossless']??null)!==($v['policy']['transparent_strategy']==='lossless')
                    &&($v['preparation']['selected']['decision']??'')!=='lossless_target'))){return new WP_Error('POLICY_CHANGED');}
        $v['state']='preparing';$a=array('mode'=>'native_import_planning','attachment_id'=>(int)$id,'source_sha256'=>$v['source_sha256'],'before_hash'=>hash('sha256',wp_json_encode($v['before'])),'descriptor_hash'=>hash('sha256',wp_json_encode($v['descriptor'])),'policy_hash'=>hash('sha256',wp_json_encode($v['policy'])));$a['signature']=self::signature($a);$v['planning_authorization']=$a;unset($v['error']);
        if($old!==$v&&!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
        return self::finish_private_graph($id,$v);
    }
    public static function validate_candidate($path,array $d) {
        if(isset($d['bundle_sha256'])){return WP_Seed_Pixel_PNG_Bundle::candidate($path,$d);}
        if(isset($d['method'])){return WP_Seed_Pixel_PNG_Import_Methods::validate($path,$d);}
        if(!is_int($d['attachment_id']??null)||!is_string($d['source_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$d['source_sha256'])
            ||($d['lossless']??null)!==false||($d['metadata_removal_approved']??null)!==true
            ||(!empty($d['media_manual'])?(!is_int($d['palette_entries']??null)||$d['palette_entries']<16||$d['palette_entries']>256):!in_array($d['palette_entries']??0,array(64,128,192,256),true))
            ||($d['processor']??'')!=='native-import-png64-1'
            ||!is_int($d['target_bytes']??500000)||($d['target_bytes']??500000)<0||($d['target_bytes']??500000)>16777216
            ||!is_file($path)||is_link($path)||!hash_equals((string)($d['sha256']??''),hash_file('sha256',$path))||filesize($path)!==($d['bytes']??0)||$d['bytes']>(($d['target_bytes']??500000)?:16777216)){return new WP_Error('CANDIDATE_INVALID');}
        $p=WP_Seed_Pixel_PNG_Processor::inspect($path,true,true);if(is_wp_error($p)){return $p;}$palette=0;
        foreach($p['chunks'] as [$type,$chunk]){if(!in_array($type,array('IHDR','PLTE','tRNS','IDAT','IEND','sRGB','pHYs'),true)){return new WP_Error('CANDIDATE_INVALID');}if($type==='PLTE'){$palette=(strlen($chunk)-12)/3;}}
        if((int)$palette!==$d['palette_entries']){return new WP_Error('CANDIDATE_INVALID');}
        return $p['header']['color']===3&&$p['header']['width']===$d['width']&&$p['header']['height']===$d['height']?$d:new WP_Error('DIMENSION_CONFLICT');
    }
    /** Source-scoped explicit bundle approval; the existing transaction pipeline remains sole writer. */
    public static function accept_bundle($id,$dir,array $manifest,$approved_hash,$confirmed) {
        if(!WP_Seed_Pixel_PNG_Bundle::enabled()||!self::permitted($id)||$confirmed!==true){return new WP_Error('PERMISSION_DENIED');}
        $locks=self::lock($id);if(is_wp_error($locks)){return $locks;}
        try{
            $v=get_post_meta($id,self::META,true);
            if(isset($v['bundle_hash'])){
                if($v['bundle_hash']!==$approved_hash){return new WP_Error('CLAIM_CONFLICT');}
                return $v; // Repeated admission never creates a second job.
            }
            if(!in_array($v['state']??'',array('imported','queued'),true)||!empty($v['plan_job'])||!empty($v['replacement_job'])){return new WP_Error('CLAIM_CONFLICT');}
            if(!self::policy_current($v)){return new WP_Error('POLICY_REVOKED');}
            $before=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($before)){return $before;}
            if($before['sha256']!==$v['source_sha256']){return new WP_Error('SOURCE_CHANGED');}
            $valid=WP_Seed_Pixel_PNG_Bundle::validate($dir,$manifest,$approved_hash,$before);if(is_wp_error($valid)){return $valid;}
            $parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
            $space=WP_Seed_Pixel_Storage_Budget::admit(array_sum(array_column($manifest['files'],'bytes'))*2+16777216,$parent);if(is_wp_error($space)){return $space;}
            $stage=$parent.'/import-'.(int)$id.'-'.bin2hex(random_bytes(8));if(!mkdir($stage,0700)){return new WP_Error('WRITE_FAILED');}
            $seen=array();foreach($manifest['files'] as $d){if(isset($seen[$d['file']])){continue;}$r=WP_Seed_Pixel_PNG_Bundle::copy_file($dir.'/'.$d['file'],$stage.'/'.$d['file'],$d);if(is_wp_error($r)){return $r;}$seen[$d['file']]=true;}
            $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$before){return new WP_Error('SOURCE_CHANGED');}
            $schema=WP_Seed_Pixel_Job_Store::install();if(is_wp_error($schema)){return $schema;}
            $job=WP_Seed_Pixel_Job_Store::insert_job('png_import',$id,array('version'=>1,'source_sha256'=>$v['source_sha256'],'import_policy'=>$v['policy'],'bundle_sha256'=>$approved_hash),1);if(is_wp_error($job)){return $job;}
            $old=$v;$master=$manifest['files'][$before['relative']];$v['before']=$before;$v['plan_job']=$job;$v['preparation_dir']=$stage;
            $v['bundle_manifest']=$manifest;$v['bundle_hash']=$approved_hash;$v['candidate_path']=$stage.'/'.$master['file'];
            $v['descriptor']=array('attachment_id'=>(int)$id,'source_sha256'=>$before['sha256'],'sha256'=>$master['sha256'],'bytes'=>$master['bytes'],'width'=>$master['width'],'height'=>$master['height'],
                'palette_entries'=>64,'target_bytes'=>500000,'lossless'=>false,'metadata_removal_approved'=>true,'processor'=>'native-import-png64-1','bundle_sha256'=>$approved_hash);
            $a=array('mode'=>'native_import_planning','attachment_id'=>(int)$id,'source_sha256'=>$v['source_sha256'],'before_hash'=>hash('sha256',wp_json_encode($before)),
                'descriptor_hash'=>hash('sha256',wp_json_encode($v['descriptor'])),'policy_hash'=>hash('sha256',wp_json_encode($v['policy'])));$a['signature']=self::signature($a);
            $v['planning_authorization']=$a;$v['state']='preparing';$v['audit'][]=array('event'=>'external_bundle_admitted','at'=>time(),'actor'=>get_current_user_id(),'bundle_sha256'=>$approved_hash);
            if(!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
            wp_clear_scheduled_hook('wp_seed_pixel_png_import',array((int)$id));
            self::plan_status($id,$v,'running');
            return self::finish_private_graph($id,$v);
        }finally{self::unlock($locks);}
    }
    public static function optimize_derivative($path,array $authorization,$width,$height) {
        if(!self::valid_approval($authorization)&&!self::valid_planning($authorization)){return new WP_Error('PERMISSION_DENIED');}
        $root=defined('WP_SEED_PIXEL_RECOVERY_ROOT')?realpath(WP_SEED_PIXEL_RECOVERY_ROOT):false;
        $real=is_string($path)?realpath($path):false;$stat=$real?lstat($path):false;
        if(!$root||!$real||is_link($path)||!is_file($path)||!$stat||$stat['nlink']!==1
            ||!preg_match('~^'.preg_quote($root,'~').'/m3-0-0/approved-[a-f0-9]{32}/approved-[0-9]{4}\\.png$~D',$real)
            ||fileowner(dirname($real))!==fileowner($root)){return new WP_Error('UNSAFE_PATH');}
        $v=get_post_meta($authorization['attachment_id'],self::META,true);$parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
        $dir=$parent.'/derive-'.bin2hex(random_bytes(8));if(!mkdir($dir,0700)){return new WP_Error('WRITE_FAILED');}
        $p=self::processor_policy($v['policy'],hash_file('sha256',$path),true,(int)$authorization['attachment_id']);if(is_wp_error($p)){return $p;}
        $r=WP_Seed_Pixel_PNG_Import_Processor::prepare($path,$dir,$p);
        if(is_wp_error($r)){return $r;}$s=$r['selected'];
        if($s['width']!==$width||$s['height']!==$height||$s['bytes']>($p['target_bytes']?:16777216)){return new WP_Error('DIMENSION_CONFLICT');}
        if($s['path']===$path){return true;}
        // Only the private staged derivative is replaced, never a public upload.
        if(realpath($path)!==$real||is_link($path)||lstat($path)['ino']!==$stat['ino']){return new WP_Error('UNSAFE_PATH');}
        $bytes=file_get_contents($s['path']);if(hash('sha256',$bytes)!==$s['sha256']||file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes)){return new WP_Error('WRITE_FAILED');}
        return true;
    }
    public static function derivative_stage(array $authorization){
        $id=(int)($authorization['attachment_id']??0);
        if((!self::valid_approval($authorization)&&!self::valid_planning($authorization))||!WP_Seed_Pixel_Authority::valid(0)||!WP_Seed_Pixel_Authority::valid($id)){return new WP_Error('PERMISSION_DENIED');}
        $v=get_post_meta($id,self::META,true);$parent=WP_Seed_Pixel_Master_Storage::directory(array('job_id'=>0,'id'=>0));if(is_wp_error($parent)){return $parent;}
        if(empty($v['derivative_stage'])){$old=$v;$v['derivative_stage']=$parent.'/approved-'.bin2hex(random_bytes(16));if(!mkdir($v['derivative_stage'],0700)){return new WP_Error('WRITE_FAILED');}if(!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}}
        if(!preg_match('~^'.preg_quote($parent,'~').'/approved-[a-f0-9]{32}$~D',$v['derivative_stage'])){return new WP_Error('CHECKPOINT_PATH');}
        return array('path'=>$v['derivative_stage'],'job_id'=>(int)$v['plan_job'],'planning_authorization'=>$v['planning_authorization']??null);
    }
    public static function valid_planning($a,$before=null){
        if(!is_array($a)||($a['mode']??'')!=='native_import_planning'||!is_string($a['signature']??null)||!hash_equals(self::signature($a),$a['signature'])){return false;}
        $id=(int)($a['attachment_id']??0);$v=get_post_meta($id,self::META,true);
        return self::permitted($id)&&is_array($v)&&($v['planning_authorization']??null)===$a&&in_array($v['state'],array('preparing','awaiting_confirmation','admitting','approved'),true)
            &&($a['source_sha256']??'')===$v['source_sha256']&&($a['policy_hash']??'')===hash('sha256',wp_json_encode($v['policy']))&&($a['descriptor_hash']??'')===hash('sha256',wp_json_encode($v['descriptor']))
            &&($before===null||($a['before_hash']??'')===hash('sha256',wp_json_encode($before)));
    }
    private static function finish_private_graph($id,array $v){
        $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$v['before']){return self::fail($id,$v,'SOURCE_CHANGED');}
        $plan=WP_Seed_Pixel_Metadata_Graph_Transaction::plan_approved($fresh,$v['candidate_path'],$v['descriptor'],$v['planning_authorization']);
        $v=get_post_meta($id,self::META,true);
        if(is_wp_error($plan)){if($plan->get_error_code()==='CHECKPOINT_PENDING'){self::plan_status($id,$v,'paused');return $v;}self::fail($id,$v,$plan->get_error_code());return $plan;}
        $v['private_graph_ready']=true;$v['state']='awaiting_confirmation';update_post_meta($id,self::META,$v);self::plan_status($id,$v,'paused');return $v;
    }
    private static function signature(array $a){unset($a['signature']);return hash_hmac('sha256',wp_json_encode($a),wp_salt('auth'));}
    public static function valid_approval($a,$before=null) {
        if(!is_array($a)||($a['mode']??'')!=='native_import_local'||!is_string($a['signature']??null)||!hash_equals(self::signature($a),$a['signature'])){return false;}
        $v=get_post_meta((int)($a['attachment_id']??0),self::META,true);
        if(!is_array($v)||!WP_Seed_Pixel_PNG_Import_Admission::valid((int)$a['attachment_id'],$v,true)
            ||(WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&!self::permitted((int)$a['attachment_id']))){return false;}
        if(!is_array($v)||($v['source_sha256']??'')!==($a['source_sha256']??'')||hash('sha256',wp_json_encode($v['descriptor']??array()))!==($a['descriptor_hash']??'')||hash('sha256',wp_json_encode($v['policy']??array()))!==($a['policy_hash']??'')){return false;}
        if(($v['state']??'')!=='admitting'&&(!in_array($v['state']??'',array('approved','applied','restored','review'),true)||empty($v['replacement_job']))){return false;}
        return $before===null||((int)$before['attachment_id']===$a['attachment_id']&&$before['sha256']===$a['source_sha256']&&hash('sha256',wp_json_encode($before))===$a['before_hash']);
    }
    public static function confirm($id,$candidate_sha,$confirmed,$metadata_confirmed=false) {
        $method=get_post_meta($id,self::META,true);if(is_array($method)&&WP_Seed_Pixel_PNG_Import_Methods::delegated($method)){return WP_Seed_Pixel_PNG_Import_Methods::confirm($id,$candidate_sha,$confirmed);}
        if(!self::permitted($id)||$confirmed!==true){return new WP_Error('PERMISSION_DENIED');}
        $lock=self::lock($id);if(is_wp_error($lock)){return $lock;}
        try{
            if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
            $v=get_post_meta($id,self::META,true);
            if(WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&!empty($v['descriptor']['metadata_removal_approved'])&&$metadata_confirmed!==true){return new WP_Error('PNG_CONSENT_REQUIRED');}
            if(WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&!self::manual_metadata_available($id)){return new WP_Error('METADATA_RECOVERY_RETAINED');}
            if(!empty($v['replacement_job'])){return WP_Seed_Pixel_Jobs::status($v['replacement_job']);}
            $auto=self::automatic($v);
            if($auto&&(!wp_doing_cron()||!doing_action('wp_seed_pixel_png_import'))){return new WP_Error('PERMISSION_DENIED');}
            if(!($auto&&($v['state']??'')==='admitting')&&!self::policy_current($v)){return new WP_Error('POLICY_CHANGED');}
            if(!is_string($candidate_sha)||!hash_equals($v['descriptor']['sha256']??'',$candidate_sha)){return new WP_Error('PNG_CONSENT_REQUIRED');}
            if(isset($v['policy']['media_options'])&&($v['state']??'')==='awaiting_confirmation'){
                if(empty($v['descriptor']['lossless'])&&!self::media_policy()['lossy']){return new WP_Error('LOSSY_DISABLED');}
                if(!$auto&&!get_transient(self::preview_key($v))){return new WP_Error('PREVIEW_REQUIRED');}
            }
            if(($v['state']??'')==='admitting'){
                $a=$v['authorization']??null;if(!self::valid_approval($a)){return new WP_Error('CLAIM_CONFLICT');}
            }else{
                if(($v['state']??'')!=='awaiting_confirmation'){return new WP_Error('PNG_CONSENT_REQUIRED');}
                if(!self::policy_current($v)){return new WP_Error('POLICY_REVOKED');}
                $fresh=WP_Seed_Pixel_Master_Adapter::snapshot($id,false,true);if(is_wp_error($fresh)||$fresh!==$v['before']){return new WP_Error('SOURCE_CHANGED');}
                $checked=self::validate_candidate($v['candidate_path'],$v['descriptor']);if(is_wp_error($checked)){return $checked;}
                $a=array('mode'=>'native_import_local','attachment_id'=>(int)$id,'source_sha256'=>$v['source_sha256'],'before_hash'=>hash('sha256',wp_json_encode($fresh)),'descriptor_hash'=>hash('sha256',wp_json_encode($v['descriptor'])),'policy_hash'=>hash('sha256',wp_json_encode($v['policy'])));$a['signature']=self::signature($a);
                $old=$v;$v['state']='admitting';$v['authorization']=$a;
                $v['audit'][]=array('event'=>$auto?'automatic_policy_confirmed':'candidate_confirmed','at'=>time(),'actor'=>get_current_user_id(),'candidate_sha256'=>$candidate_sha);
                if(!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
            }
        }finally{self::unlock($lock);}
        // The durable reservation fences cancellation; Jobs owns its own locks and idempotent admission.
        do_action('wp_seed_pixel_png_import_reserved',(int)$id);
        $r=WP_Seed_Pixel_Jobs::replace_import_png((int)$id,$v['candidate_path'],$v['descriptor'],$auto?$v['policy']['automatic_capacity']:536870912,$a);
        if(is_wp_error($r)){
            if($r->get_error_code()==='CHECKPOINT_PENDING'){return get_post_meta($id,self::META,true);}
            $resolved=self::reconcile($id,$r->get_error_code());
            return is_wp_error($resolved)?$resolved:(!empty($resolved['replacement_job'])?WP_Seed_Pixel_Jobs::status($resolved['replacement_job']):$r);
        }
        $lock=self::lock($id);if(is_wp_error($lock)){return $lock;}
        try{
            $v=get_post_meta($id,self::META,true);
            if(!empty($v['replacement_job'])){return (int)$v['replacement_job']===(int)$r['id']?$r:new WP_Error('CLAIM_CONFLICT');}
            if(($v['state']??'')!=='admitting'||($v['authorization']??null)!==$a){return new WP_Error('CLAIM_CONFLICT');}
            $old=$v;$v['replacement_job']=(int)$r['id'];$v['state']='approved';
            return update_post_meta($id,self::META,$v,$old)?$r:new WP_Error('CLAIM_CONFLICT');
        }finally{self::unlock($lock);}
    }
    public static function reconcile($id,$error='ADMISSION_INTERRUPTED') {
        $method=get_post_meta($id,self::META,true);if(($method['method']??'')==='jpeg'){return WP_Seed_Pixel_PNG_Import_Methods::step($id);}
        if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}
        $locks=self::lock($id);if(is_wp_error($locks)){return $locks;}
        try{
            $v=get_post_meta($id,self::META,true);if(($v['state']??'')!=='admitting'){return $v;}
            $a=$v['authorization']??null;if(!self::valid_approval($a)){return new WP_Error('CLAIM_CONFLICT');}
            $job=WP_Seed_Pixel_Jobs::import_admission($id,$a);if(is_wp_error($job)){return $job;}
            $old=$v;
            if($job){$v['replacement_job']=(int)$job['id'];$v['state']='approved';}
            else{$v['state']='awaiting_confirmation';$v['error']=$error;unset($v['authorization']);}
            if(!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}
            return $v;
        }finally{self::unlock($locks);}
    }
    public static function step($id) {
        $method=get_post_meta($id,self::META,true);if(is_array($method)&&WP_Seed_Pixel_PNG_Import_Methods::delegated($method)){return WP_Seed_Pixel_PNG_Import_Methods::step($id);}
        if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}$v=get_post_meta($id,self::META,true);if(empty($v['replacement_job'])){return new WP_Error('JOB_REQUIRED');}
        $r=WP_Seed_Pixel_Jobs::step($v['replacement_job']);
        if(isset($v['bundle_hash'])){
            $status=is_wp_error($r)?WP_Seed_Pixel_Jobs::status($v['replacement_job']):$r;
            if(!is_wp_error($status)&&($status['states']['rolled_back']??0)===1&&count($status['states'])===1){
                $restored=self::restore($id);return is_wp_error($restored)?$restored:$r;
            }
        }
        if(!is_wp_error($r)&&in_array($r['status']??'',array('completed','completed_errors','failed_systemic','cancelled'),true)){
            $old=$v;$v['state']=$r['status']==='completed'?'applied':($r['status']==='cancelled'?'cancelled':'review');
            $planStatus=$r['status'];
            if($r['status']==='completed'){
                global $wpdb;
                $stages=$wpdb->get_col($wpdb->prepare('SELECT stage FROM '.WP_Seed_Pixel_Job_Store::table('items').' WHERE job_id=%d AND kind=%s AND attachment_id=%d',$v['replacement_job'],'operation',$id));
                if($wpdb->last_error||count($stages)!==1){return new WP_Error('CLAIM_CONFLICT');}
                if($stages[0]==='rolled_back'){$v['state']='restored';$planStatus='cancelled';}
                elseif($stages[0]!=='retained'){$v['state']='review';$planStatus='completed_errors';}
            }
            if($v['state']==='review'){$v['error']='REPLACEMENT_REVIEW';}
            if($old===$v||update_post_meta($id,self::META,$v,$old)){self::plan_status($id,$v,$planStatus);}
            else{return new WP_Error('CLAIM_CONFLICT');}
        }return $r;
    }
    public static function cancel($id) {
        $method=get_post_meta($id,self::META,true);if(is_array($method)&&WP_Seed_Pixel_PNG_Import_Methods::delegated($method)){return WP_Seed_Pixel_PNG_Import_Methods::cancel($id);}
        if(!self::permitted($id,true)){return new WP_Error('PERMISSION_DENIED');}$lock=self::lock($id);if(is_wp_error($lock)){return $lock;}
        try{$v=get_post_meta($id,self::META,true);if(!empty($v['replacement_job'])||($v['state']??'')==='admitting'){return new WP_Error('JOB_REQUIRED');}$v['state']='cancelled';update_post_meta($id,self::META,$v);self::plan_status($id,$v,'cancelled');wp_clear_scheduled_hook('wp_seed_pixel_png_import',array((int)$id));return $v;}finally{self::unlock($lock);}
    }
    public static function restore($id) {$method=get_post_meta($id,self::META,true);if(is_array($method)&&WP_Seed_Pixel_PNG_Import_Methods::delegated($method)){return WP_Seed_Pixel_PNG_Import_Methods::restore($id);}if(!self::permitted($id)){return new WP_Error('PERMISSION_DENIED');}$v=get_post_meta($id,self::META,true);$r=WP_Seed_Pixel_Jobs::restore_master($v['replacement_job']??0);if(!is_wp_error($r)){$old=$v;$v['state']='restored';if($old!==$v&&!update_post_meta($id,self::META,$v,$old)){return new WP_Error('CLAIM_CONFLICT');}self::plan_status($id,$v,'cancelled');}return $r;}
    public static function menu(){add_media_page('Pixel PNG import','Pixel PNG import','manage_options','pixel-png-import',array(__CLASS__,'render'));}
    private static function preview_key(array $v){
        return 'pixel_png_seen_'.hash('sha256',($v['grant']['operation_id']??'').'|'.$v['descriptor']['sha256'].'|'.get_current_user_id().'|'.wp_get_session_token());
    }
    public static function preview(){
        $id=absint($_GET['attachment_id']??0);if(!self::permitted($id)){status_header(403);exit;}check_admin_referer('pixel-png-preview-'.$id);
        $v=get_post_meta($id,self::META,true);$path=$v['candidate_path']??'';$checked=self::validate_candidate($path,$v['descriptor']??array());
        if(is_wp_error($checked)){status_header(409);exit;}
        if(isset($v['policy']['media_options'])&&($v['state']??'')==='awaiting_confirmation'&&($_SERVER['REQUEST_METHOD']??'')==='GET'){
            set_transient(self::preview_key($v),1,HOUR_IN_SECONDS);
        }
        nocache_headers();header('Content-Type: '.(($v['method']??'')==='jpeg'?'image/jpeg':'image/png'));header('Content-Length: '.filesize($path));header('X-Content-Type-Options: nosniff');readfile($path);exit;
    }
    public static function action(){
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!current_user_can('manage_options')){wp_die('Forbidden','',403);}check_admin_referer('pixel-png-import');
        $id=absint($_POST['attachment_id']??0);$op=sanitize_key($_POST['operation']??'');$r=new WP_Error('INVALID_ACTION');
        $v=$id?get_post_meta($id,self::META,true):null;
        $manual=in_array($op,array('media_prepare','media_settings'),true)||(is_array($v)&&WP_Seed_Pixel_PNG_Import_Admission::manual($v));
        if((!$manual||in_array($op,array('upload','settings'),true))&&!self::available()){wp_die('Forbidden','',403);}
        if($op==='media_settings'){
            $r=self::save_media_policy(wp_unslash($_POST));$id=0;
        }elseif($op==='media_prepare'){
            $file=$_FILES['reviewed_alpha_file']??null;
            if(is_array($file)&&($file['error']??null)===UPLOAD_ERR_NO_FILE){$file=null;}
            $r=self::start_manual($id,wp_unslash($_POST),$file);
            if(!is_wp_error($r)){$r=self::prepare($id);}
        }elseif($op==='upload'){
            require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/media.php';require_once ABSPATH.'wp-admin/includes/image.php';
            if(isset($_POST['authorize_source'])&&isset($_FILES['png_file']['tmp_name'])&&is_uploaded_file($_FILES['png_file']['tmp_name'])){
                $tmp=$_FILES['png_file']['tmp_name'];$info=@getimagesize($tmp);if(!$info||$info[2]!==IMAGETYPE_PNG){wp_die('PNG required');}
                $p=self::settings();$p['source_hashes']=array_values(array_unique(array_merge($p['source_hashes'],array(hash_file('sha256',$tmp)))));$saved=self::configure($p);if(is_wp_error($saved)){wp_die(esc_html($saved->get_error_code()));}
            }
            $r=media_handle_upload('png_file',0,array(),array('test_form'=>false));
        }elseif($op==='settings'){
            $r=self::configure(array('enabled'=>isset($_POST['enabled']),'opaque_strategy'=>sanitize_key($_POST['opaque_strategy']??''),'transparent_strategy'=>sanitize_key($_POST['transparent_strategy']??''),'max_width'=>absint($_POST['max_width']??0),'palette'=>absint($_POST['palette']??0),'target_bytes'=>absint($_POST['target_bytes']??0),'quality'=>sanitize_key($_POST['quality']??''),'metadata_consent'=>isset($_POST['metadata_consent']),'alpha_consent'=>isset($_POST['alpha_consent'])));
        }elseif($op==='prepare'){$r=self::prepare($id);}elseif($op==='confirm'){
            $v=get_post_meta($id,self::META,true);
            $confirmed=isset($_POST['confirmed'])&&($manual||($v['descriptor']['lossless']??false)||isset($_POST['metadata_confirmed']));
            $r=self::confirm($id,sanitize_text_field($_POST['candidate_sha']??''),$confirmed,isset($_POST['metadata_confirmed']));
            if(!is_wp_error($r)){if(!$manual){self::schedule($id);}if(!empty(get_post_meta($id,self::META,true)['replacement_job'])||!$manual){$r=self::step($id);}}
        }elseif($op==='step'){if(!$manual&&self::permitted($id)){self::schedule($id);}$r=self::step($id);}elseif($op==='reconcile'){$r=self::reconcile($id);}elseif($op==='cancel'){$r=self::cancel($id);}elseif($op==='restore'){$r=self::restore($id);}
        $code=is_wp_error($r)?$r->get_error_code():'OK';wp_safe_redirect(add_query_arg(array('page'=>'pixel-png-import','attachment_id'=>$id?:null,'result'=>$code),admin_url('upload.php')));exit;
    }
    public static function render(){
        WP_Seed_Pixel_PNG_Import_Admin::render();
    }
}
