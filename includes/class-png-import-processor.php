<?php
defined('ABSPATH') || exit;

/** Local candidate orchestration only: no attachments, jobs, settings or public writes. */
final class WP_Seed_Pixel_PNG_Import_Processor {
    const MAX_TRIALS = 150;

    public static function prepare($source, $dir, array $policy) {
        $manual=$policy['manual_id']??0;
        $progressive=($policy['progressive']??false)===true && $manual>0;
        if ($manual ? !WP_Seed_Pixel_PNG_Import::manual_processor_allowed($manual) : !WP_Seed_Pixel_PNG_Import::available()) {
            return new WP_Error('LOCAL_BACKEND_UNAVAILABLE');
        }
        $palette=$policy['palette']??null;
        if (($policy['png_only'] ?? null) !== true
            || ($progressive?(!is_int($palette)||$palette<16||$palette>256):!in_array($palette,array(64,128,192,256),true))
            || !is_int($policy['target_bytes']??null) || $policy['target_bytes']<0 || $policy['target_bytes']>16777216 || !is_bool($policy['resize_allowed'] ?? null)
            || ($policy['alpha_loss_approved'] ?? null) !== true || !is_array($policy['backend'] ?? null)) {
            return new WP_Error('POLICY_INVALID');
        }
        $colors=$policy['palette'];$target=$policy['target_bytes']?:16777216;
        $protect_weak_alpha=($policy['protect_weak_alpha']??false)===true;
        if($protect_weak_alpha&&(!$progressive||empty($policy['derivative'])||$colors>240||isset($policy['checkpoint']))){return new WP_Error('POLICY_INVALID');}
        $max_width = $policy['max_width'] ?? 0;
        $resize_allowed = $policy['resize_allowed'];
        $dithers = $policy['dithers'] ?? array(0.0, 0.15, 0.5);
        if (!is_array($dithers) || !array_is_list($dithers) || count($dithers) < 1 || count($dithers) > 3) {
            return new WP_Error('POLICY_INVALID');
        }
        foreach ($dithers as &$dither) {
            if ((!is_int($dither) && !is_float($dither)) || !in_array((float) $dither, array(0.0, 0.15, 0.5), true)) {
                return new WP_Error('POLICY_INVALID');
            }
            $dither = (float) $dither;
        }
        unset($dither);
        if (count(array_unique($dithers, SORT_REGULAR)) !== count($dithers)) { return new WP_Error('POLICY_INVALID'); }
        $floor = $policy['min_psnr'] ?? null;
        if (!is_int($max_width) || $max_width < 0 || ($floor !== null
            && ((!is_int($floor) && !is_float($floor)) || !is_finite((float) $floor) || $floor < 0))) {
            return new WP_Error('POLICY_INVALID');
        }
        if (!is_string($source) || !is_file($source) || is_link($source) || !is_readable($source)) {
            return new WP_Error('SOURCE_MISSING');
        }
        $sha = hash_file('sha256', $source);
        if (!is_string($policy['metadata_approval'] ?? null) || !hash_equals($sha, $policy['metadata_approval'])) {
            return new WP_Error('PNG_CONSENT_REQUIRED');
        }
        if (!is_string($dir) || !is_dir($dir) || is_link($dir) || !is_writable($dir)) {
            return new WP_Error('OUTPUT_DIRECTORY_INVALID');
        }
        $info = WP_Seed_Pixel_PNG_Processor::inspect($source, !isset($policy['checkpoint']), true);
        if (is_wp_error($info)) { return $info; }
        $priority=$progressive?$policy['priority']:'legacy';
        if ($progressive && !in_array($priority,array('balanced','aggressive','strict','weight','fidelity'),true)) {
            return new WP_Error('POLICY_INVALID');
        }
        $w = $info['header']['width']; $h = $info['header']['height']; $edge = max($w, $h);
        if ((!$resize_allowed || $priority==='strict') && $max_width > 0 && $w > $max_width) {
            return new WP_Error('DIMENSION_CONFLICT', 'Fixed geometry conflicts with max_width.');
        }
        $initial_edge = $max_width > 0 && $max_width < $w ? max(1, (int) floor($edge * $max_width / $w)) : $edge;
        if ($edge > 8192) { return new WP_Error('NEEDS_REVIEW', 'Long edge exceeds local search budget.'); }
        if (!class_exists('Imagick')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        $checkpoint = null;
        $workspace = realpath($dir) . DIRECTORY_SEPARATOR . (isset($policy['checkpoint'])?'png-checkpoint':'png64-' . bin2hex(random_bytes(8)));
        if (!is_dir($workspace) && !mkdir($workspace, 0700)) { return new WP_Error('WRITE_FAILED'); }
        if(isset($policy['checkpoint'])){
            $binding=array('source_sha256'=>$sha,'policy'=>$policy,'attachment_id'=>$policy['checkpoint']['attachment_id']);
            $checkpoint=WP_Seed_Pixel_PNG_Checkpoint::open($workspace,$binding);if(is_wp_error($checkpoint)){return $checkpoint;}
        }
        $trials = $references = array(); $best = null; $within_target = false;
        try {
            $palette_entries = 0; $core_only = true;
            foreach ($info['chunks'] as $chunk) {
                if ($chunk[0] === 'PLTE') { $palette_entries = intdiv(strlen($chunk[1]) - 12, 3); }
                if (!in_array($chunk[0], array('IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'), true)) { $core_only = false; }
            }
            $baseline=null;
            if($progressive&&$initial_edge===$edge){
                $trial=function()use($source,$checkpoint,$workspace,$target){
                    $path=$checkpoint?$checkpoint->path('lossless'):$workspace.'/lossless.png';
                    $r=WP_Seed_Pixel_PNG_Processor::create($source,$path,array('intent'=>array('dimensions'=>'keep','metadata'=>'preserve_required'),
                        'refilter'=>true,'target_bytes'=>$target));
                    if(is_wp_error($r)){
                        if(in_array($r->get_error_code(),array('NO_BENEFIT','NEEDS_REVIEW'),true)){return array('value'=>array('decision'=>$r->get_error_code()),'files'=>array());}
                        return $r;
                    }
                    return array('value'=>$r+array('path'=>$path,'decision'=>'lossless_target','palette_entries'=>0),'files'=>array($path));
                };
                $baseline=$checkpoint?$checkpoint->run('lossless-trial',$trial):self::require_result($trial())['value'];
                if(isset($baseline['bytes']) && ($priority==='strict' || ($priority!=='aggressive' && $baseline['bytes']<=$target))) {
                    return self::lossless_result($baseline,$target);
                }
                if ($priority==='strict' || ($priority==='balanced' && $info['bytes']<=$target && $initial_edge===$edge)) {
                    return self::lossless_result(array('path'=>$source,'bytes'=>$info['bytes'],'sha256'=>$sha,
                        'width'=>$w,'height'=>$h,'palette_entries'=>$palette_entries,'decision'=>'original_retained'),$target);
                }
            }
            foreach ($info['chunks'] as $chunk) {
                if (in_array($chunk[0], array('iCCP', 'gAMA', 'cHRM', 'eXIf'), true)) {
                    if ($priority==='aggressive'&&isset($baseline['bytes'])&&$baseline['bytes']<=$target) {
                        return self::lossless_result($baseline,$target);
                    }
                    return new WP_Error('ICC_UNSAFE');
                }
            }
            if ($priority!=='aggressive' && $info['header']['color'] === 3 && $palette_entries === $colors && $info['bytes'] <= $target
                && $core_only && ($max_width === 0 || $w <= $max_width)) {
                $path = $checkpoint?$checkpoint->path('already-optimized'):$workspace.'/already-optimized.png';
                $bytes = file_get_contents($source);
                if (!is_string($bytes) || !hash_equals($sha, hash('sha256', $bytes))) { throw new RuntimeException('SOURCE_CHANGED'); }
                $handle = @fopen($path, 'xb');
                if (!$handle) { throw new RuntimeException('WRITE_FAILED'); }
                try { $written = fwrite($handle, $bytes) === strlen($bytes) && fflush($handle); }
                finally { fclose($handle); }
                if (!$written || !hash_equals($sha, hash_file('sha256', $path))
                    || !hash_equals($sha, hash_file('sha256', $source))) { throw new RuntimeException('COPY_VALIDATION_FAILED'); }
                $check = WP_Seed_Pixel_PNG_Processor::inspect($path, true, true); self::require_result($check);
                $fidelity = WP_Seed_Pixel_PNG_Processor::fidelity($source, $path); self::require_result($fidelity);
                if ($fidelity['alpha_changed_pixels'] !== 0 || $fidelity['maximum_error'] != 0) { throw new RuntimeException('COPY_FIDELITY_FAILED'); }
                $opaque = true; $image = new Imagick($path);
                try {
                    for ($y = 0; $y < $h && $opaque; $y++) {
                        foreach ($image->exportImagePixels(0, $y, $w, 1, 'A', Imagick::PIXEL_CHAR) as $a) {
                            if ($a !== 255) { $opaque = false; break; }
                        }
                    }
                } finally { $image->clear(); }
                if (!hash_equals($sha, hash_file('sha256', $source)) || !hash_equals($sha, hash_file('sha256', $path))) {
                    throw new RuntimeException('SOURCE_CHANGED');
                }
                $quality = array('method'=>'byte-identical private copy; decoded fidelity checked', 'mse'=>0.0, 'psnr'=>null,
                    'alpha0_mask_exact'=>true, 'near_opaque_preserved'=>true, 'opaque'=>$opaque,
                    'alpha_class_corrections'=>0, 'alpha_loss_approved'=>true, 'lossless'=>true);
                $selected = array('path'=>$path, 'sha256'=>$sha, 'bytes'=>strlen($bytes), 'width'=>$w, 'height'=>$h,
                    'palette_entries'=>$colors, 'reference'=>$source, 'quality'=>$quality, 'decision'=>'already_optimized');
                return array('selected'=>$selected, 'decision'=>'already_optimized', 'trials'=>array($selected),
                    'reference'=>array('path'=>$source, 'source_sha256'=>$sha, 'width'=>$w, 'height'=>$h),
                    'quality'=>$quality, 'workspace'=>$workspace,
                    'search'=>array('bounded'=>true, 'resize_allowed'=>$resize_allowed, 'dithers'=>array(),
                        'global_maximum_proven'=>true, 'method'=>'already optimized; no quantization or resize'),
                    'human_pass_required'=>true);
            }
            // This also enforces metadata consent through the established processor.
            if($checkpoint){
                $clean=$checkpoint->run('analysis',function()use($checkpoint,$source,$sha){$path=$checkpoint->path('reference');$r=WP_Seed_Pixel_PNG_Processor::adaptive_candidate($source,$path,0,0,$sha);self::require_result($r);return array('value'=>array('path'=>$path),'files'=>array($path));});$base=$clean['path'];
            }else{$base=$workspace.'/reference.png';$clean=WP_Seed_Pixel_PNG_Processor::adaptive_candidate($source,$base,0,0,$sha);self::require_result($clean);}
            $run = function ($size, $dither, $trial_colors=null) use ($checkpoint,$workspace, $base, $w, $h, $edge, $source, $sha, $policy, $colors, $progressive, $manual, $protect_weak_alpha, &$trials, &$references) {
                $colors=$trial_colors??$colors;
                $key = $size . '-' . (int) round($dither * 100) . ($progressive?'-'.$colors:'');
                if (isset($trials[$key])) { return $trials[$key]; }
                if (count($trials) >= self::MAX_TRIALS) { throw new RuntimeException('SEARCH_BUDGET_EXCEEDED'); }
                if (!hash_equals($sha, hash_file('sha256', $source))) { throw new RuntimeException('SOURCE_CHANGED'); }
                $tw = max(1, (int) round($w * $size / $edge));
                $th = max(1, (int) round($h * $size / $edge));
                if($checkpoint){
                    $resized=$checkpoint->run('resize-'.$size,function()use($checkpoint,$size,$edge,$base,$tw,$th){
                        if($size===$edge){return array('value'=>array('path'=>$base),'files'=>array($base));}
                        $ref=$checkpoint->path('reference-'.$size);$im=new Imagick($base);
                        try{if(!$im->resizeImage($tw,$th,Imagick::FILTER_LANCZOS,1)){throw new RuntimeException('RESIZE_FAILED');}$im->setImageDepth(8);$im->setImageFormat('png');$im->setOption('png:color-type','6');$im->setOption('png:exclude-chunks','all');if(!$im->writeImage($ref)){throw new RuntimeException('WRITE_FAILED');}}finally{$im->clear();}
                        $info=WP_Seed_Pixel_PNG_Processor::inspect($base,false,true);self::require_result($info);$carry='';foreach($info['chunks'] as $c){if(in_array($c[0],array('sRGB','pHYs'),true)){$carry.=$c[1];}}
                        if($carry!==''){$blob=file_get_contents($ref);$blob=substr($blob,0,33).$carry.substr($blob,33);if(file_put_contents($ref,$blob,LOCK_EX)!==strlen($blob)){throw new RuntimeException('WRITE_FAILED');}}
                        return array('value'=>array('path'=>$ref),'files'=>array($ref));
                    });$ref=$resized['path'];
                    $quant=$checkpoint->run('quantize-'.$key,function()use($checkpoint,$ref,$colors,$dither,$policy,$manual,$progressive){$path=$checkpoint->path('raw');$r=WP_Seed_Pixel_PNG_Processor::perceptual_candidate($ref,$path,$colors,$dither,hash_file('sha256',$ref),$policy['backend'],$manual);if($progressive&&is_wp_error($r)&&$r->get_error_code()==='ALPHA_PALETTE_LIMIT'){return array('value'=>array('error'=>'ALPHA_PALETTE_LIMIT'),'files'=>array());}self::require_result($r);return array('value'=>array('path'=>$path,'native'=>$r),'files'=>array($path));});
                    if(isset($quant['error'])){return $trials[$key]=$quant;}
                    $finished=$checkpoint->run('compress-'.$key,function()use($checkpoint,$quant,$ref,$colors,$progressive){$path=$checkpoint->path('final');if(!copy($quant['path'],$path)){throw new RuntimeException('WRITE_FAILED');}try{$quality=self::finish($path,$ref,$colors,$progressive);}catch(RuntimeException $e){if(!$progressive||!self::alpha_error($e->getMessage())){throw $e;}return array('value'=>array('error'=>$e->getMessage()),'files'=>array($path));}return array('value'=>array('path'=>$path,'quality'=>$quality),'files'=>array($path));});
                    if(isset($finished['error'])){return $trials[$key]=$finished;}
                    $valid=$checkpoint->run('verify-'.$key,function()use($finished,$tw,$th,$colors,$dither,$ref,$quant){$path=$finished['path'];$p=WP_Seed_Pixel_PNG_Processor::inspect($path,true,true);self::require_result($p);if($p['header']['color']!==3||$p['header']['width']!==$tw||$p['header']['height']!==$th){throw new RuntimeException('CANDIDATE_INVALID');}$v=array('path'=>$path,'sha256'=>hash_file('sha256',$path),'bytes'=>filesize($path),'width'=>$tw,'height'=>$th,'palette_entries'=>$colors,'dither'=>$dither,'reference'=>$ref,'quality'=>$finished['quality'],'native'=>$quant['native']);return array('value'=>$v,'files'=>array($path));});
                    return $trials[$key]=$valid;
                }
                if (!isset($references[$size])) {
                    $ref = $base;
                    if ($size !== $edge) {
                        $ref = $workspace . '/reference-' . $size . '.png';
                        $im = new Imagick($base);
                        try {
                            if (!$im->resizeImage($tw, $th, Imagick::FILTER_LANCZOS, 1)) { throw new RuntimeException('RESIZE_FAILED'); }
                            $im->setImageDepth(8); $im->setImageFormat('png');
                            $im->setOption('png:color-type', '6');
                            $im->setOption('png:exclude-chunks', 'all');
                            if (!$im->writeImage($ref)) { throw new RuntimeException('WRITE_FAILED'); }
                        } finally { $im->clear(); }
                        $base_info = WP_Seed_Pixel_PNG_Processor::inspect($base, false, true);
                        self::require_result($base_info);
                        $carry = '';
                        foreach ($base_info['chunks'] as $c) {
                            if (in_array($c[0], array('sRGB', 'pHYs'), true)) { $carry .= $c[1]; }
                        }
                        if ($carry !== '') {
                            $blob = file_get_contents($ref);
                            $blob = substr($blob, 0, 33) . $carry . substr($blob, 33);
                            if (file_put_contents($ref, $blob, LOCK_EX) !== strlen($blob)) { throw new RuntimeException('WRITE_FAILED'); }
                        }
                    }
                    $references[$size] = $ref;
                }
                $ref = $references[$size]; $path = $workspace . '/q64-' . $key . '.png';
                $native = WP_Seed_Pixel_PNG_Processor::perceptual_candidate($ref, $path, $colors, $dither, hash_file('sha256', $ref), $policy['backend'],$manual);
                if($progressive&&is_wp_error($native)&&$native->get_error_code()==='ALPHA_PALETTE_LIMIT'){return $trials[$key]=array('error'=>'ALPHA_PALETTE_LIMIT');}
                self::require_result($native);
                try{$quality=self::finish($path,$ref,$colors,$progressive,$protect_weak_alpha);}catch(RuntimeException $e){
                    if(!$progressive||!self::alpha_error($e->getMessage())){throw $e;}return $trials[$key]=array('error'=>$e->getMessage());
                }
                $valid = WP_Seed_Pixel_PNG_Processor::inspect($path, true, true);
                self::require_result($valid);
                if ($valid['header']['color'] !== 3 || $valid['header']['width'] !== $tw || $valid['header']['height'] !== $th) {
                    throw new RuntimeException('CANDIDATE_INVALID');
                }
                clearstatcache(true, $path);
                return $trials[$key] = array('path'=>$path, 'sha256'=>hash_file('sha256', $path), 'bytes'=>filesize($path),
                    'width'=>$tw, 'height'=>$th, 'palette_entries'=>$colors+($protect_weak_alpha?16:0), 'dither'=>$dither, 'reference'=>$ref,
                    'quality'=>$quality, 'native'=>$native);
            };
            if($progressive){
                $best=self::select_progressive($run,$initial_edge,$edge,$resize_allowed,$colors,$target,$floor,$policy,$trials);
                if ($priority==='aggressive' && isset($baseline['bytes']) && $baseline['bytes']<=$target
                    && (is_wp_error($best)||$baseline['bytes']<=$best['bytes'])) { return self::lossless_result($baseline,$target); }
                if(is_wp_error($best)){return $best;}
                return array('selected'=>$best,'trials'=>array_values($trials),'lossless_bytes'=>$baseline['bytes']??null,
                    'quality'=>$best['quality'],'human_pass_required'=>true);
            }
            foreach ($dithers as $dither) {
                $trial = $run($initial_edge, $dither);
                $passing = null;
                if ($trial['bytes'] <= $target) { $passing = $trial; }
                else {
                    if (!$resize_allowed) { continue; }
                    $lo = max(1, (int) round($initial_edge * 0.45)); $hi = $initial_edge;
                    $small = $run($lo, $dither);
                    while ($small['bytes'] > $target && $lo > 1) {
                        $lo = max(1, intdiv($lo, 2)); $small = $run($lo, $dither);
                    }
                    if ($small['bytes'] > $target) { throw new RuntimeException('TARGET_UNREACHABLE'); }
                    $passing = $small;
                    while ($hi - $lo > 1) {
                        $mid = intdiv($lo + $hi, 2); $trial = $run($mid, $dither);
                        if ($trial['bytes'] <= $target) { $lo = $mid; $passing = $trial; } else { $hi = $mid; }
                    }
                    // Compressed size is not monotonic. Check the local boundary explicitly.
                    for ($n = max(1, $lo - 2); $n <= min($initial_edge, $hi + 3); $n++) {
                        $trial = $run($n, $dither);
                        if ($trial['bytes'] <= $target && $trial['width'] * $trial['height'] >= $passing['width'] * $passing['height']) { $passing = $trial; }
                    }
                }
                $area = $passing['width'] * $passing['height'];
                $within_target = true;
                if ($floor !== null && $passing['quality']['psnr'] !== null && $passing['quality']['psnr'] < $floor) { continue; }
                if ($best === null || $area > $best['width'] * $best['height']
                    || ($area === $best['width'] * $best['height'] && $passing['quality']['mse'] < $best['quality']['mse'])) { $best = $passing; }
            }
            if (!$best && !$within_target) {
                return new WP_Error('TARGET_UNREACHABLE', 'No requested profile fits at fixed geometry.', array('workspace'=>$workspace, 'trials'=>array_values($trials)));
            }
            if (!$best) { throw new RuntimeException('QUALITY_FLOOR_NOT_MET'); }
            if ($best['bytes'] > $target || ($max_width > 0 && $best['width'] > $max_width)
                || (!$resize_allowed && ($best['width'] !== $w || $best['height'] !== $h))
                || !hash_equals($sha, hash_file('sha256', $source))) {
                throw new RuntimeException('FINAL_VALIDATION_FAILED');
            }
            return array('selected'=>$best, 'trials'=>array_values($trials), 'reference'=>array('path'=>$base, 'source_sha256'=>$sha,
                'width'=>$w, 'height'=>$h), 'quality'=>$best['quality'], 'workspace'=>$workspace,
                'search'=>array('bounded'=>true, 'resize_allowed'=>$resize_allowed, 'dithers'=>$dithers,
                    'global_maximum_proven'=>!$resize_allowed,
                    'method'=>$resize_allowed ? 'binary plus boundary neighbourhood; largest measured area then dual-background MSE' : 'fixed original geometry; requested profiles only'),
                'human_pass_required'=>true);
        } catch (Throwable $e) {
            // Keep private local evidence on failure; never remove source or caller-owned files.
            if($e->getMessage()==='CHECKPOINT_PENDING'){return new WP_Error('CHECKPOINT_PENDING','Private calculation checkpoint saved',array('workspace'=>$workspace));}
            return new WP_Error('PNG_IMPORT_PREPARATION_FAILED', $e->getMessage(), array('workspace'=>$workspace));
        } finally {if($checkpoint instanceof WP_Seed_Pixel_PNG_Checkpoint){$checkpoint->close();}}
    }

    private static function require_result($result) {
        if (is_wp_error($result)) { throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message()); }
        return $result;
    }
    private static function alpha_error($code){
        return in_array($code,array('PALETTE_HAS_NO_REQUIRED_ALPHA_CLASS','ALPHA_VALIDATION_FAILED','OPAQUE_ALPHA_CHANGED'),true);
    }
    private static function lossless_result(array $selected,$target) {
        return array('selected'=>$selected,'trials'=>array(),'lossless_bytes'=>$selected['bytes'],
            'target_exceeded'=>$selected['bytes']>$target,'human_pass_required'=>true);
    }
    private static function select_progressive(callable $run,$initial,$edge,$resize,$colors,$target,$floor,array $policy,array &$trials){
        $fidelity=$policy['priority']==='fidelity';$derivative=$policy['derivative'];
        $balanced=$policy['priority']==='balanced';$aggressive=$policy['priority']==='aggressive';
        $palettes=array_values(array_unique(array($colors,max(16,(int)floor($colors*.75)),max(16,intdiv($colors,2)))));
        if($derivative&&!$balanced){$palettes=array($colors,max(16,intdiv($colors,2)));}
        $sizes=array($initial);
        if($resize){foreach(array(.90,.80,.70,.60,.50) as $ratio){$sizes[]=(int)ceil($initial*$ratio);}}
        $best=null;$score=null;$weight_fit=false;$alpha_fit=false;
        foreach(array_unique($sizes) as $size){
            foreach($palettes as $n){
                foreach((($fidelity||$balanced)&&!$derivative)?array(0.0,0.15):array(0.0) as $dither){
                    $r=$run($size,$dither,$n);
                    if(isset($r['error'])){continue;}
                    if($r['bytes']>$target){continue;}
                    $weight_fit=true;$q=$r['quality'];$psnr=$q['psnr']??100;
                    $alpha_limit=array('mask'=>255,'bounded'=>64,'exact'=>0)[$policy['alpha_mode']];
                    if($q['alpha_max_8bit']>$alpha_limit){continue;}
                    $alpha_fit=true;
                    if($floor!==null&&$psnr<$floor){continue;}
                    // A smaller reference must not win on PSNR alone.
                    $rank=$aggressive?array(-$r['bytes'],$size,$psnr)
                        :($fidelity?array($psnr-20*log10($edge/$size),$size,-$r['bytes'])
                            :array($size,$psnr,-$r['bytes']));
                    if($score===null||$rank>$score){$score=$rank;$best=$r;}
                }
                if($derivative&&$best&&!$balanced&&!$aggressive){break;}
            }
            if($best&&!$aggressive&&(!$fidelity||$derivative)){break;}
        }
        if($best){return $best;}
        if(!$alpha_fit&&($weight_fit||($trials&&!array_filter($trials,static fn($r)=>isset($r['bytes']))))){return new WP_Error('ALPHA_FIDELITY_REQUIRED');}
        return new WP_Error($alpha_fit?'QUALITY_REJECTED':'TARGET_UNREACHABLE');
    }

