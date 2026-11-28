<?php
defined('ABSPATH') || exit;

/** Graph effects use the existing M5.1 authority and Master_Storage journal. */
final class WP_Seed_Pixel_Metadata_Graph_Transaction {
    const VERSION = 'metadata-graph-transaction-1';
    const WRITE_CERTIFIED = true;

    public static function enabled() {
        return self::WRITE_CERTIFIED || (defined('WP_SEED_PIXEL_METADATA_GRAPH_TESTING') && WP_SEED_PIXEL_METADATA_GRAPH_TESTING === true
            && wp_get_environment_type() === 'local' && in_array(wp_parse_url(home_url(), PHP_URL_HOST), array('localhost', '127.0.0.1', '::1'), true));
    }
    public static function is_item(array $item) { return isset(json_decode($item['data'], true)['metadata_graph']); }
    public static function capacity(array $plan) {
        if (($plan['manifest']['operation'] ?? '') === 'approved_png') {
            $copies=isset($plan['manifest']['approved_png']['bundle_sha256'])?5:2;
            return $plan['public_bytes'] * 3 + array_sum(array_column($plan['manifest']['files'], 'after_bytes')) * $copies + 16777216;
        }
        return $plan['public_bytes'] * 4 + 16777216;
    }

    private static function approved(array $plan) { return ($plan['manifest']['operation'] ?? '') === 'approved_png'; }
    private static function preserves_png(array $descriptor) {
        return ($descriptor['media_manual']??false)===true && ($descriptor['method']??'')==='lossless'
            && ($descriptor['lossless']??false)===true && ($descriptor['metadata_removal_approved']??null)===false;
    }

    private static function immutable_generation(array $r) {
        return (isset($r['graph_plan']['approved_png']['bundle_sha256'])||($r['graph_plan']['approved_png']['media_manual']??false)===true)
            &&(isset($r['generation'])||($r['graph_plan']['publication']??null)==='immutable-generation-1');
    }

    /** A publication strategy of this transaction, not a separate replacement engine. */
    private static function generation_bind(array $item, array $r) {
        $relative='pixel-generations/p'.(int)$item['attachment_id'].'-j'.(int)$item['job_id'].'-i'.(int)$item['id'].'-'.substr($r['graph_signature'],0,16);
        $map=array();$names=array();
        foreach($r['graph_plan']['files'] as $old=>$entry){
            $name=basename($old);
            if($name==='.'||$name==='..'||str_contains($name,'\\')||!str_ends_with($name,'.png')||isset($names[$name])){return new WP_Error('GENERATION_PATH_INVALID');}
            $names[$name]=true;$map[$old]=$relative.'/'.$name;
        }
        $g=array('version'=>1,'relative'=>$relative,'files'=>$map,'legacy_urls_retained'=>true);
        if(isset($r['generation'])&&$r['generation']!==$g){return new WP_Error('EVIDENCE_INVALID');}
        $r['generation']=$g;
        $r['after']=$r['graph_plan']['after_metadata'];$r['after']['file']=$map[$r['before']['relative']];
        $r['witness']['generation']=$relative;
        return $r;
    }

    private static function generation_paths(array $r,$dir) {
        $uploads=realpath(wp_upload_dir(null,false)['basedir']);
        if(!$uploads||is_link(wp_upload_dir(null,false)['basedir'])){return new WP_Error('UNSUPPORTED_STORAGE');}
        $parent=$uploads.'/pixel-generations';
        if(!file_exists($parent)&&!is_link($parent)&&(!mkdir($parent,0755)||!WP_Seed_Pixel_Master_Storage::sync_directory($uploads))){return new WP_Error('BACKUP_FAILED');}
        if(is_link($parent)||!is_dir($parent)||realpath($parent)!==$parent||fileowner($parent)!==fileowner($dir)
            ||(fileperms($parent)&0022)||stat($parent)['dev']!==stat($dir)['dev']){return new WP_Error('UNSUPPORTED_STORAGE');}
        $target=$uploads.'/'.$r['generation']['relative'];
        if(is_link($target)||(file_exists($target)&&(!is_dir($target)||realpath($target)!==$target||fileowner($target)!==fileowner($dir)||(fileperms($target)&0777)!==0755))){return new WP_Error('GENERATION_PATH_INVALID');}
        $private=$dir.'/generation';
        if(is_link($private)||(file_exists($private)&&(!is_dir($private)||realpath($private)!==$private||fileowner($private)!==fileowner($dir)))){return new WP_Error('GENERATION_PATH_INVALID');}
        return array('private'=>$private,'public'=>$target,'parent'=>$parent);
    }

    private static function generation_complete(array $r,$path) {
        if(!is_dir($path)||is_link($path)){return new WP_Error('GENERATION_INCOMPLETE');}
        $expected=array();
        foreach($r['graph_plan']['files'] as $old=>$e){
            $name=basename($r['generation']['files'][$old]);$expected[]=$name;$p=$path.'/'.$name;
            if(!self::identity($p,$e['after_sha256'],$e['after_bytes'])||fileowner($p)!==fileowner($path)||(fileperms($p)&0777)!==0644){return new WP_Error('GENERATION_INCOMPLETE');}
        }
        $actual=array_values(array_diff(scandir($path),array('.','..')));sort($actual);sort($expected);
        return $actual===$expected?true:new WP_Error('GENERATION_FILES_DIFFERENT');
    }

    /** Resume only a verified prefix in a private, journal-owned copy. */
    private static function generation_copy($source,$target,array $entry) {
        if(file_exists($target)){return self::identity($target,$entry['after_sha256'],$entry['after_bytes'])?true:new WP_Error('EVIDENCE_INVALID');}
        $part=$target.'.part';
        if(is_link($target)||is_link($part)||!self::identity($source,$entry['after_sha256'],$entry['after_bytes'])){return new WP_Error('EVIDENCE_INVALID');}
        $out=@fopen($part,'c+b');$in=@fopen($source,'rb');if(!$out||!$in){if($out){fclose($out);}if($in){fclose($in);}return new WP_Error('BACKUP_FAILED');}
        try{
            $s=fstat($out);if($s['nlink']!==1||$s['uid']!==fileowner(dirname($target))||$s['size']>$entry['after_bytes']){return new WP_Error('EVIDENCE_INVALID');}
            $left=$s['size'];
            while($left>0){$n=min(65536,$left);$a=fread($in,$n);$b=fread($out,$n);if(strlen($a)!==$n||$a!==$b){return new WP_Error('EVIDENCE_INVALID');}$left-=$n;}
            while(!feof($in)){$data=fread($in,65536);if($data===false||fwrite($out,$data)!==strlen($data)||!WP_Seed_Pixel_Authority::valid_all()){return new WP_Error('BACKUP_FAILED');}}
            if(!fflush($out)||!fsync($out)){return new WP_Error('BACKUP_FAILED');}
        }finally{fclose($in);fclose($out);}
        if(!self::identity($part,$entry['after_sha256'],$entry['after_bytes'])||!chmod($part,0644)){return new WP_Error('BACKUP_FAILED');}
        $handle=fopen($part,'rb');try{$synced=fsync($handle);}finally{fclose($handle);}
        if(!$synced||!rename($part,$target)
            ||!WP_Seed_Pixel_Master_Storage::sync_directory(dirname($target))){return new WP_Error('BACKUP_FAILED');}
        return true;
    }

    private static function generation_publish(array $item,array $policy,array $r,$dir) {
        if($r['policy_hash']!==WP_Seed_Pixel_Policy::hash($policy)){return new WP_Error('EVIDENCE_INVALID');}
        $r=self::generation_bind($item,$r);if(is_wp_error($r)){return $r;}
        $paths=self::generation_paths($r,$dir);if(is_wp_error($paths)){return $paths;}
        $observed=WP_Seed_Pixel_Master_Adapter::observe($r);if(is_wp_error($observed)){return $observed;}
        if($observed['meta_after']&&$observed['witness_after']&&$observed['references_after']){
            // A worker may have died after SQL COMMIT, before cache invalidation.
            $db=WP_Seed_Pixel_Master_Adapter::reconcile($r);if(is_wp_error($db)){return $db;}
            $valid=self::generation_verify($item,$r,false);return is_wp_error($valid)?$valid:self::persist($dir,$r,'graph_committed');
        }
        if(!$observed['meta_before']||!$observed['witness_before']||!$observed['references_before']){return new WP_Error('METADATA_CONFLICT');}
        $fresh=self::freshness($item);if(is_wp_error($fresh)){return $fresh;}
        $r=self::persist($dir,$r,'graph_generating');if(is_wp_error($r)){return $r;}
        self::boundary('before_generation_install',$item);
        if(!is_dir($paths['public'])){
            $space=WP_Seed_Pixel_Storage_Budget::admit($r['candidate_bytes']+16777216,$dir);if(is_wp_error($space)){return $space;}
            if(!is_dir($paths['private'])&&!mkdir($paths['private'],0700)){return new WP_Error('BACKUP_FAILED');}
            $n=0;
            foreach($r['graph_files'] as $old=>$file){
                $made=self::generation_copy($dir.'/'.$file['candidate'],$paths['private'].'/'.basename($old),$file['entry']);if(is_wp_error($made)){return $made;}
                self::boundary('generation_private_file_'.++$n,$item);
            }
            $valid=self::generation_complete($r,$paths['private']);if(is_wp_error($valid)){return $valid;}
            if(!chmod($paths['private'],0755)||!WP_Seed_Pixel_Master_Storage::sync_directory($paths['private'])){return new WP_Error('BACKUP_FAILED');}
            self::boundary('before_generation_expose',$item);
            if(!WP_Seed_Pixel_Authority::valid_all()||!rename($paths['private'],$paths['public'])
                ||!WP_Seed_Pixel_Master_Storage::sync_directory($dir)||!WP_Seed_Pixel_Master_Storage::sync_directory($paths['parent'])){return new WP_Error('SWAP_FAILED');}
        }
        $valid=self::generation_complete($r,$paths['public']);if(is_wp_error($valid)){return $valid;}
        $r=self::persist($dir,$r,'graph_generation_installed');if(is_wp_error($r)){return $r;}
        self::boundary('generation_complete',$item);
        $r=self::persist($dir,$r,'graph_referencing');if(is_wp_error($r)){return $r;}
        self::boundary('before_generation_metadata',$item);
        $db=WP_Seed_Pixel_Master_Adapter::reconcile($r);if(is_wp_error($db)){return $db;}
        self::boundary('after_generation_metadata',$item);
        $valid=self::generation_verify($item,$r,false);if(is_wp_error($valid)){return $valid;}
        $r=self::persist($dir,$r,'graph_committed');if(!is_wp_error($r)){self::boundary('after_generation_commit',$item);}return $r;
    }

