<?php
defined('ABSPATH') || exit;

/** Private calculation journal inside the existing import job, never a publication engine. */
final class WP_Seed_Pixel_PNG_Checkpoint {
    private $dir, $file, $state, $lock, $start, $budget, $units=0;
    private static $request_start=null, $request_units=0;
    public static function open($dir,array $binding) {
        $root=defined('WP_SEED_PIXEL_RECOVERY_ROOT')?realpath(WP_SEED_PIXEL_RECOVERY_ROOT):false;
        $real=realpath($dir);
        if(!$root||!$real||$real!==$dir||!str_starts_with($real,$root.'/')||!is_dir($dir)||is_link($dir)||fileowner($dir)!==fileowner($root)||(fileperms($dir)&0077)) { return new WP_Error('CHECKPOINT_PATH'); }
        $walk=$real;while($walk!==$root){if(is_link($walk)||realpath($walk)!==$walk){return new WP_Error('CHECKPOINT_PATH');}$walk=dirname($walk);}
        if(!current_user_can('manage_options')||!WP_Seed_Pixel_Authority::valid(0)
            ||!WP_Seed_Pixel_Authority::valid((int)($binding['attachment_id']??0))){return new WP_Error('PERMISSION_DENIED');}
        $job=WP_Seed_Pixel_Job_Store::import_job((int)($binding['job_id']??$binding['policy']['checkpoint']['job_id']??0));
        if(!$job||is_wp_error($job)||$job['kind']!=='png_import'||(int)$job['source_id']!==(int)$binding['attachment_id']){return new WP_Error('CHECKPOINT_JOB');}
        $jobPolicy=json_decode($job['policy'],true);$source=$binding['source_sha256']??$binding['descriptor']['source_sha256']??null;$policyHash=$binding['policy']['checkpoint']['policy_hash']??$binding['authorization']['policy_hash']??null;
        if(!is_array($jobPolicy)||($jobPolicy['source_sha256']??null)!==$source||hash('sha256',wp_json_encode($jobPolicy['import_policy']??null))!==$policyHash
            ||(int)$job['schema_version']!==WP_Seed_Pixel_Job_Store::SCHEMA||!in_array($job['status'],array('queued','running','paused'),true)){return new WP_Error('CHECKPOINT_JOB');}
        $engine=array('schema'=>1,'plugin'=>WP_SEED_PIXEL_VERSION,'php'=>PHP_VERSION,'wp'=>get_bloginfo('version'),'imagick_extension'=>phpversion('imagick'),'gd'=>function_exists('gd_info')?gd_info():null,'imagick'=>class_exists('Imagick')?Imagick::getVersion():null);
        foreach(array(__FILE__,__DIR__.'/class-png-processor.php',__DIR__.'/class-png-import-processor.php',__DIR__.'/class-metadata-graph-transaction.php') as $p){$engine[basename($p)]=hash_file('sha256',$p);}
        if(isset($binding['descriptor']['bundle_sha256'])){foreach(array('class-png-bundle.php','class-png-bundle-archive.php') as $name){$engine[$name]=hash_file('sha256',__DIR__.'/'.$name);}}
        $binding['engine']=$engine;
        $self=new self();$self->dir=$real;$self->file=$real.'/checkpoint.json';if(self::$request_start===null){self::$request_start=microtime(true);}$self->start=self::$request_start;
        $budget=apply_filters('wp_seed_pixel_png_request_budget',6.0,(int)($binding['attachment_id']??0));
        if(!is_numeric($budget)||!is_finite((float)$budget)||$budget<1||$budget>15){return new WP_Error('CHECKPOINT_BUDGET');}
        $self->budget=(float)$budget;
        $lp=$real.'/checkpoint.lock';if(is_link($lp)){return new WP_Error('CHECKPOINT_PATH');}
        $self->lock=@fopen($lp,'c');if(!$self->lock||lstat($lp)['nlink']!==1||!flock($self->lock,LOCK_EX|LOCK_NB)){$self->close();return new WP_Error('pixel_locked');}
        if(file_exists($self->file)){
            if(is_link($self->file)||lstat($self->file)['nlink']!==1||filesize($self->file)>4194304){$self->close();return new WP_Error('CHECKPOINT_INVALID');}
            $v=json_decode(file_get_contents($self->file),true);
            if(!is_array($v)||!isset($v['signature'])||!hash_equals(self::sign($v),$v['signature'])||wp_json_encode($v['binding']??null)!==wp_json_encode($binding)){$self->close();return new WP_Error('CHECKPOINT_INVALID');}
            $self->state=$v;
            foreach($v['records'] as $record){if(!$self->valid($record)){$self->close();return new WP_Error('CHECKPOINT_INVALID');}}
        }else{$self->state=array('binding'=>$binding,'records'=>array());}
        return $self;
    }
    private static function sign(array $v){unset($v['signature']);return hash_hmac('sha256',wp_json_encode($v),wp_salt('auth'));}
    private function valid(array $r){
        if(!isset($r['value'])||!is_array($r['files']??null)){return false;}
        foreach($r['files'] as $path=>$expected){
            clearstatcache(true,$path);
            if(!is_string($path)||!str_starts_with($path,$this->dir.'/')||realpath($path)!==$path||is_link($path)||!is_file($path)
                ||lstat($path)['nlink']!==1||fileowner($path)!==fileowner($this->dir)||filesize($path)!==$expected['bytes']||hash_file('sha256',$path)!==$expected['sha256']){return false;}
        }return true;
    }
    public function path($label){if(!preg_match('/^[a-z0-9-]+$/D',$label)){throw new RuntimeException('CHECKPOINT_PATH');}return $this->dir.'/'.$label.'-'.bin2hex(random_bytes(8)).'.png';}
    public function run($key,callable $callback){
        if(isset($this->state['records'][$key])){$r=$this->state['records'][$key];if(!$this->valid($r)){throw new RuntimeException('CHECKPOINT_INVALID');}do_action('wp_seed_pixel_checkpoint_reused',$key,$this->dir);return $r['value'];}
        // One non-interruptible unit at most per request; elapsed time cannot stop an encoder.
        if(self::$request_units>=1||microtime(true)-$this->start+min(1.0,$this->budget/4)>$this->budget){throw new RuntimeException('CHECKPOINT_PENDING');}
        $space=WP_Seed_Pixel_Storage_Budget::admit(33554432,$this->dir);if(is_wp_error($space)){throw new RuntimeException($space->get_error_code());}
        do_action('wp_seed_pixel_checkpoint_started',$key,$this->dir);
        $start=microtime(true);$r=$callback();if(is_wp_error($r)){throw new RuntimeException($r->get_error_code().' :: '.$r->get_error_message());}
        if(!is_array($r)||!is_array($r['files']??null)||!isset($r['value'])){throw new RuntimeException('CHECKPOINT_INVALID');}
        $files=array();foreach($r['files'] as $path){$files[$path]=array('sha256'=>hash_file('sha256',$path),'bytes'=>filesize($path));}
        $record=array('value'=>$r['value'],'files'=>$files,'seconds'=>microtime(true)-$start);
        if(!$this->valid($record)){throw new RuntimeException('CHECKPOINT_INVALID');}
        foreach($record['files'] as $path=>$expected){$handle=@fopen($path,'r+b');if(!$handle){throw new RuntimeException('CHECKPOINT_WRITE');}try{$synced=fflush($handle)&&(!function_exists('fsync')||fsync($handle));}finally{fclose($handle);}if(!$synced){throw new RuntimeException('CHECKPOINT_WRITE');}}
        $this->state['records'][$key]=$record;$v=$this->state;$v['signature']=self::sign($v);$raw=wp_json_encode($v);
        $tmp=$this->file.'.'.bin2hex(random_bytes(8));$h=@fopen($tmp,'xb');if(!$h){throw new RuntimeException('CHECKPOINT_WRITE');}
        try{$ok=fwrite($h,$raw)===strlen($raw)&&fflush($h)&&(!function_exists('fsync')||fsync($h));}finally{fclose($h);}
        if(!$ok||!chmod($tmp,0600)||!rename($tmp,$this->file)||!WP_Seed_Pixel_Master_Storage::sync_directory($this->dir)){throw new RuntimeException('CHECKPOINT_WRITE');}
        $this->units++;self::$request_units++;do_action('wp_seed_pixel_checkpoint_committed',$key,$this->dir,$record['seconds']);return $r['value'];
    }
    public function close(){if(is_resource($this->lock)){flock($this->lock,LOCK_UN);fclose($this->lock);$this->lock=null;}}
    public function __destruct(){$this->close();}
}