    private static function chunk($type, $data) {
        return pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
    }

    /** Map only to existing palette entries; never invent opaque edge colours. */
    private static function finish($path, $reference, $colors=64, $progressive=false, $protect_weak_alpha=false) {
        $png = WP_Seed_Pixel_PNG_Processor::inspect($path, true, true); self::require_result($png);
        $plte = $trns = ''; $carry = '';
        foreach ($png['chunks'] as $c) {
            if ($c[0] === 'PLTE') { $plte = substr($c[1], 8, -4); }
            if ($c[0] === 'tRNS') { $trns = substr($c[1], 8, -4); }
            if (in_array($c[0], array('sRGB', 'pHYs'), true)) { $carry .= $c[1]; }
        }
        $count = intdiv(strlen($plte), 3);
        if ($count < 1 || $count > $colors || $png['header']['color'] !== 3) { throw new RuntimeException('PALETTE_INVALID'); }
        $alpha = array_fill(0, $count, 255);
        for ($i = 0; $i < strlen($trns); $i++) { $alpha[$i] = ord($trns[$i]); }
        $groups = array('zero'=>array(), 'near'=>array(), 'visible'=>array(),'full'=>array(),'partial'=>array());
        for ($i = 0; $i < $count; $i++) {
            if ($alpha[$i] === 0) { $groups['zero'][] = $i; }
            if ($alpha[$i] >= 250) { $groups['near'][] = $i; }
            if ($alpha[$i] > 0) { $groups['visible'][] = $i; }
            if ($alpha[$i] === 255) { $groups['full'][] = $i; }
            if ($alpha[$i] > 0 && $alpha[$i] < 255) { $groups['partial'][] = $i; }
        }
        $membership = array_map(static fn($indices) => array_fill_keys($indices, true), $groups);
        $rgb = array();
        for ($i = 0; $i < $count; $i++) { $rgb[$i] = array(ord($plte[$i*3]), ord($plte[$i*3+1]), ord($plte[$i*3+2])); }
        $weak=array();$raw_count=$count;
        if($protect_weak_alpha&&$groups['visible']){
            $low=$groups['visible'];usort($low,static fn($i,$j)=>[$alpha[$i],$i]<=>[$alpha[$j],$j]);
            foreach(array_slice($low,0,4) as $base){
                foreach([1,9,17,25] as $a){
                    $weak[$a][]=$count;$rgb[$count]=$rgb[$base];$alpha[$count]=$a;
                    $plte.=pack('C*',...$rgb[$base]);$count++;
                }
            }
        }
        if($protect_weak_alpha){$colors+=16;}
        $im = new Imagick($reference);
        $scan = ''; $mse = 0.0; $samples = $corrected = $alpha_max = $alpha_changed = 0; $opaque = $out_opaque = true;
        $w = $png['header']['width']; $h = $png['header']['height'];
        try {
            for ($y = 0; $y < $h; $y++) {
                $row = $im->exportImagePixels(0, $y, $w, 1, 'RGBA', Imagick::PIXEL_CHAR);
                // The existing backend emits filter-zero scanlines. Refuse another representation.
                $offset = $y * ($w + 1);
                if ($png['pixels'][$offset] !== "\0") { throw new RuntimeException('UNSUPPORTED_SCANLINE'); }
                $line = substr($png['pixels'], $offset + 1, $w);
                for ($x = 0; $x < $w; $x++) {
                    $a = $row[$x * 4 + 3]; $idx = ord($line[$x]);
                    if ($idx >= $raw_count) { throw new RuntimeException('PALETTE_INDEX_INVALID'); }
                    $opaque = $opaque && $a === 255;
                    $group = $a === 0 ? 'zero' : ($a >= 250 ? 'near' : 'visible');
                    if($progressive&&$a===255){$group='full';}
                    elseif($progressive&&$a>0&&$a<250){$group='partial';}
                    if (!isset($membership[$group][$idx])) {
                        $allowed = $groups[$group];
                        if (!$allowed) { throw new RuntimeException('PALETTE_HAS_NO_REQUIRED_ALPHA_CLASS'); }
                        $distance = INF; $chosen = null;
                        foreach ($allowed as $i) {
                            $d = 2 * ($a - $alpha[$i]) ** 2;
                            for ($ch = 0; $ch < 3; $ch++) { $d += ($row[$x*4+$ch]*$a/255 - ord($plte[$i*3+$ch])*$alpha[$i]/255) ** 2; }
                            if ($d < $distance) { $distance = $d; $chosen = $i; }
                        }
                        $idx = $chosen; $line[$x] = chr($idx); $corrected++;
                    }
                    if($protect_weak_alpha&&$a>0&&$a<32&&$alpha[$idx]-$a>=6){
                        $level=1+8*intdiv($a-1,8);$best=INF;$chosen=null;
                        foreach($weak[$level]??array() as $i){
                            $distance=0;
                            for($ch=0;$ch<3;$ch++){$distance+=($row[$x*4+$ch]*$a-$rgb[$i][$ch]*$level)**2;}
                            if($distance<$best){$best=$distance;$chosen=$i;}
                        }
                        if($chosen===null){throw new RuntimeException('ALPHA_VALIDATION_FAILED');}
                        $idx=$chosen;$line[$x]=chr($idx);$corrected++;
                    }
                    if (($a === 0) !== ($alpha[$idx] === 0) || ($a >= 250 && $alpha[$idx] < 250)) { throw new RuntimeException('ALPHA_VALIDATION_FAILED'); }
                    $out_opaque=$out_opaque&&$alpha[$idx]===255;
                    $alpha_max=max($alpha_max,abs($a-$alpha[$idx]));
                    $alpha_changed+=(int)($a!==$alpha[$idx]);
                    if ($a === 255 && $alpha[$idx] === 255) {
                        // Both backgrounds yield the same RGB error for opaque pixels.
                        $base = $x * 4;
                        $dr = $row[$base] - $rgb[$idx][0];
                        $dg = $row[$base+1] - $rgb[$idx][1];
                        $db = $row[$base+2] - $rgb[$idx][2];
                        $mse += 2 * ($dr*$dr + $dg*$dg + $db*$db); $samples += 6;
                    } elseif ($a >= 32 || ($protect_weak_alpha&&$a>0)) {
                        foreach (array(23, 255) as $bg) {
                            for ($ch = 0; $ch < 3; $ch++) {
                                $d = $row[$x*4+$ch]*$a/255 + $bg*(1-$a/255) - ord($plte[$idx*3+$ch])*$alpha[$idx]/255 - $bg*(1-$alpha[$idx]/255);
                                $mse += $d*$d; $samples++;
                            }
                        }
                    }
                }
                $scan .= "\0" . $line;
            }
        } finally { $im->clear(); }
        if($progressive&&!$opaque&&$out_opaque){throw new RuntimeException('ALPHA_VALIDATION_FAILED');}
        // Reserved transparent entries must not make an opaque source appear transparent.
        if ($opaque) {
            for ($n = 0; $n < strlen($scan); $n++) {
                if ($n % ($w + 1) && $alpha[ord($scan[$n])] !== 255) { throw new RuntimeException('OPAQUE_ALPHA_CHANGED'); }
            }
        }
        $plte .= str_repeat(substr($plte, -3), $colors - $count);
        $trns = ''; foreach ($alpha as $a) { $trns .= chr($a); }
        $trns .= str_repeat("\xff", $colors - $count);
        $packed = null;
        foreach (array(ZLIB_DEFAULT_STRATEGY, ZLIB_FILTERED, ZLIB_RLE) as $strategy) {
            $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, array('level'=>9, 'memory'=>9, 'strategy'=>$strategy));
            $data = $ctx ? deflate_add($ctx, $scan, ZLIB_FINISH) : false;
            if ($data === false) { throw new RuntimeException('COMPRESSION_FAILED'); }
            if ($packed === null || strlen($data) < strlen($packed)) { $packed = $data; }
        }
        $encoded = "\x89PNG\r\n\x1a\n" . self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 3, 0, 0, 0)) . $carry
            . self::chunk('PLTE', $plte) . ($opaque ? '' : self::chunk('tRNS', $trns))
            . self::chunk('IDAT', $packed) . self::chunk('IEND', '');
        if (file_put_contents($path, $encoded, LOCK_EX) !== strlen($encoded)) { throw new RuntimeException('WRITE_FAILED'); }
        $mean = $samples ? $mse / $samples : 0.0;
        return array('method'=>'visible pixels on white and dark; relative to resized reference', 'mse'=>$mean,
            'psnr'=>$mean > 0 ? 10*log10(65025/$mean) : null, 'alpha0_mask_exact'=>true,
            'near_opaque_preserved'=>true, 'opaque'=>$opaque, 'alpha_class_corrections'=>$corrected,
            'alpha_max_8bit'=>$alpha_max,'alpha_changed_pixels'=>$alpha_changed,'alpha_loss_approved'=>true, 'lossless'=>false);
    }
}