    private static function generation_verify(array $item,array $r,$original) {
        $bound=self::generation_bind($item,$r);if(is_wp_error($bound)||$bound!==$r){return new WP_Error('EVIDENCE_INVALID');}
        $observed=WP_Seed_Pixel_Master_Adapter::observe($r);if(is_wp_error($observed)){return $observed;}
        $side=$original?'before':'after';
        if(!$observed['meta_'.$side]||!$observed['witness_'.$side]||!$observed['references_'.$side]){return new WP_Error('METADATA_CONFLICT');}
        foreach($r['graph_plan']['files'] as $old=>$e){$path=self::path($old);if(is_wp_error($path)||!self::identity($path,$e['before_sha256'],$e['before_bytes'])){return new WP_Error('SOURCE_CHANGED');}}
        $dir=WP_Seed_Pixel_Master_Storage::directory($item,false);if(is_wp_error($dir)){return $dir;}$paths=self::generation_paths($r,$dir);if(is_wp_error($paths)){return $paths;}
        if(is_dir($paths['public'])){return self::generation_complete($r,$paths['public']);}
        return $original?true:new WP_Error('GENERATION_INCOMPLETE');
    }

    private static function generation_restore(array $item,array $r,$dir) {
        $r=self::generation_bind($item,$r);if(is_wp_error($r)){return $r;}
        $r=self::persist($dir,$r,'graph_rolling_back');if(is_wp_error($r)){return $r;}
        $db=WP_Seed_Pixel_Master_Adapter::reconcile($r,true);if(is_wp_error($db)){return $db;}
        $valid=self::generation_verify($item,$r,true);return is_wp_error($valid)?$valid:self::persist($dir,$r,'graph_restored');
    }

    private static function approved_editor($path) {
        $gd = static function () { return array('WP_Image_Editor_GD'); };
        add_filter('wp_image_editors', $gd, PHP_INT_MAX);
        try { return wp_get_image_editor($path); }
        finally { remove_filter('wp_image_editors', $gd, PHP_INT_MAX); }
    }

    private static function local_approved() { return WP_Seed_Pixel_Approved_PNG_Authorization::local(); }

    public static function import_authorized(array $authorization, $before = null) {
        return ($authorization['mode'] ?? '') === 'native_import_local'
            && current_user_can('manage_options')
            && class_exists('WP_Seed_Pixel_PNG_Import')
            && WP_Seed_Pixel_PNG_Import::valid_approval($authorization, $before);
    }

