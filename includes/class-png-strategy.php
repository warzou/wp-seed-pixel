<?php
defined('ABSPATH') || exit;

/** One candidate decision policy. Applying a result remains the existing transaction's responsibility. */
final class WP_Seed_Pixel_PNG_Strategy {
    const VERSION = 'png-decision-preview-1';
    public static function settings(array $input = array()) {
        $quality=$input['quality']??'high';$width=$input['max_width']??0;
        if (!is_string($quality) || !in_array($quality,array('high','balanced','maximum'),true)
            || !is_int($width) || $width<0 || $width>8192 || (isset($input['enabled']) && !is_bool($input['enabled']))) { return new WP_Error('POLICY_INVALID'); }
        return array('enabled'=>$input['enabled']??false,'quality'=>$quality,'max_width'=>$width);
    }
    private static function accepts(array $metric,$level) {
        $limits=array('high'=>array(42,45,24),'balanced'=>array(38,42,40),'maximum'=>array(34,38,56));
        [$psnr,$edges,$maximum]=$limits[$level];
        return $metric['psnr']>=$psnr && $metric['edge_psnr']>=$edges && $metric['maximum_error']<=$maximum
            && $metric['alpha_changed_pixels']===0 && $metric['transparent_mask_changed_pixels']===0;
    }
    private static function gain($before,$after) {return $before-$after>=max(32768,(int)ceil($before*.10));}
    public static function preview($source,$directory,array $input=array(),$metadata_approval='') {
        if(!is_string($metadata_approval)){return new WP_Error('POLICY_INVALID');}
        $settings=self::settings($input);if(is_wp_error($settings)){return $settings;}
        if (!is_file($source)||is_link($source)||!is_dir($directory)||is_link($directory)||count(scandir($directory))!==2) { return new WP_Error('UNSAFE_PATH'); }
        $original_sha=hash_file('sha256',$source);
        $content=WP_Seed_Pixel_PNG_Processor::content($source);if(is_wp_error($content)){return $content;}
        $out=array('processor'=>self::VERSION,'settings'=>$settings,'content'=>$content,'decision'=>'keep_png','reason'=>'DISABLED',
            'candidates'=>array(),'selected'=>null,'requires_human_pass'=>true,'applies_changes'=>false,'source_sha256'=>$original_sha);
        if(!$settings['enabled']){return $out;}
        if($content['provenance'] && !hash_equals($original_sha,(string)$metadata_approval)){$out['reason']='PNG_CONSENT_REQUIRED';return $out;}
        $policy=array('intent'=>array('dimensions'=>'keep','metadata'=>$metadata_approval!==''?'strip_optional_png':'keep'),'png_metadata_approval'=>$metadata_approval);
        $lossless=$directory.'/lossless.png';$r=WP_Seed_Pixel_PNG_Processor::create($source,$lossless,$policy);
        if(!is_wp_error($r)){
            $r['file']='lossless.png';$r['accepted']=self::gain($content['bytes'],$r['bytes']);$r['lossless']=true;$out['candidates'][]=$r;
            if($r['accepted']){$out['selected']=$r;$out['decision']='png_lossless';$out['reason']='MEASURED_GAIN';}
        }else{$out['candidates'][]=array('file'=>null,'error'=>$r->get_error_code(),'accepted'=>false);}
        if($content['protected_color']){$out['reason']=$out['selected']?'LOSSLESS_ONLY_COLOR_PROFILE':'KEEP_COLOR_PROFILE';return self::finish($source,$original_sha,$out);}
        $reference=$source;
        $resize=$settings['max_width']>0&&$settings['max_width']<$content['width'];
        if($resize){
            $r=WP_Seed_Pixel_PNG_Processor::adaptive_candidate($source,$directory.'/reference.png',$settings['max_width'],0,$metadata_approval);
            if(is_wp_error($r)){$out['reason']=$r->get_error_code();return self::finish($source,$original_sha,$out);}
            $reference=$directory.'/reference.png';$r['file']='reference.png';$r['lossless']=false;$r['accepted']=self::gain($content['bytes'],$r['bytes']);
            $r['comparison']='resized-reference-not-an-original-quality-equivalence';$out['candidates'][]=$r;
            if($r['accepted']){$out['selected']=$r;$out['decision']='png_resize_proposed';$out['reason']='SIZE_NEEDS_USAGE_AND_HUMAN_REVIEW';}
        }
        if(!$content['effective_alpha']) {
            if($content['graphics_risk'] && $content['unique_rgb_capped']<=1024){$out['reason']='KEEP_GRAPHICS_OR_UNCERTAIN';return self::finish($source,$original_sha,$out);}
            // The certified JPEG processor retains its 25% + 256 KiB gain and SSIM/PSNR floors.
            $profile=array('high'=>'best','balanced'=>'good','maximum'=>'web')[$settings['quality']];
            $r=WP_Seed_Pixel_Format_Processor::create($reference,$directory.'/candidate.jpg',null,$profile);
            if(!is_wp_error($r)){
                $r['file']='candidate.jpg';$r['metric_full']=WP_Seed_Pixel_PNG_Processor::fidelity($reference,$directory.'/candidate.jpg');
                $r['accepted']=!$content['graphics_risk']&&!empty($r['accepted'])&&!is_wp_error($r['metric_full'])&&self::accepts($r['metric_full'],$settings['quality']);
                $r['lossless']=false;$out['candidates'][]=$r;
                if($r['accepted']&&(!$out['selected']||$r['bytes']<$out['selected']['bytes'])){$out['selected']=$r;$out['decision']='jpeg_proposed';$out['reason']='OPAQUE_PHOTO_QUALITY_AND_GAIN';}
            }else{$out['candidates'][]=array('file'=>null,'error'=>$r->get_error_code(),'accepted'=>false);}
            if(!$out['selected']){$out['reason']=$content['graphics_risk']?'KEEP_GRAPHICS_OR_UNCERTAIN':'NO_QUALIFIED_GAIN';}
            return self::finish($source,$original_sha,$out);
        }
        $colors=array('high'=>array(256,192),'balanced'=>array(256,128,64),'maximum'=>array(256,128,64,32))[$settings['quality']];
        foreach($colors as $count){
            $name='palette-'.$count.'.png';$r=WP_Seed_Pixel_PNG_Processor::adaptive_candidate($reference,$directory.'/'.$name,0,$count,$metadata_approval!==''?hash_file('sha256',$reference):'');
            if(is_wp_error($r)){$out['candidates'][]=array('file'=>null,'colors_requested'=>$count,'error'=>$r->get_error_code(),'accepted'=>false);continue;}
            $metric=WP_Seed_Pixel_PNG_Processor::fidelity($reference,$directory.'/'.$name);$r['file']=$name;$r['metric']=$metric;
            $r['accepted']=!is_wp_error($metric)&&self::accepts($metric,$settings['quality'])&&self::gain($content['bytes'],$r['bytes']);$out['candidates'][]=$r;
            if($r['accepted']&&(!$out['selected']||$r['bytes']<$out['selected']['bytes'])){$out['selected']=$r;$out['decision']='png_palette_proposed';$out['reason']=$resize?'PALETTE_AT_PROPOSED_SIZE_REQUIRES_REVIEW':'PALETTE_QUALITY_AND_GAIN';}
        }
        if(!$out['selected']){$out['reason']='NO_QUALIFIED_GAIN';}
        return self::finish($source,$original_sha,$out);
    }
    private static function finish($source,$sha,array $out) {
        clearstatcache(true,$source);
        return hash_file('sha256',$source)===$sha?$out:new WP_Error('SOURCE_CHANGED');
    }
}