    private static function approval_before(array $authorization, array $before, $admission = false) {
        if(($authorization['mode']??'')==='native_import_planning'){return WP_Seed_Pixel_PNG_Import::valid_planning($authorization,$before)?true:new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        if (($authorization['mode'] ?? '') === 'native_import_local') {
            return self::import_authorized($authorization, $before) && current_user_can('edit_post', $before['attachment_id'])
                ? true : new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');
        }
        return WP_Seed_Pixel_Approved_PNG_Authorization::before($authorization, $before, $admission);
    }

    private static function approval_references(array $authorization, array $before) {
        if(($authorization['mode']??'')==='native_import_planning'){return WP_Seed_Pixel_PNG_Import::valid_planning($authorization,$before)?true:new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');}
        if (($authorization['mode'] ?? '') === 'native_import_local') {
            return self::import_authorized($authorization) && current_user_can('edit_post', $before['attachment_id'])
                ? true : new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID');
        }
        return WP_Seed_Pixel_Approved_PNG_Authorization::references_unchanged($authorization, $before);
    }

    private static function approved_read($path, $hash, $bytes) {
        if (!self::identity($path, $hash, $bytes)) { return new WP_Error('SOURCE_CHANGED'); }
        $png = WP_Seed_Pixel_PNG_Processor::inspect($path, true, true);
        if (is_wp_error($png)) { return $png; }
        $filtered = "\x89PNG\r\n\x1a\n"; $removed = array();
        foreach ($png['chunks'] as $chunk) {
            if (in_array($chunk[0], array('caBX', 'tEXt', 'zTXt', 'iTXt', 'tIME'), true)) { $removed[] = $chunk[0]; continue; }
            if ($chunk[0] === 'eXIf') {
                $exif = WP_Seed_Pixel_Metadata::filter_png_exif(substr($chunk[1], 8, -4));
                if (is_wp_error($exif)) { return $exif; }
                $removed[] = 'eXIf';
                if ($exif !== '') { $filtered .= pack('N', strlen($exif)) . 'eXIf' . $exif . hash('crc32b', 'eXIf' . $exif, true); }
                continue;
            }
            $filtered .= $chunk[1];
        }
        $scan = WP_Seed_Pixel_Metadata::transform($filtered);
        if (is_wp_error($scan) || !self::identity($path, $hash, $bytes)) { return is_wp_error($scan) ? $scan : new WP_Error('SOURCE_CHANGED'); }
        $scan['sha256'] = $hash; $scan['removed_bytes'] = $bytes - $scan['bytes'];
        $scan['categories'] = array_values(array_unique(array_merge($scan['categories'], $removed)));
        unset($scan['data']); return $scan;
    }

    private static function preserved_png($path, $decode) {
        $png=WP_Seed_Pixel_PNG_Processor::inspect($path,$decode);
        if(is_wp_error($png)){return $png;}
        $semantics=hash_init('sha256');
        foreach($png['chunks'] as [$type,$chunk]){if($type!=='IDAT'){hash_update($semantics,$chunk);}}
        return array('format'=>'png','width'=>$png['header']['width'],'height'=>$png['header']['height'],
            'sha256'=>hash_file('sha256',$path),'image_sha256'=>hash('sha256',$decode?$png['pixels']:$png['idat']),
            'color_sha256'=>hash_final($semantics),'categories'=>array());
    }

    private static function approved_base(array $before, array $authorization = array(), $preserve = false) {
        $base = WP_Seed_Pixel_Metadata_Public_Graph::plan($before);
        if (is_wp_error($base)) { return $base; }
        $auto=WP_Seed_Pixel_PNG_Import::automatic_graph_policy($authorization);
        if($auto!==null){
            if(!$base['admissible']){return new WP_Error($base['blockers'][0]['code']);}
            if(!$auto&&!$preserve&&!$base['no_op']){return new WP_Error('AUTO_METADATA_CONSENT');}
        }
        foreach ($base['blockers'] as $blocker) {
            if ($blocker['code'] !== 'METADATA_PROVENANCE' || (!$preserve&&$blocker['relative'] !== $before['relative'])
                || ($before['sha256'] !== WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256
                    && !self::import_authorized($authorization, $before)&&!WP_Seed_Pixel_PNG_Import::valid_planning($authorization,$before))) { return new WP_Error($blocker['code']); }
        }
        $removed = 0;
        foreach ($base['manifest']['files'] as $relative => &$entry) {
            $path = self::path($relative); if (is_wp_error($path)) { return $path; }
            $scan = $preserve?self::preserved_png($path,$relative===$before['relative']):self::approved_read($path, $entry['before_sha256'], $entry['before_bytes']);
            if (is_wp_error($scan)) { return $scan; }
            if($preserve){
                if($scan['sha256']!==$entry['before_sha256']){return new WP_Error('SOURCE_CHANGED');}
                $scan+=array('removed_bytes'=>0,'filtered_sha256'=>$scan['sha256'],'bytes'=>$entry['before_bytes']);
            }
            $entry = array_merge($entry, array('classification' => 'B', 'error_code' => null,
                'format' => $scan['format'], 'width' => $scan['width'], 'height' => $scan['height'],
                'categories' => $scan['categories'], 'removed_bytes' => $scan['removed_bytes'],
                'after_sha256' => $scan['filtered_sha256'], 'after_bytes' => $scan['bytes'],
                'image_sha256' => $scan['image_sha256'], 'color_sha256' => $scan['color_sha256']));
            $removed += $scan['removed_bytes'];
        }
        unset($entry); $base['admissible'] = true; $base['blockers'] = array();
        $base['metadata_bytes_removed'] = $removed; return $base;
    }

    /** Stage once, privately. The frozen hashes, not a later encoder run, define approval. */
    public static function plan_approved(array $before, $candidatePath, array $descriptor, $authorization = null) {
        if ($authorization === null) { $authorization = WP_Seed_Pixel_Approved_PNG_Authorization::current($before['attachment_id'] ?? 0); }
        if (is_wp_error($authorization)) { return $authorization; }
        $import = in_array($authorization['mode']??'',array('native_import_local','native_import_planning'),true);
        $grant = self::approval_before($authorization, $before, true);
        if (is_wp_error($grant)) { return $grant; }
        if (($authorization['mode'] ?? '') === 'production') {
            $current = WP_Seed_Pixel_Approved_PNG_Authorization::current($before['attachment_id'] ?? 0);
            if (is_wp_error($current) || $current !== $authorization) { return new WP_Error('APPROVED_PNG_AUTHORIZATION_INVALID'); }
            $trusted = WP_Seed_Pixel_Approved_PNG_Authorization::candidate($current);
            if (is_wp_error($trusted) || $trusted !== $candidatePath) { return new WP_Error('APPROVED_PNG_UNAVAILABLE'); }
        }
        if (!WP_Seed_Pixel_Master_Storage::enabled()
            || !WP_Seed_Pixel_Authority::valid(0) || !WP_Seed_Pixel_Authority::valid((int) ($before['attachment_id'] ?? 0))
            || ($before['mime'] ?? '') !== 'image/png' || !$descriptor
            || !class_exists('WP_Seed_Pixel_Approved_PNG')
            || (!$import && (($before['attachment_id'] ?? 0) !== WP_Seed_Pixel_Approved_PNG::ATTACHMENT_ID
            || ($before['sha256'] ?? '') !== WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256
            || ($descriptor['sha256'] ?? '') !== WP_Seed_Pixel_Approved_PNG::CANDIDATE_SHA256))
            || ($import && (($descriptor['attachment_id'] ?? 0) !== $before['attachment_id']
                || ($descriptor['source_sha256'] ?? '') !== $before['sha256']))) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        $validated = $import ? WP_Seed_Pixel_PNG_Import::validate_candidate($candidatePath, $descriptor)
            : WP_Seed_Pixel_Approved_PNG::validate($candidatePath, $descriptor);
        if (is_wp_error($validated) || $validated !== $descriptor) { return is_wp_error($validated) ? $validated : new WP_Error('EVIDENCE_INVALID'); }
        if ($import && ($authorization['descriptor_hash'] ?? '') !== hash('sha256', wp_json_encode($descriptor))) { return new WP_Error('EVIDENCE_INVALID'); }
        $manual=$import&&($descriptor['media_manual']??false)===true;
        $preserve=$manual&&self::preserves_png($descriptor);
        $base = self::approved_base($before, $authorization,$preserve);
        if (is_wp_error($base) || !$base['admissible']) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        if (!is_string($candidatePath) || !is_file($candidatePath) || is_link($candidatePath)
            || lstat($candidatePath)['nlink'] !== 1) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        $scan = $preserve?self::preserved_png($candidatePath,true):WP_Seed_Pixel_Metadata::read($candidatePath);
        if (is_wp_error($scan) || $scan['format'] !== 'png' || $scan['categories']
            || $scan['width'] > ($import ? $descriptor['width'] : 750) || $scan['height'] > ($import ? $descriptor['height'] : 937) || $scan['width'] < 1 || $scan['height'] < 1
            || $scan['width'] > $before['width'] || $scan['height'] > $before['height']
            || (isset($descriptor['sha256']) && $descriptor['sha256'] !== $scan['sha256'])) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        $meta_before = maybe_unserialize($before['rows']['_wp_attachment_metadata'][0] ?? '');
        if (!is_array($meta_before)) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        if($preserve){
            $original=$base['manifest']['files'][$before['relative']];
            if($scan['color_sha256']!==$original['color_sha256']
                ||$scan['width']!==$before['width']||$scan['height']!==$before['height']){return new WP_Error('VERIFY_FAILED');}
            if($scan['image_sha256']!==$original['image_sha256']){
                $source=self::path($before['relative']);
                $png=WP_Seed_Pixel_PNG_Processor::inspect($candidatePath);
                if(($descriptor['refiltered']??false)!==true||is_wp_error($source)||is_wp_error($png)
                    ||!WP_Seed_Pixel_PNG_Processor::same_samples($source,$candidatePath,$png['header'])){return new WP_Error('VERIFY_FAILED');}
            }
        }
        $sizes = $preserve?($meta_before['sizes']??array()):WP_Seed_Pixel_Approved_PNG::plan_sizes($meta_before, wp_get_registered_image_subsizes(),
            $import ? array('width' => $descriptor['width'], 'height' => $descriptor['height']) : array());
        if (is_wp_error($sizes)) { return $sizes; }
        $geometry = array(); $prefix = dirname($before['relative']); $prefix = $prefix === '.' ? '' : $prefix . '/';
        foreach ($sizes as $size) {
            $relative = $prefix . $size['file'];
            if (isset($geometry[$relative]) && $geometry[$relative] !== $size) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
            $geometry[$relative] = $size;
        }
        $parent = WP_Seed_Pixel_Master_Storage::directory(array('job_id' => 0, 'id' => 0));
        if (is_wp_error($parent)) { return $parent; }
        $budget = WP_Seed_Pixel_Storage_Budget::admit(self::capacity($base) + 16777216, $parent);
        if (is_wp_error($budget)) { return $budget; }
        $checkpoint=null;
        if($import){$saved=WP_Seed_Pixel_PNG_Import::derivative_stage($authorization);if(is_wp_error($saved)){return $saved;}$stage=$saved['path'];
            $checkpoint=WP_Seed_Pixel_PNG_Checkpoint::open($stage,array('attachment_id'=>(int)$before['attachment_id'],'job_id'=>$saved['job_id'],'before_hash'=>hash('sha256',wp_json_encode($before)),'authorization'=>$saved['planning_authorization']??$authorization,'descriptor'=>$descriptor,'sizes'=>$sizes));if(is_wp_error($checkpoint)){return $checkpoint;}
        }else{$stage=$parent.'/approved-'.bin2hex(random_bytes(16));if(!mkdir($stage,0700)){return new WP_Error('BACKUP_FAILED');}}
        $keep = false;
        try {
        $copy = $checkpoint?$checkpoint->run('master',function()use($candidatePath,$stage,$scan){$r=self::private_copy($candidatePath,$stage.'/master.png',$scan['sha256'],filesize($candidatePath));if(is_wp_error($r)){return $r;}return array('value'=>true,'files'=>array($stage.'/master.png'));}):self::copy($candidatePath, $stage . '/master.png', $scan['sha256'], filesize($candidatePath));
        if (is_wp_error($copy)) { return $copy; }
        $files = array(); $index = 0; $total_after = 0;
        foreach ($base['manifest']['files'] as $relative => $old) {
            if ($old['format'] !== 'png') { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
            $target = $stage . '/' . sprintf('approved-%04d.png', $index++);
            $work=function()use($descriptor,$target,$geometry,$relative,$scan,$stage,$before,$old,$import,$authorization,$preserve){
            if(file_exists($target)&&(is_link($target)||lstat($target)['nlink']!==1||fileowner($target)!==fileowner($stage))){return new WP_Error('EVIDENCE_INVALID');}
            $encoded = false;
            $size = $geometry[$relative] ?? null;
            $same_size = isset($geometry[$relative]) && $geometry[$relative]['width'] === $scan['width'] && $geometry[$relative]['height'] === $scan['height'];
            if ($preserve&&$relative!==$before['relative']) {
                $source=self::path($relative);if(is_wp_error($source)){return $source;}
                $made=self::private_copy($source,$target,$old['before_sha256'],$old['before_bytes']);if(is_wp_error($made)){return $made;}
                $size=$size??array('width'=>$old['width'],'height'=>$old['height']);
            } elseif ($import && isset($descriptor['bundle_sha256'])) {
                $w=$relative===$before['relative']?$descriptor['width']:($size['width']??0);
                $h=$relative===$before['relative']?$descriptor['height']:($size['height']??0);
                $external=WP_Seed_Pixel_PNG_Bundle::derivative($authorization,$relative,$w,$h);
                if(is_wp_error($external)){return $external;}
                $made=self::private_copy($external['path'],$target,$external['descriptor']['sha256'],$external['descriptor']['bytes']);
                if(is_wp_error($made)){return $made;}
            } elseif ($relative === $before['relative'] || $same_size) {
                $made = $import?self::private_copy($stage.'/master.png',$target,$scan['sha256'],filesize($stage.'/master.png')):self::copy($stage . '/master.png', $target, $scan['sha256'], filesize($stage . '/master.png'));
                if (is_wp_error($made)) { return $made; }
            } else {
                $editor = self::approved_editor($stage . '/master.png');
                if (is_wp_error($editor)) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
                if (!$size) {
                    list($width, $height) = wp_constrain_dimensions($scan['width'], $scan['height'], $old['width'], $old['height']);
                    $size = array('width' => $width, 'height' => $height, 'crop' => false);
                }
                if ($size['width'] !== $scan['width'] || $size['height'] !== $scan['height']) {
                    $resized = $editor->resize($size['width'], $size['height'], $size['crop']);
                    if (is_wp_error($resized)) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
                }
                $saved = $editor->save($target, 'image/png');
                if (is_wp_error($saved) || ($saved['path'] ?? '') !== $target) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
                $encoded = true;
                unset($editor);
                if ($import) {
                    $optimized = WP_Seed_Pixel_PNG_Import::optimize_derivative($target, $authorization, $size['width'], $size['height']);
                    if (is_wp_error($optimized)) { return $optimized; }
                }
            }
            $after = $preserve?self::preserved_png($target,$relative===$before['relative']):WP_Seed_Pixel_Metadata::read($target);
            if (is_wp_error($after) || $after['categories'] || $after['format'] !== 'png'
                || $after['width'] > ($import ? $descriptor['width'] : 750) || $after['height'] > ($import ? $descriptor['height'] : 937) || !chmod($target, 0600)
                || ($relative !== $before['relative'] && ($after['width'] !== $size['width'] || $after['height'] !== $size['height']))
                || !self::identity($target, $after['sha256'], filesize($target))) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
            $entry = $old;
            $entry['classification'] = 'B'; $entry['before_width'] = $old['width']; $entry['before_height'] = $old['height'];
            $entry['before_image_sha256'] = $old['image_sha256']; $entry['before_color_sha256'] = $old['color_sha256'];
            $entry['width'] = $after['width']; $entry['height'] = $after['height'];
            $entry['after_sha256'] = $after['sha256']; $entry['after_bytes'] = filesize($target);
            $entry['image_sha256'] = $after['image_sha256']; $entry['color_sha256'] = $after['color_sha256'];
            $entry['encoded'] = $encoded ? 1 : 0;
            $entry['removed_bytes'] = $old['before_bytes'] - $entry['after_bytes']; $entry['staged'] = basename($target);
            return array('value'=>$entry,'files'=>array($target));};
            if($checkpoint){$entry=$checkpoint->run('derivative-'.($index-1),$work);}else{$made=$work();if(is_wp_error($made)){return $made;}$entry=$made['value'];}
            $files[$relative] = $entry; $total_after += $entry['after_bytes'];
        }
        $manifest = array('version' => WP_Seed_Pixel_Metadata_Public_Graph::VERSION, 'attachment_id' => $before['attachment_id'],
            'master' => $before['relative'], 'files' => $files, 'operation' => 'approved_png',
            'approved_png' => $descriptor, 'authorization' => $authorization, 'staging' => $stage);
        if(isset($descriptor['bundle_sha256'])||$manual){$manifest['publication']='immutable-generation-1';}
        $meta = WP_Seed_Pixel_Master_Adapter::approved_metadata($before, $manifest);
        if (is_wp_error($meta)) { return $meta; }
        $manifest['after_metadata'] = $meta;
        if (!WP_Seed_Pixel_Master_Storage::sync_directory($stage)) { return new WP_Error('BACKUP_FAILED'); }
        $keep = true;
        return array('manifest' => $manifest, 'signature' => hash('sha256', wp_json_encode($manifest)),
            'admissible' => true, 'blockers' => array(), 'no_op' => false, 'public_bytes' => $base['public_bytes'],
            'modified_files' => count($files), 'clean_files' => 0, 'metadata_bytes_removed' => $base['metadata_bytes_removed'],
            'after_bytes' => $total_after, 'write_certified' => false);
        } catch(RuntimeException $e){$parts=explode(' :: ',$e->getMessage(),2);return new WP_Error($parts[0],$parts[1]??'');} finally {
            if($checkpoint instanceof WP_Seed_Pixel_PNG_Checkpoint){$checkpoint->close();}
            if (!$keep&&!$import) { self::cleanup_stage($stage); }
        }
    }

    private static function cleanup_stage($stage, array $expected = array()) {
        $parent = WP_Seed_Pixel_Master_Storage::directory(array('job_id' => 0, 'id' => 0), false);
        if (is_wp_error($parent) || !WP_Seed_Pixel_Authority::valid_all()
            || !preg_match('~^' . preg_quote($parent, '~') . '/approved-[a-f0-9]{32}$~D', $stage)
            || is_link($stage)) { return new WP_Error('EVIDENCE_INVALID'); }
        if (!file_exists($stage)) { return true; }
        if (realpath($stage) !== $stage || fileowner($stage) !== fileowner($parent) || (fileperms($stage) & 0077)) { return new WP_Error('EVIDENCE_INVALID'); }
        $owned = array();
        foreach (scandir($stage) as $name) {
            if ($name === '.' || $name === '..') { continue; }
            $path = $stage . '/' . $name; $s = lstat($path);
            if (!preg_match('/^(master|approved-[0-9]{4})\.png$/D', $name) || is_link($path) || !is_file($path)
                || $s['nlink'] !== 1 || $s['uid'] !== fileowner($stage)
                || ($expected && (!isset($expected[$name]) || !self::identity($path, $expected[$name]['sha256'], $expected[$name]['bytes'])))) { return new WP_Error('EVIDENCE_INVALID'); }
            $owned[$path] = $s;
        }
        foreach ($owned as $path => $s) {
            clearstatcache(true, $path);
            $now = lstat($path);
            foreach (array('dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size', 'mtime', 'ctime') as $key) {
                if ($now[$key] !== $s[$key]) { return new WP_Error('EVIDENCE_INVALID'); }
            }
            if (!WP_Seed_Pixel_Authority::valid_all() || !unlink($path)) { return new WP_Error('BACKUP_FAILED'); }
        }
        return rmdir($stage) && WP_Seed_Pixel_Master_Storage::sync_directory($parent) ? true : new WP_Error('BACKUP_FAILED');
    }

    /** Call under the admission locks if SQL registration fails; no public files are touched. */
    public static function cleanup_plan(array $plan) {
        if (!self::approved($plan)) { return new WP_Error('NOT_SUPPORTED', 'Graph guard '. __LINE__); }
        $manifest=$plan['manifest'];$v=get_post_meta((int)($manifest['attachment_id']??0),WP_Seed_Pixel_PNG_Import::META,true);
        if(($manifest['authorization']['mode']??'')==='native_import_local'&&is_array($v)&&($v['derivative_stage']??null)===($manifest['staging']??null)&&isset($v['planning_authorization'])){
            // Retain signed calculation evidence; it is not an implicit recovery purge.
            return WP_Seed_Pixel_Authority::valid_all()?true:new WP_Error('LOCKED');
        }
        $expected = array();
        foreach ($plan['manifest']['files'] as $entry) {
            $expected[$entry['staged']] = array('sha256' => $entry['after_sha256'], 'bytes' => $entry['after_bytes']);
        }
        $master = $plan['manifest']['files'][$plan['manifest']['master']];
        $expected['master.png'] = array('sha256' => $master['after_sha256'], 'bytes' => $master['after_bytes']);
        return self::cleanup_stage($plan['manifest']['staging'], $expected);
    }

    private static function staged(array $p, array $entry) {
        $parent = WP_Seed_Pixel_Master_Storage::directory(array('job_id' => 0, 'id' => 0), false);
        if (is_wp_error($parent)) { return $parent; }
        $stage = $p['manifest']['staging'] ?? '';
        if (!is_string($stage) || !preg_match('~^' . preg_quote($parent, '~') . '/approved-[a-f0-9]{32}$~D', $stage)
            || is_link($stage) || realpath($stage) !== $stage || (fileperms($stage) & 0077)
            || fileowner($stage) !== fileowner($parent) || !preg_match('/^approved-[0-9]{4}\.png$/D', $entry['staged'] ?? '')) {
            return new WP_Error('EVIDENCE_INVALID');
        }
        $path = $stage . '/' . $entry['staged'];
        return self::identity($path, $entry['after_sha256'], $entry['after_bytes']) && fileowner($path) === fileowner($stage)
            ? $path : new WP_Error('EVIDENCE_INVALID');
    }

    private static function allowed(array $item) {
        return self::enabled() && WP_Seed_Pixel_Master_Storage::enabled()
            && WP_Seed_Pixel_Authority::valid(0) && WP_Seed_Pixel_Authority::valid((int) $item['attachment_id']);
    }
    private static function boundary($name, array $item) { do_action('wp_seed_pixel_metadata_graph_boundary', $name, (int) $item['id']); }
    private static function path($relative) { return WP_Seed_Pixel_Files::path(wp_upload_dir(null, false)['basedir'] . '/' . $relative); }
    private static function identity($path, $hash, $bytes) {
        clearstatcache(true, $path); $s = @lstat($path);
        return $s && is_file($path) && !is_link($path) && $s['nlink'] === 1 && $s['size'] === $bytes && hash_file('sha256', $path) === $hash;
    }
    private static function copy($source, $target, $hash, $bytes) {
        if (!WP_Seed_Pixel_Authority::valid_all() || !self::identity($source, $hash, $bytes)) { return new WP_Error('EVIDENCE_INVALID'); }
        if (file_exists($target) || is_link($target)) { return self::identity($target, $hash, $bytes) ? true : new WP_Error('EVIDENCE_INVALID'); }
        $in = @fopen($source, 'rb'); $out = @fopen($target, 'xb');
        if (!$in || !$out) { if ($in) { fclose($in); } if ($out) { fclose($out); } return new WP_Error('BACKUP_FAILED'); }
        $n = stream_copy_to_stream($in, $out); $ok = $n === $bytes && fflush($out) && (!function_exists('fsync') || fsync($out));
        fclose($in); fclose($out);
        return $ok && WP_Seed_Pixel_Authority::valid_all() && self::identity($target, $hash, $bytes) ? true : new WP_Error('BACKUP_FAILED');
    }
    private static function private_copy($source,$target,$hash,$bytes){
        if(file_exists($target)&&(is_link($target)||lstat($target)['nlink']!==1||fileowner($target)!==fileowner(dirname($target)))){return new WP_Error('EVIDENCE_INVALID');}
        $tmp=$target.'.'.bin2hex(random_bytes(8));$r=self::copy($source,$tmp,$hash,$bytes);if(is_wp_error($r)){return $r;}
        return rename($tmp,$target)&&self::identity($target,$hash,$bytes)&&WP_Seed_Pixel_Master_Storage::sync_directory(dirname($target))?true:new WP_Error('BACKUP_FAILED');
    }
    private static function persist($dir, array $r, $phase) {
        $r['phase'] = $phase;
        return WP_Seed_Pixel_Master_Storage::save($dir, $r);
    }
    private static function frozen(array $item) {
        $data = json_decode($item['data'], true); $p = $data['metadata_graph'] ?? null;
        if (!is_array($p) || empty($p['admissible']) || empty($p['modified_files']) || !isset($p['manifest'], $p['signature'])
            || !is_string($p['signature']) || !is_array($p['manifest'])
            || !hash_equals($p['signature'], hash('sha256', wp_json_encode($p['manifest'])))
            || $p['manifest']['attachment_id'] !== (int) $item['attachment_id']) { return new WP_Error('EVIDENCE_INVALID'); }
        $before = $data['before'] ?? null; $modified = 0; $bytes = 0;
        if (!is_array($before) || !isset($before['files'], $before['relative'])
            || ($p['manifest']['version'] ?? '') !== WP_Seed_Pixel_Metadata_Public_Graph::VERSION
            || ($p['manifest']['master'] ?? '') !== $before['relative']
            || !is_array($p['manifest']['files'] ?? null)
            || count($p['manifest']['files']) !== count($before['files'])) { return new WP_Error('EVIDENCE_INVALID'); }
        $approved = self::approved($p);
        if (isset($data['approved_png']) && !$approved) { return new WP_Error('EVIDENCE_INVALID'); }
        $authorization = $p['manifest']['authorization'] ?? array('mode'=>'local');
        $import = ($authorization['mode'] ?? '') === 'native_import_local';
        $descriptor = $p['manifest']['approved_png'] ?? array();
        if ($import && ($authorization['descriptor_hash'] ?? '') !== hash('sha256', wp_json_encode($descriptor))) { return new WP_Error('EVIDENCE_INVALID'); }
        if ($approved && (!( $import ? self::import_authorized($authorization, $before) : WP_Seed_Pixel_Approved_PNG_Authorization::resume($authorization)) || ($before['mime'] ?? '') !== 'image/png'
            || !is_array($p['manifest']['approved_png'] ?? null) || !$p['manifest']['approved_png']
            || !class_exists('WP_Seed_Pixel_Approved_PNG') || (!$import && ($before['attachment_id'] !== WP_Seed_Pixel_Approved_PNG::ATTACHMENT_ID
            || $before['sha256'] !== WP_Seed_Pixel_Approved_PNG::SOURCE_SHA256))
            || ($import && (($descriptor['attachment_id'] ?? 0) !== $before['attachment_id'] || ($descriptor['source_sha256'] ?? '') !== $before['sha256']))
            || (isset($data['approved_png']) && $data['approved_png'] !== $p['manifest']['approved_png']))) { return new WP_Error('EVIDENCE_INVALID'); }
        if ($approved && isset($data['approved_png_authorization']) && $data['approved_png_authorization'] !== $authorization) { return new WP_Error('EVIDENCE_INVALID'); }
        foreach ($p['manifest']['files'] as $relative => $entry) {
            $source = $before['files'][$relative] ?? null;
            if (!is_array($entry) || !is_array($source) || ($entry['relative'] ?? null) !== $relative
                || ($entry['roles'] ?? null) !== $source['roles']
                || ($entry['before_sha256'] ?? null) !== $source['sha256']
                || ($entry['before_bytes'] ?? null) !== $source['bytes']
                || !in_array($entry['classification'] ?? '', array('A', 'B'), true)) { return new WP_Error('EVIDENCE_INVALID'); }
            if ($approved) {
                foreach (array('before_sha256', 'after_sha256', 'before_image_sha256', 'before_color_sha256', 'image_sha256', 'color_sha256') as $key) {
                    if (!is_string($entry[$key] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $entry[$key])) { return new WP_Error('EVIDENCE_INVALID'); }
                }
                foreach (array('before_width', 'before_height', 'width', 'height', 'after_bytes') as $key) {
                    if (!is_int($entry[$key] ?? null) || $entry[$key] < 1) { return new WP_Error('EVIDENCE_INVALID'); }
                }
                if ($entry['classification'] !== 'B' || ($entry['format'] ?? '') !== 'png'
                    || $entry['width'] > min($import ? ($descriptor['width'] ?? 0) : 750, $entry['before_width']) || $entry['height'] > min($import ? ($descriptor['height'] ?? 0) : 937, $entry['before_height'])
                    || ($entry['removed_bytes'] ?? null) !== $entry['before_bytes'] - $entry['after_bytes']) { return new WP_Error('EVIDENCE_INVALID'); }
            }
            $bytes += $source['bytes'];
            if ($entry['classification'] === 'B') { $modified++; }
        }
        if ($modified !== $p['modified_files'] || !$modified || $bytes !== $p['public_bytes']) { return new WP_Error('EVIDENCE_INVALID'); }
        if ($approved) {
            $master = $p['manifest']['files'][$before['relative']];
            if ($master['before_width'] !== $before['width'] || $master['before_height'] !== $before['height']
                || $master['after_sha256'] !== ($import ? ($descriptor['sha256'] ?? '') : WP_Seed_Pixel_Approved_PNG::CANDIDATE_SHA256)
                || $master['after_bytes'] !== ($import ? ($descriptor['bytes'] ?? 0) : WP_Seed_Pixel_Approved_PNG::BYTES)
                || $master['width'] !== ($import ? ($descriptor['width'] ?? 0) : WP_Seed_Pixel_Approved_PNG::WIDTH) || $master['height'] !== ($import ? ($descriptor['height'] ?? 0) : WP_Seed_Pixel_Approved_PNG::HEIGHT)) { return new WP_Error('EVIDENCE_INVALID'); }
            $after = WP_Seed_Pixel_Master_Adapter::approved_metadata($before, $p['manifest']);
            if (is_wp_error($after) || $after !== ($p['manifest']['after_metadata'] ?? null)) { return new WP_Error('EVIDENCE_INVALID'); }
        }
        return $p;
    }
    public static function journal(array $item, $dir) {
        $r = WP_Seed_Pixel_Master_Storage::load($dir, $item); if (is_wp_error($r) || !$r) { return $r; }
        $p = self::frozen($item); if (is_wp_error($p)) { return $p; }
        if (($r['graph_version'] ?? '') !== self::VERSION || ($r['graph_plan'] ?? null) !== $p['manifest']
            || ($r['graph_signature'] ?? '') !== $p['signature']) { return new WP_Error('EVIDENCE_INVALID'); }
        $index = 0;
        foreach ($p['manifest']['files'] as $relative => $entry) {
            if ($entry['classification'] !== 'B') { continue; }
            $file = $r['graph_files'][$relative] ?? null;
            if (!is_array($file) || ($file['entry'] ?? null) !== $entry
                || ($file['original'] ?? '') !== sprintf('graph-original-%04d.bin', $index)
                || ($file['candidate'] ?? '') !== sprintf('graph-candidate-%04d.bin', $index)
                || ($file['restore'] ?? '') !== sprintf('graph-restore-%04d.bin', $index)
                || !is_int($file['mode'] ?? null) || $file['mode'] < 0 || $file['mode'] > 0777
                || !is_int($file['uid'] ?? null) || !is_int($file['gid'] ?? null)) { return new WP_Error('EVIDENCE_INVALID'); }
            $index++;
        }
        if (count($r['graph_files'] ?? array()) !== $index) { return new WP_Error('EVIDENCE_INVALID'); }
        return $r;
    }
    public static function freshness(array $item) {
        $p = self::frozen($item); if (is_wp_error($p)) { return $p; }
        $data = json_decode($item['data'], true);
        $fresh = WP_Seed_Pixel_Master_Adapter::snapshot((int) $item['attachment_id'], false, true);
        if (is_wp_error($fresh) || $fresh !== $data['before']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
        if (self::approved($p)) {
            $grant = self::approval_before($p['manifest']['authorization'] ?? array('mode'=>'local'), $fresh);
            if (is_wp_error($grant)) { return $grant; }
        }
        $again = self::approved($p) ? self::approved_base($fresh, $p['manifest']['authorization'] ?? array(),
            self::preserves_png($p['manifest']['approved_png']??array())) : WP_Seed_Pixel_Metadata_Public_Graph::plan($fresh);
        if (self::approved($p)) {
            if (is_wp_error($again) || !$again['admissible']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
            foreach ($p['manifest']['files'] as $relative => $e) {
                $old = $again['manifest']['files'][$relative] ?? null;
                if (!$old || $old['width'] !== $e['before_width'] || $old['height'] !== $e['before_height']
                    || $old['image_sha256'] !== $e['before_image_sha256'] || $old['color_sha256'] !== $e['before_color_sha256']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
                $staged = self::staged($p, $e); if (is_wp_error($staged)) { return $staged; }
            }
            return true;
        }
        return !is_wp_error($again) && $again['admissible'] && hash_equals($p['signature'], $again['signature'])
            ? true : new WP_Error('METADATA_GRAPH_CHANGED');
    }
    public static function prepare(array $item, array $policy) {
        if (!self::allowed($item)) { return new WP_Error('METADATA_CERTIFICATION_REQUIRED'); }
        $p = self::frozen($item); if (is_wp_error($p)) { return $p; }
        if (!self::approved($p) && ($policy['intent']['metadata'] ?? '') !== 'anonymize') { return new WP_Error('METADATA_CERTIFICATION_REQUIRED'); }
        $fresh = self::freshness($item); if (is_wp_error($fresh)) { return $fresh; }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item); if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir); if (is_wp_error($r)) { return $r; }
        if ($r && $r['policy_hash'] !== WP_Seed_Pixel_Policy::hash($policy)) { return new WP_Error('EVIDENCE_INVALID'); }
        if (!$r) {
            $data = json_decode($item['data'], true);
            $r = array('job_id' => (int) $item['job_id'], 'item_id' => (int) $item['id'], 'before' => $data['before'],
                'policy_hash' => WP_Seed_Pixel_Policy::hash($policy), 'graph_version' => self::VERSION,
                'graph_plan' => $p['manifest'], 'graph_signature' => $p['signature'], 'candidate' => null, 'after' => null,
                'graph_files' => array(), 'graph_effects' => array(), 'recovery_bytes' => 0, 'candidate_bytes' => 0);
            $master = $p['manifest']['files'][$data['before']['relative']];
            $r['candidate'] = array('sha256' => $master['after_sha256'], 'bytes' => $master['after_bytes'], 'width' => $master['width'],
                'height' => $master['height'], 'encoded' => 0, 'processor' => WP_Seed_Pixel_Metadata::VERSION);
            if (isset($data['before']['rows']['_wp_attachment_metadata'])) {
                $r['after'] = maybe_unserialize($data['before']['rows']['_wp_attachment_metadata'][0]);
                $r['after']['filesize'] = $master['after_bytes'];
                foreach ($r['after']['sizes'] ?? array() as $name => $size) {
                    $relative = dirname($data['before']['relative']) . '/' . $size['file'];
                    if (isset($p['manifest']['files'][$relative])) { $r['after']['sizes'][$name]['filesize'] = $p['manifest']['files'][$relative]['after_bytes']; }
                }
                $categories = array(); foreach ($p['manifest']['files'] as $e) { $categories = array_merge($categories, $e['categories']); }
                $r['witness'] = array('job_id' => (int) $item['job_id'], 'item_id' => (int) $item['id'], 'engine' => self::VERSION,
                    'source_sha256' => $data['before']['sha256'], 'sha256' => $master['after_sha256'], 'policy_hash' => $r['policy_hash'],
                    'metadata' => 'anonymized', 'metadata_anonymized' => true, 'metadata_categories' => array_values(array_unique($categories)),
                    'metadata_removed_bytes' => $p['metadata_bytes_removed'], 'graph_signature' => $p['signature'],
                    'public_file_count' => count($p['manifest']['files']), 'recovery_file_count' => $p['modified_files']);
                if (self::approved($p)) {
                    $r['after'] = $p['manifest']['after_metadata'];
                    $r['candidate']['processor'] = 'approved_png';
                    $r['witness']['approved_png'] = $p['manifest']['approved_png'];
                    $r['witness']['operation'] = 'approved_png';
                    if(($p['manifest']['approved_png']['method']??'')==='lossless'){
                        $r['witness']['metadata']='preserved';$r['witness']['metadata_anonymized']=false;
                    }
                }
            }
            $index = 0;
            foreach ($p['manifest']['files'] as $relative => $entry) {
                if ($entry['classification'] !== 'B') { continue; }
                $path = self::path($relative); if (is_wp_error($path)) { return $path; }
                $s = lstat($path);
                if ($s['dev'] !== stat($dir)['dev']) { return new WP_Error('UNSUPPORTED_STORAGE'); }
                $r['graph_files'][$relative] = array('entry' => $entry, 'mode' => $s['mode'] & 0777, 'uid' => $s['uid'], 'gid' => $s['gid'],
                    'original' => sprintf('graph-original-%04d.bin', $index), 'candidate' => sprintf('graph-candidate-%04d.bin', $index),
                    'restore' => sprintf('graph-restore-%04d.bin', $index));
                $r['recovery_bytes'] += $entry['before_bytes']; $r['candidate_bytes'] += $entry['after_bytes']; $index++;
            }
            // Count the native graph, exact originals, candidates, largest restore and journal headroom.
            $r['peak_budget'] = $p['public_bytes'] + $r['recovery_bytes'] + $r['candidate_bytes']
                + max(array_column(array_column($r['graph_files'], 'entry'), 'before_bytes')) + 4 * strlen(wp_json_encode($r));
            if(($p['manifest']['publication']??null)==='immutable-generation-1'){$r['peak_budget']+=$r['candidate_bytes'];}
            $budget = WP_Seed_Pixel_Storage_Budget::admit($r['peak_budget'], $dir); if (is_wp_error($budget)) { return $budget; }
            if (($policy['capacity_bytes'] ?? 0) < $r['peak_budget']) { return new WP_Error('QUOTA_UNKNOWN'); }
            $r = self::persist($dir, $r, 'graph_preparing'); if (is_wp_error($r)) { return $r; }
            self::boundary('after_plan', $item);
        }
        if (!in_array($r['phase'], array('graph_preparing', 'graph_prepared'), true)) { return new WP_Error('RECOVERY_REQUIRED'); }
        foreach ($r['graph_files'] as $relative => $file) {
            $e = $file['entry']; $path = self::path($relative); if (is_wp_error($path)) { return $path; }
            $copy = self::copy($path, $dir . '/' . $file['original'], $e['before_sha256'], $e['before_bytes']); if (is_wp_error($copy)) { return $copy; }
            $candidate = $dir . '/' . $file['candidate'];
            if (!file_exists($candidate) && !is_link($candidate)) {
                if (self::approved($p)) {
                    $staged = self::staged($p, $e); if (is_wp_error($staged)) { return $staged; }
                    $created = self::copy($staged, $candidate, $e['after_sha256'], $e['after_bytes']);
                } else { $created = WP_Seed_Pixel_Metadata::create($dir . '/' . $file['original'], $candidate); }
                if (is_wp_error($created)) { return $created; }
            }
            if (!self::identity($candidate, $e['after_sha256'], $e['after_bytes'])) { return new WP_Error('EVIDENCE_INVALID'); }
            $verified = self::preserves_png($p['manifest']['approved_png']??array())
                ?self::preserved_png($candidate,$relative===$p['manifest']['master']):WP_Seed_Pixel_Metadata::read($candidate);
            if (is_wp_error($verified) || $verified['categories'] || $verified['image_sha256'] !== $e['image_sha256']
                || $verified['color_sha256'] !== $e['color_sha256'] || $verified['width'] !== $e['width'] || $verified['height'] !== $e['height']) { return new WP_Error('VERIFY_FAILED'); }
        }
        self::boundary('after_candidates', $item);
        foreach ($r['graph_files'] as $file) {
            $e = $file['entry'];
            if (!self::identity($dir . '/' . $file['original'], $e['before_sha256'], $e['before_bytes'])) { return new WP_Error('BACKUP_FAILED'); }
        }
        self::boundary('after_recovery', $item);
        $fresh = self::freshness($item); if (is_wp_error($fresh)) { return $fresh; }
        $r = self::persist($dir, $r, 'graph_prepared'); if (!is_wp_error($r)) { self::boundary('after_prepared', $item); }
        return $r;
    }
    private static function replace($candidate, $path, $sha, $bytes, array $file) {
        if (!WP_Seed_Pixel_Authority::valid_all() || !self::identity($candidate, $sha, $bytes)
            || is_link($path) || !is_file($path) || stat($candidate)['dev'] !== stat($path)['dev']
            || fileowner($candidate) !== $file['uid'] || fileowner($path) !== $file['uid'] || filegroup($path) !== $file['gid']
            || !chmod($candidate, $file['mode']) || !chgrp($candidate, $file['gid'])) { return new WP_Error('SWAP_FAILED'); }
        $f = fopen($candidate, 'rb'); $ok = !function_exists('fsync') || fsync($f); fclose($f);
        if (!$ok || !WP_Seed_Pixel_Authority::valid_all() || !rename($candidate, $path)
            || !WP_Seed_Pixel_Master_Storage::sync_directory(dirname($path))) { return new WP_Error('SWAP_FAILED'); }
        return self::identity($path, $sha, $bytes) ? true : new WP_Error('VERIFY_FAILED');
    }
    public static function verify(array $item, array $r, $original = false) {
        if(isset($r['generation'])){return self::generation_verify($item,$r,$original);}
        $fresh = WP_Seed_Pixel_Master_Adapter::snapshot((int) $item['attachment_id'], true, true);
        if (is_wp_error($fresh) || array_keys($fresh['files']) !== array_keys($r['before']['files'])
            || $fresh['url'] !== $r['before']['url'] || $fresh['guid'] !== $r['before']['guid']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
        if (isset($r['witness'])) {
            $observed = WP_Seed_Pixel_Master_Adapter::observe($r);
            if (is_wp_error($observed)) { return $observed; }
            if (in_array($r['phase'] ?? '', array('graph_committed', 'graph_purge_intent', 'graph_purged'), true) && (!$observed['meta_after'] || !$observed['witness_after'] || !$observed['references_after'])) { return new WP_Error('METADATA_CONFLICT'); }
            if (($r['phase'] ?? '') === 'graph_restored' && (!$observed['meta_before'] || !$observed['witness_before'] || !$observed['references_before'])) { return new WP_Error('METADATA_CONFLICT'); }
        } elseif ($fresh['rows'] !== $r['before']['rows']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
        foreach ($r['graph_plan']['files'] as $relative => $e) {
            $path = self::path($relative); if (is_wp_error($path)) { return $path; }
            $before = $original || $e['classification'] === 'A';
            if (($fresh['files'][$relative]['roles'] ?? null) !== $e['roles']
                || !self::identity($path, $before ? $e['before_sha256'] : $e['after_sha256'], $before ? $e['before_bytes'] : $e['after_bytes'])) { return new WP_Error('VERIFY_FAILED'); }
            $reduced_before = $original && ($r['graph_plan']['operation'] ?? '') === 'approved_png';
            $v = $reduced_before ? self::approved_read($path, $e['before_sha256'], $e['before_bytes']) : WP_Seed_Pixel_Metadata::read($path);
            if (is_wp_error($v) || (!$original && $v['categories']) || $v['width'] !== ($reduced_before ? $e['before_width'] : $e['width'])
                || $v['height'] !== ($reduced_before ? $e['before_height'] : $e['height'])
                || $v['image_sha256'] !== ($reduced_before ? $e['before_image_sha256'] : $e['image_sha256'])
                || $v['color_sha256'] !== ($reduced_before ? $e['before_color_sha256'] : $e['color_sha256'])) { return new WP_Error('METADATA_PUBLIC_COPY'); }
        }
        return true;
    }
    public static function switch_graph(array $item, array $policy) {
        if (!self::allowed($item)) { return new WP_Error('METADATA_CERTIFICATION_REQUIRED'); }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false); if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir); if (is_wp_error($r) || !$r) { return new WP_Error('EVIDENCE_INVALID'); }
        if(self::immutable_generation($r)){return self::generation_publish($item,$policy,$r,$dir);}
        if ($r['phase'] === 'graph_committed') { $v = self::verify($item, $r); return is_wp_error($v) ? $v : $r; }
        if ($r['phase'] !== 'graph_prepared') { return new WP_Error('RECOVERY_REQUIRED'); }
        if ($r['policy_hash'] !== WP_Seed_Pixel_Policy::hash($policy)) { return new WP_Error('EVIDENCE_INVALID'); }
        $fresh = self::freshness($item); if (is_wp_error($fresh)) { return $fresh; }
        foreach ($r['graph_files'] as $f) {
            $e = $f['entry'];
            if (!self::identity($dir . '/' . $f['original'], $e['before_sha256'], $e['before_bytes'])
                || !self::identity($dir . '/' . $f['candidate'], $e['after_sha256'], $e['after_bytes'])) { return new WP_Error('BACKUP_FAILED'); }
        }
        try {
        $r = self::persist($dir, $r, 'graph_switching'); if (is_wp_error($r)) { return self::rollback_error($item,$r); }
        foreach ($r['graph_files'] as $relative => $file) {
            $e = $file['entry']; $path = self::path($relative); if (is_wp_error($path)) { return self::rollback_error($item, $path); }
            $refs = self::approval_references($r['graph_plan']['authorization'] ?? array('mode'=>'local'), $r['before']);
            if (is_wp_error($refs)) { return self::rollback_error($item, $refs); }
            if (!self::identity($path, $e['before_sha256'], $e['before_bytes'])) { return self::rollback_error($item, new WP_Error('METADATA_GRAPH_CHANGED')); }
            $r['graph_effects'][$relative] = 'intent'; $r = self::persist($dir, $r, 'graph_switching'); if (is_wp_error($r)) { return self::rollback_error($item,$r); }
            $move = self::replace($dir . '/' . $file['candidate'], $path, $e['after_sha256'], $e['after_bytes'], $file);
            if (is_wp_error($move)) { return self::rollback_error($item, $move); }
            self::boundary('after_rename_' . count($r['graph_effects']), $item);
            $r['graph_effects'][$relative] = 'switched'; $r = self::persist($dir, $r, 'graph_switching'); if (is_wp_error($r)) { return self::rollback_error($item,$r); }
            self::boundary('after_file_' . count($r['graph_effects']), $item);
        }
        $r = self::persist($dir, $r, 'graph_verifying'); if (is_wp_error($r)) { return self::rollback_error($item,$r); }
        self::boundary('before_verify', $item);
        $v = self::verify($item, $r); if (is_wp_error($v)) { return self::rollback_error($item, $v); }
        self::boundary('before_commit', $item);
        $refs = self::approval_references($r['graph_plan']['authorization'] ?? array('mode'=>'local'), $r['before']);
        if (is_wp_error($refs)) { return self::rollback_error($item, $refs); }
        if (isset($r['witness'])) {
            $db = WP_Seed_Pixel_Master_Adapter::reconcile($r); if (is_wp_error($db)) { return self::rollback_error($item, $db); }
            if (!$db['meta_after'] || !$db['witness_after'] || !$db['references_after']) { return self::rollback_error($item, new WP_Error('METADATA_CONFLICT')); }
            $v = self::verify($item, $r); if (is_wp_error($v)) { return self::rollback_error($item, $v); }
            self::boundary('after_metadata', $item);
        }
        // This durable phase is the only graph-file commit point; no earlier UI success.
        $r = self::persist($dir, $r, 'graph_committed'); if (is_wp_error($r)) { return self::rollback_error($item,$r); } self::boundary('after_commit', $item);
        return $r;
        } catch(Throwable $error) {
            // A caught interruption must not escape with only part of the graph switched.
            return self::rollback_error($item,new WP_Error('REQUEST_INTERRUPTED'));
        }
    }
    private static function rollback_error(array $item, $error) {
        $r = self::restore($item);
        return is_wp_error($r) ? $r : $error;
    }
    public static function restore(array $item) {
        if (!self::allowed($item)) { return new WP_Error('METADATA_CERTIFICATION_REQUIRED'); }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false); if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir); if (is_wp_error($r) || !$r) { return new WP_Error('EVIDENCE_INVALID'); }
        if (isset($r['purge']) || isset($r['graph_purge']) || in_array($r['phase'], array('graph_purge_intent', 'graph_purged'), true)) { return new WP_Error('RESTORE_UNAVAILABLE'); }
        if(self::immutable_generation($r)){return self::generation_restore($item,$r,$dir);}
        if ($r['phase'] === 'graph_restored') { $v = self::verify($item, $r, true); return is_wp_error($v) ? $v : $r; }
        $r = self::persist($dir, $r, 'graph_rolling_back'); if (is_wp_error($r)) { return $r; }
        foreach ($r['graph_files'] as $relative => $file) {
            $e = $file['entry']; $path = self::path($relative);
            if (is_wp_error($path)) { return self::review($dir, $r, $path); }
            if (self::identity($path, $e['before_sha256'], $e['before_bytes'])) { continue; }
            if (!self::identity($path, $e['after_sha256'], $e['after_bytes'])) { return self::review($dir, $r, new WP_Error('METADATA_GRAPH_CHANGED')); }
            $copy = self::copy($dir . '/' . $file['original'], $dir . '/' . $file['restore'], $e['before_sha256'], $e['before_bytes']);
            if (is_wp_error($copy)) { return self::review($dir, $r, $copy); }
            if (!self::identity($path, $e['after_sha256'], $e['after_bytes'])) { return self::review($dir, $r, new WP_Error('METADATA_GRAPH_CHANGED')); }
            $move = self::replace($dir . '/' . $file['restore'], $path, $e['before_sha256'], $e['before_bytes'], $file);
            if (is_wp_error($move)) { return self::review($dir, $r, $move); }
            $r['graph_effects'][$relative] = 'restored'; $r = self::persist($dir, $r, 'graph_rolling_back'); if (is_wp_error($r)) { return $r; }
            self::boundary('after_restore_' . count(array_filter($r['graph_effects'], static function($v) { return $v === 'restored'; })), $item);
        }
        $v = self::verify($item, $r, true); if (is_wp_error($v)) { return self::review($dir, $r, $v); }
        if (isset($r['witness'])) {
            $db = WP_Seed_Pixel_Master_Adapter::reconcile($r, true); if (is_wp_error($db)) { return self::review($dir, $r, $db); }
            if (!$db['meta_before'] || !$db['witness_before'] || !$db['references_before']) { return self::review($dir, $r, new WP_Error('METADATA_CONFLICT')); }
        }
        return self::persist($dir, $r, 'graph_restored');
    }
    private static function review($dir, array $r, $error) {
        $r['graph_error'] = $error->get_error_code(); $saved = self::persist($dir, $r, 'graph_needs_review');
        return is_wp_error($saved) ? $saved : new WP_Error('RECOVERY_REQUIRED');
    }
    public static function reconcile(array $item) {
        if (!self::allowed($item)) { return new WP_Error('METADATA_CERTIFICATION_REQUIRED'); }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false); if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir); if (is_wp_error($r) || !$r) { return new WP_Error('EVIDENCE_INVALID'); }
        if (isset($r['purge']) || isset($r['graph_purge'])) { return new WP_Error('RESTORE_UNAVAILABLE'); }
        if(isset($r['generation'])){
            if(in_array($r['phase'],array('graph_rolling_back','graph_restored'),true)){return self::generation_restore($item,$r,$dir);}
            $job=WP_Seed_Pixel_Job_Store::job($item['job_id']);
            return $job?self::generation_publish($item,json_decode($job['policy'],true),$r,$dir):new WP_Error('JOB_REQUIRED');
        }
        if ($r['phase'] === 'graph_committed') { $v = self::verify($item, $r); return is_wp_error($v) ? $v : $r; }
        if ($r['phase'] === 'graph_restored') { $v = self::verify($item, $r, true); return is_wp_error($v) ? $v : $r; }
        if (in_array($r['phase'], array('graph_switching', 'graph_verifying', 'graph_rolling_back'), true)) { return self::restore($item); }
        if (in_array($r['phase'], array('graph_preparing', 'graph_prepared'), true)) { return self::restore($item); }
        return new WP_Error('RECOVERY_REQUIRED');
    }

    /** Existing Quarantine delegates bundle operations here, under its same lease. */
    public static function cleanup_unreplaced(array $item) {
        if (!self::allowed($item)) { return new WP_Error('LOCKED'); }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false);
        if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir);
        if (is_wp_error($r) || !$r) { return new WP_Error('EVIDENCE_INVALID'); }
        if (!in_array($r['phase'], array('graph_preparing', 'graph_prepared', 'graph_restored'), true)
            || array_filter($r['graph_effects'], static function($effect) { return $effect !== 'restored'; })) { return new WP_Error('RECOVERY_REQUIRED'); }
        $fresh = WP_Seed_Pixel_Master_Adapter::snapshot((int) $item['attachment_id'], false, true);
        if (is_wp_error($fresh) || $fresh !== $r['before']) { return new WP_Error('METADATA_GRAPH_CHANGED'); }
        $r = self::restore($item); if (is_wp_error($r)) { return $r; }
        $r = self::cleanup($item, $r, true); if (is_wp_error($r)) { return $r; }
        clearstatcache(true, $dir . '/journal.json');
        return array('cleanup_unreplaced' => true, 'active_delta' => 0, 'recovery_bytes' => 0,
            'audit_bytes' => filesize($dir . '/journal.json'), 'temporary_bytes' => 0);
    }

    public static function retain(array $item, array $r) {
        if (!self::allowed($item) || $r['phase'] !== 'graph_committed') { return new WP_Error('RECOVERY_REQUIRED'); }
        $v = self::verify($item, $r); if (is_wp_error($v)) { return $v; }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false);
        if (is_wp_error($dir)) { return $dir; }
        $current = self::journal($item, $dir);
        if (is_wp_error($current) || !$current || isset($current['purge']) || isset($current['graph_purge'])) { return new WP_Error('RESTORE_UNAVAILABLE'); }
        $files = array(); $allocated = 0;
        foreach ($r['graph_files'] as $relative => $file) {
            $e = $file['entry']; $path = $dir . '/' . $file['original'];
            if (!self::identity($path, $e['before_sha256'], $e['before_bytes'])) { return new WP_Error('BACKUP_FAILED'); }
            $s = lstat($path);
            $files[$relative] = array('dev' => $s['dev'], 'ino' => $s['ino'], 'sha256' => $e['before_sha256'], 'bytes' => $e['before_bytes']);
            if (($r['graph_plan']['operation'] ?? '') === 'approved_png') {
                if ($s['uid'] !== fileowner($dir)) { return new WP_Error('EVIDENCE_INVALID'); }
                $files[$relative] += array('uid' => $s['uid'], 'gid' => $s['gid'], 'mode' => $s['mode']);
            }
            if (isset($s['blocks']) && $allocated !== null) { $allocated += $s['blocks'] * 512; } else { $allocated = null; }
        }
        if (isset($r['quarantine']) && ($r['quarantine']['files'] ?? null) !== $files) { return new WP_Error('EVIDENCE_INVALID'); }
        $r['quarantine'] = array('version' => self::VERSION, 'kind' => 'metadata_graph', 'files' => $files,
            'bytes' => $r['recovery_bytes'], 'allocated_bytes' => $allocated, 'created' => $r['quarantine']['created'] ?? time());
        $r = self::cleanup($item, $r, false); if (is_wp_error($r)) { return $r; }
        return WP_Seed_Pixel_Master_Storage::save($dir, $r);
    }
    public static function cleanup(array $item, array $r, $restored) {
        if (!self::allowed($item)) { return new WP_Error('LOCKED'); }
        $v = self::verify($item, $r, $restored); if (is_wp_error($v)) { return $v; }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false);
        if (is_wp_error($dir)) { return $dir; }
        $current = self::journal($item, $dir);
        if (is_wp_error($current) || !$current || isset($current['purge']) || isset($current['graph_purge'])) { return new WP_Error('RESTORE_UNAVAILABLE'); }
        if(isset($r['generation'])){
            // Public generations are compatibility references, never private recovery purge targets.
            self::boundary('legacy_generation_retained',$item);
        }
        foreach ($r['graph_files'] as $f) {
            foreach (array('candidate', 'restore', 'original') as $kind) {
                if ($kind === 'original' && !$restored) { continue; }
                $path = $dir . '/' . $f[$kind];
                if (!file_exists($path) && !is_link($path)) { continue; }
                $e = $f['entry']; $before = $kind !== 'candidate';
                if (!self::identity($path, $before ? $e['before_sha256'] : $e['after_sha256'], $before ? $e['before_bytes'] : $e['after_bytes'])
                    || !WP_Seed_Pixel_Authority::valid_all() || !unlink($path)) { return new WP_Error('EVIDENCE_INVALID'); }
            }
        }
        if (!WP_Seed_Pixel_Master_Storage::sync_directory($dir)) { return new WP_Error('BACKUP_FAILED'); }
        if (($r['graph_plan']['operation'] ?? '') === 'approved_png') {
            $cleaned = self::cleanup_plan(array('manifest' => $r['graph_plan']));
            if (is_wp_error($cleaned)) { return $cleaned; }
        }
        $r['graph_cleanup'] = $restored ? 'restored' : 'committed';
        return WP_Seed_Pixel_Master_Storage::save($dir, $r);
    }

    private static function purge_identity($path, array $anchor, $owner) {
        if (!isset($anchor['uid'], $anchor['gid'], $anchor['mode'], $anchor['dev'], $anchor['ino'], $anchor['sha256'], $anchor['bytes'])
            || $anchor['uid'] !== $owner || !self::identity($path, $anchor['sha256'], $anchor['bytes'])) { return false; }
        $s = lstat($path);
        return $s['dev'] === $anchor['dev'] && $s['ino'] === $anchor['ino'] && $s['uid'] === $anchor['uid']
            && $s['gid'] === $anchor['gid'] && $s['mode'] === $anchor['mode'];
    }

    /** Irreversible, resumable graph deletion under the existing quarantine authorization. */
    private static function public_signature(array $r) {
        return WP_Seed_Pixel_Approved_PNG_Authorization::signature(array('graph'=>$r['graph_signature'],
            'after'=>$r['after'],'authorization'=>$r['graph_plan']['authorization']??null));
    }
    private static function public_verified(array $r) {
        return ($r['public_verification']['signature']??'')===self::public_signature($r)
            && is_int($r['public_verification']['actor']??null) && $r['public_verification']['actor']>0
            && is_int($r['public_verification']['at']??null);
    }
    /** An explicit selected-media action; no purge is performed here. */
    public static function verify_public(array $item) {
        if(!self::allowed($item)){return new WP_Error('PERMISSION_DENIED');}
        $dir=WP_Seed_Pixel_Master_Storage::directory($item,false); if(is_wp_error($dir)){return $dir;}
        $r=self::journal($item,$dir); if(is_wp_error($r) || !$r || ($r['graph_plan']['operation']??'')!=='approved_png'
            || $r['phase']!=='graph_committed'){return new WP_Error('INVALID_STATE');}
        $v=self::verify($item,$r); if(is_wp_error($v)){return $v;}
        $base=untrailingslashit(wp_upload_dir(null,false)['baseurl']); $home=home_url();
        if(wp_parse_url($base,PHP_URL_SCHEME)!==wp_parse_url($home,PHP_URL_SCHEME)
            || wp_parse_url($base,PHP_URL_HOST)!==wp_parse_url($home,PHP_URL_HOST)){return new WP_Error('APPROVED_PNG_PUBLIC_VERIFY_FAILED');}
        foreach($r['graph_plan']['files'] as $relative=>$e){
            $relative=$r['generation']['files'][$relative]??$relative;
            $item=WP_Seed_Pixel_Job_Store::renew($item,$item['lease']); if(is_wp_error($item)){return $item;}
            if(!self::allowed($item) || !WP_Seed_Pixel_Authority::valid_all()){return new WP_Error('LOCKED');}
            $response=wp_remote_get($base.'/'.implode('/',array_map('rawurlencode',explode('/',$relative))),
                array('timeout'=>10,'redirection'=>0,'limit_response_size'=>$e['after_bytes']+1,'headers'=>array('Cache-Control'=>'no-cache')));
            if(is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200
                || hash('sha256',wp_remote_retrieve_body($response))!==$e['after_sha256']){return new WP_Error('APPROVED_PNG_PUBLIC_VERIFY_FAILED');}
        }
        $v=self::verify($item,$r); if(is_wp_error($v)){return $v;}
        $refs=self::approval_references($r['graph_plan']['authorization']??array('mode'=>'local'),$r['before']);
        if(is_wp_error($refs)){return $refs;}
        $r['public_verification']=array('signature'=>self::public_signature($r),'actor'=>get_current_user_id(),'at'=>time(),'files'=>count($r['graph_plan']['files']));
        return self::persist($dir,$r,'graph_committed');
    }
    public static function purge_approved(array $item, array $approval) {
        if (!self::allowed($item)) { return new WP_Error('PERMISSION_DENIED'); }
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false); if (is_wp_error($dir)) { return $dir; }
        $r = self::journal($item, $dir); if (is_wp_error($r) || !$r) { return new WP_Error('EVIDENCE_INVALID'); }
        if (($r['graph_plan']['operation'] ?? '') !== 'approved_png') { return new WP_Error('PERMISSION_DENIED'); }
        if (($r['graph_plan']['authorization']['mode'] ?? '') === 'production' && !self::public_verified($r)) { return new WP_Error('APPROVED_PNG_PUBLIC_VERIFY_REQUIRED'); }
        $generation = hash('sha256', wp_json_encode($r['quarantine'] ?? null) . $r['policy_hash']);
        if (($approval['version'] ?? '') !== WP_Seed_Pixel_Quarantine::AUTHORIZATION
            || ($approval['generation'] ?? '') !== $generation || ($approval['irreversible'] ?? false) !== true) { return new WP_Error('PERMISSION_DENIED'); }
        $v = self::verify($item, $r); if (is_wp_error($v)) { return $v; }
        if (!isset($r['purge'])) {
            $view = self::inspect($item, $r);
            if (is_wp_error($view) || !$view['purge_available'] || $r['phase'] !== 'graph_committed') { return new WP_Error('EVIDENCE_INVALID'); }
            $r['purge'] = array('authorization' => WP_Seed_Pixel_Quarantine::AUTHORIZATION, 'generation' => $generation,
                'actor' => get_current_user_id(), 'at' => time(), 'files' => $r['quarantine']['files'], 'effects' => array());
            foreach ($r['graph_files'] as $relative => $file) {
                if (!self::purge_identity($dir . '/' . $file['original'], $r['purge']['files'][$relative], fileowner($dir))) { return new WP_Error('EVIDENCE_INVALID'); }
            }
            $r = self::persist($dir, $r, 'graph_purge_intent'); if (is_wp_error($r)) { return $r; }
        }
        if (!in_array($r['phase'], array('graph_purge_intent', 'graph_purged'), true)
            || $r['purge']['authorization'] !== WP_Seed_Pixel_Quarantine::AUTHORIZATION || $r['purge']['generation'] !== $generation
            || $r['purge']['files'] !== $r['quarantine']['files']) { return new WP_Error('EVIDENCE_INVALID'); }
        self::boundary('purge_intent', $item);
        foreach ($r['graph_files'] as $relative => $file) {
            $path = $dir . '/' . $file['original']; $anchor = $r['purge']['files'][$relative] ?? null;
            if (!$anchor || $anchor['sha256'] !== $file['entry']['before_sha256'] || $anchor['bytes'] !== $file['entry']['before_bytes']) { return new WP_Error('EVIDENCE_INVALID'); }
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) {
                if (!in_array($r['purge']['effects'][$relative] ?? '', array('intent', 'deleted'), true)) { return new WP_Error('EVIDENCE_INVALID'); }
            } else {
                if ($r['phase'] === 'graph_purged' || ($r['purge']['effects'][$relative] ?? '') === 'deleted'
                    || !self::purge_identity($path, $anchor, fileowner($dir))) { return new WP_Error('EVIDENCE_INVALID'); }
                $r['purge']['effects'][$relative] = 'intent';
                $r = self::persist($dir, $r, 'graph_purge_intent'); if (is_wp_error($r)) { return $r; }
                self::boundary('purge_before_unlink', $item);
                $v = self::verify($item, $r); if (is_wp_error($v)) { return $v; }
                if (!self::allowed($item) || !WP_Seed_Pixel_Authority::valid_all()
                    || !self::purge_identity($path, $anchor, fileowner($dir)) || !unlink($path)
                    || !WP_Seed_Pixel_Master_Storage::sync_directory($dir)) { return new WP_Error('PURGE_FAILED'); }
                self::boundary('purge_after_unlink', $item);
            }
            if (($r['purge']['effects'][$relative] ?? '') !== 'deleted') {
                $r['purge']['effects'][$relative] = 'deleted';
                $r = self::persist($dir, $r, 'graph_purge_intent'); if (is_wp_error($r)) { return $r; }
            }
        }
        $v = self::verify($item, $r); if (is_wp_error($v)) { return $v; }
        $r = self::persist($dir, $r, 'graph_purged'); if (!is_wp_error($r)) { self::boundary('purge_complete', $item); }
        return $r;
    }
    public static function inspect(array $item, array $r) {
        $dir = WP_Seed_Pixel_Master_Storage::directory($item, false); if (is_wp_error($dir)) { return $dir; }
        $original = $r['phase'] === 'graph_restored';
        $v = self::verify($item, $r, $original); $healthy = !is_wp_error($v);
        $q = $r['quarantine'] ?? null; $owned = $q && ($q['version'] ?? '') === self::VERSION;
        $approved = ($r['graph_plan']['operation'] ?? '') === 'approved_png';
        $purged = $approved && $r['phase'] === 'graph_purged' && isset($r['purge'])
            && ($r['purge']['authorization'] ?? '') === WP_Seed_Pixel_Quarantine::AUTHORIZATION;
        $resumable = $approved && $healthy && $r['phase'] === 'graph_purge_intent'
            && ($r['purge']['authorization'] ?? '') === WP_Seed_Pixel_Quarantine::AUTHORIZATION
            && ($r['purge']['files'] ?? null) === ($q['files'] ?? null)
            && ($r['purge']['generation'] ?? '') === hash('sha256', wp_json_encode($q) . $r['policy_hash']);
        $bytes = 0; $temporary = 0; $allocated = 0;
        foreach ($r['graph_files'] as $relative => $file) {
            $path = $dir . '/' . $file['original']; $e = $file['entry'];
            if (file_exists($path) || is_link($path)) {
                if (!self::identity($path, $e['before_sha256'], $e['before_bytes'])) { return new WP_Error('EVIDENCE_INVALID'); }
                $s = lstat($path); $anchor = $q['files'][$relative] ?? null;
                $owned = $owned && $anchor && $anchor['dev'] === $s['dev'] && $anchor['ino'] === $s['ino']
                    && $anchor['sha256'] === $e['before_sha256'] && $anchor['bytes'] === $s['size'];
                if ($approved) { $owned = $owned && $anchor && self::purge_identity($path, $anchor, fileowner($dir)); }
                if ($resumable && (!$anchor || !self::purge_identity($path, $anchor, fileowner($dir))
                    || ($r['purge']['effects'][$relative] ?? '') === 'deleted')) { $resumable = false; }
                $purged = false;
                $bytes += $s['size'];
                if (isset($s['blocks']) && $allocated !== null) { $allocated += $s['blocks'] * 512; } else { $allocated = null; }
            } else {
                $owned = false;
                if ($resumable && !in_array($r['purge']['effects'][$relative] ?? '', array('intent', 'deleted'), true)) { $resumable = false; }
            }
            foreach (array('candidate', 'restore') as $kind) {
                if (is_file($dir . '/' . $file[$kind])) { $temporary += filesize($dir . '/' . $file[$kind]); }
            }
        }
        $available = $healthy && $owned && $r['phase'] === 'graph_committed';
        $production = ($r['graph_plan']['authorization']['mode'] ?? '') === 'production';
        $public_ok = !$production || self::public_verified($r);
        $purged = $purged && $healthy && $bytes === 0;
        $audit = filesize($dir . '/journal.json');
        $delta = $original ? 0 : array_sum(array_column($r['graph_plan']['files'], 'removed_bytes'));
        if(isset($r['generation'])){$p=wp_upload_dir(null,false)['basedir'].'/'.$r['generation']['relative'];$delta=is_dir($p)?-$r['candidate_bytes']:0;}
        return array('kind' => 'metadata_graph', 'state' => $purged ? 'purged' : ($original && $healthy ? 'restored' : ($available ? 'retained' : 'needs_review')),
            'rollback_available' => (bool) $available, 'purge_available' => $approved && $public_ok && ((bool) $available || $resumable),
            'public_verification_required' => $production && $available && !$public_ok, 'public_verified' => $production && $public_ok,
            'purge_resumable' => (bool) $resumable, 'source_bytes' => $r['recovery_bytes'],
            'quarantine_bytes' => $bytes, 'potential_purge_bytes' => $approved && $available ? $bytes : 0,
            'removed_bytes' => $purged ? $r['recovery_bytes'] : 0, 'active_delta' => $healthy ? $delta : null,
            'audit_bytes' => $audit, 'temporary_bytes' => $temporary, 'net_reclaimed_bytes' => $healthy ? $delta - $bytes - $audit - $temporary : null,
            'allocated_bytes' => $allocated, 'quota_bytes' => null, 'generation' => hash('sha256', wp_json_encode($q) . $r['policy_hash']), 'created' => $q['created'] ?? null);
    }
}
