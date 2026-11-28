<?php
defined('ABSPATH') || exit;

/** Lossless IDAT recompression; optional metadata removal requires explicit consent. */
final class WP_Seed_Pixel_PNG_Processor {
    const VERSION = 'png-idat-lossless-1';
    const MAX_BYTES = 16777216;
    const MAX_PIXELS = 4194304;

    /** Read every decoded pixel, including palette/tRNS, not just the PNG colour type. */
    public static function content($source) {
        $png = self::inspect($source, true, true);
        if (is_wp_error($png)) { return $png; }
        if (!function_exists('imagecreatefrompng')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        $image = @imagecreatefrompng($source);
        if (!$image) { return new WP_Error('CANDIDATE_INVALID'); }
        // GD exposes only 7 alpha bits. An alpha=254 source pixel must not become "opaque".
        if (!class_exists('Imagick')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        try { $alpha = new Imagick($source); }
        catch (Throwable $e) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        $transparent = $partial = $flat = $edges = $pairs = 0; $unique = array();
        try {
            for ($y = 0; $y < imagesy($image); $y++) {
                $last = null;
                $alpha_row = $alpha->exportImagePixels(0,$y,imagesx($image),1,'A',Imagick::PIXEL_CHAR);
                for ($x = 0; $x < imagesx($image); $x++) {
                    $c = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                    if ($alpha_row[$x] < 255) { $transparent++; }
                    if ($alpha_row[$x] > 0 && $alpha_row[$x] < 255) { $partial++; }
                    if (count($unique) < 4097) { $unique[($c['red'] << 16) | ($c['green'] << 8) | $c['blue']] = true; }
                    if ($last !== null) {
                        $delta = max(abs($last['red']-$c['red']),abs($last['green']-$c['green']),abs($last['blue']-$c['blue']));
                        $flat += $delta < 3 ? 1 : 0; $edges += $delta > 48 ? 1 : 0; $pairs++;
                    }
                    $last = $c;
                }
            }
        } finally { unset($image); $alpha->clear(); }
        $types = array_column($png['chunks'], 0);
        // Classification is conservative evidence, never an OCR/logo guarantee.
        $graphics = count($unique) <= 1024 || $flat / max(1,$pairs) > .35 || $edges / max(1,$pairs) > .12;
        return array('width'=>$png['header']['width'],'height'=>$png['header']['height'],'bytes'=>$png['bytes'],
            'sha256'=>hash_file('sha256',$source),'effective_alpha'=>$transparent>0,'transparent_pixels'=>$transparent,
            'partial_alpha_pixels'=>$partial,'graphics_risk'=>$graphics,'unique_rgb_capped'=>count($unique),
            'flat_ratio'=>$flat/max(1,$pairs),'edge_ratio'=>$edges/max(1,$pairs),
            'provenance'=>in_array('caBX',$types,true),'protected_color'=>(bool)array_intersect($types,array('iCCP','gAMA','cHRM')),
            'chunks'=>$types);
    }

    /** Candidate-only extension of the existing PNG backend. No attachment, job or recovery writes. */
    public static function adaptive_candidate($source, $target, $max_width = 0, $colors = 0, $approval = '', $channel_levels = 0) {
        $png = self::inspect($source, true, true); if (is_wp_error($png)) { return $png; }
        if (!class_exists('Imagick')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        if (!is_int($max_width) || $max_width < 0 || !is_int($colors) || ($colors !== 0 && ($colors < 2 || $colors > 256))) { return new WP_Error('POLICY_INVALID'); }
        if (!is_int($channel_levels)||($channel_levels!==0 && ($channel_levels<16||$channel_levels>256))||($colors && $channel_levels)) { return new WP_Error('POLICY_INVALID'); }
        $strip = is_string($approval) && $approval !== '' && hash_equals(hash_file('sha256',$source),$approval);
        if ($approval !== '' && !$strip) { return new WP_Error('PNG_CONSENT_REQUIRED'); }
        $carry = '';
        foreach ($png['chunks'] as [$type,$chunk]) {
            if (in_array($type,array('IHDR','PLTE','tRNS','IDAT','IEND'),true)) { continue; }
            if ($type === 'caBX') { if (!$strip) { return new WP_Error('PNG_CONSENT_REQUIRED'); } continue; }
            if (in_array($type,array('iCCP','gAMA','cHRM','eXIf'),true)) { return new WP_Error('ICC_UNSAFE'); }
            if (in_array($type,array('tEXt','zTXt','iTXt','tIME'),true)) { if (!$strip) { $carry .= $chunk; } continue; }
            if ($type === 'pHYs' && (strlen($chunk)!==21 || ord($chunk[16])>1)) { return new WP_Error('CANDIDATE_INVALID'); }
            if (!in_array($type,array('sRGB','pHYs'),true)) { return new WP_Error('TARGET_METADATA_UNSUPPORTED'); }
            $carry .= $chunk;
        }
        if (file_exists($target) || is_link($target)) { return new WP_Error('CLAIM_CONFLICT'); }
        $im = $alpha_image = null;
        try {
            $im = new Imagick($source);
            if ($max_width && $im->getImageWidth() > $max_width) {
                $h = max(1,(int)round($im->getImageHeight()*$max_width/$im->getImageWidth()));
                if (!$im->resizeImage($max_width,$h,Imagick::FILTER_LANCZOS,1)) { return new WP_Error('CANDIDATE_INVALID'); }
            }
            if ($colors) {
                // RGB quantizers can discard alpha. Reattach exact 8-bit alpha in the indexed writer.
                $alpha_image=clone $im;
                if (!$im->quantizeImage(max(2,$colors-1),Imagick::COLORSPACE_SRGB,0,false,false)) { return new WP_Error('CANDIDATE_INVALID'); }
                $palette=array();$plte=$trns=$scan='';$w=$im->getImageWidth();$h=$im->getImageHeight();
                for($y=0;$y<$h;$y++) {
                    $rgb=$im->exportImagePixels(0,$y,$w,1,'RGB',Imagick::PIXEL_CHAR);
                    $alpha_row=$alpha_image->exportImagePixels(0,$y,$w,1,'A',Imagick::PIXEL_CHAR);$scan.="\0";
                    for($x=0;$x<$w;$x++) {
                        $a=$alpha_row[$x];$r=$a===0?0:$rgb[3*$x];$g=$a===0?0:$rgb[3*$x+1];$b=$a===0?0:$rgb[3*$x+2];
                        $key=pack('CCCC',$r,$g,$b,$a);
                        if(!isset($palette[$key])) {
                            if(count($palette)>=min(256,$colors)){return new WP_Error('ALPHA_PALETTE_LIMIT');}
                            $palette[$key]=count($palette);$plte.=pack('CCC',$r,$g,$b);$trns.=chr($a);
                        }
                        $scan.=chr($palette[$key]);
                    }
                }
                $raw="\x89PNG\r\n\x1a\n".self::adaptive_chunk('IHDR',pack('NNCCCCC',$w,$h,8,3,0,0,0))
                    .self::adaptive_chunk('PLTE',$plte).self::adaptive_chunk('tRNS',$trns)
                    .self::adaptive_chunk('IDAT',gzcompress($scan,9)).self::adaptive_chunk('IEND','');
            } else {
            if($channel_levels){
                // PosterizeImage may quantize alpha even with an RGB channel mask.
                // Quantize only RGB bytes and import the original alpha bytes unchanged.
                $w=$im->getImageWidth();$h=$im->getImageHeight();
                for($y=0;$y<$h;$y++){
                    $row=$im->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR);
                    for($x=0;$x<$w;$x++){for($ch=0;$ch<3;$ch++){$at=$x*4+$ch;$row[$at]=(int)round(round($row[$at]*($channel_levels-1)/255)*255/($channel_levels-1));}}
                    if(!$im->importImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR,$row)){return new WP_Error('CANDIDATE_INVALID');}
                }
            }
            $im->setImageFormat('png'); $im->setImageDepth(8); $im->stripImage();
            $im->setOption('png:bit-depth','8');
            $im->setOption('png:color-type',$colors ? '3' : '6');
            $im->setOption('png:compression-level','9');
            $raw = $im->getImageBlob();
            }
        } catch (Throwable $e) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        finally { if ($im) { $im->clear(); } if($alpha_image){$alpha_image->clear();} }
        // Reattach original permitted metadata, never silently drop it through Imagick.
        $out = "\x89PNG\r\n\x1a\n"; $offset=8;
        while ($offset+12 <= strlen($raw)) {
            $length=unpack('N',substr($raw,$offset,4))[1]; $type=substr($raw,$offset+4,4);
            if ($offset+12+$length>strlen($raw)) { return new WP_Error('CANDIDATE_INVALID'); }
            if (in_array($type,array('IHDR','PLTE','tRNS','IDAT','IEND'),true)) { $out.=substr($raw,$offset,$length+12); }
            if ($type==='IHDR') { $out.=$carry; }
            $offset+=$length+12;
        }
        $f=@fopen($target,'xb'); if (!$f) { return new WP_Error('WRITE_FAILED'); }
        try { $ok=fwrite($f,$out)===strlen($out) && fflush($f); } finally { fclose($f); }
        if (!$ok) { return new WP_Error('WRITE_FAILED'); }
        $check=self::inspect($target,true,true); if (is_wp_error($check)) { return $check; }
        return array('sha256'=>hash_file('sha256',$target),'bytes'=>filesize($target),'width'=>$check['header']['width'],
            'height'=>$check['header']['height'],'colors_requested'=>$colors,'palette_entries'=>$colors?count($palette):0,'rgb_levels_per_channel'=>$channel_levels,'lossless'=>false,'processor'=>'png-adaptive-preview-1');
    }

    private static function adaptive_chunk($type,$data) {
        return pack('N',strlen($data)).$type.$data.hash('crc32b',$type.$data,true);
    }

    /** Local-only perceptual RGBA backend, explicitly consented; never hooked to uploads. */
    public static function perceptual_candidate($source,$target,$colors,$dither,$approval,array $backend,$manual_id=0) {
        $native=($backend['type']??'')==='imagick';
        if (!class_exists('Imagick') || (!$native && (wp_get_environment_type()!=='local'||!class_exists('FFI')))
            || ($native && ($manual_id ? !WP_Seed_Pixel_PNG_Import::manual_processor_allowed($manual_id)
                : !WP_Seed_Pixel_PNG_Import::available()))) { return new WP_Error('LOCAL_BACKEND_UNAVAILABLE'); }
        if (!is_int($colors)||$colors<2||$colors>256||!is_float($dither)||$dither<0||$dither>1) { return new WP_Error('POLICY_INVALID'); }
        if (!is_string($approval)||!is_file($source)||is_link($source)||!hash_equals(hash_file('sha256',$source),$approval)) { return new WP_Error('PNG_CONSENT_REQUIRED'); }
        if (file_exists($target)||is_link($target)) { return new WP_Error('CLAIM_CONFLICT'); }
        $png=self::inspect($source,true,true);if(is_wp_error($png)){return $png;}
        $carry='';foreach($png['chunks'] as [$type,$chunk]) {
            if(in_array($type,array('iCCP','gAMA','cHRM','eXIf'),true)){return new WP_Error('ICC_UNSAFE');}
            if(in_array($type,array('sRGB','pHYs'),true)){$carry.=$chunk;}
            elseif(!in_array($type,array('IHDR','PLTE','tRNS','IDAT','IEND','caBX','tEXt','zTXt','iTXt','tIME'),true)){return new WP_Error('TARGET_METADATA_UNSUPPORTED');}
        }
        if($native){return self::imagick_palette($source,$target,$colors,$dither,$approval,$png,$carry);}
        $library=$backend['library']??'';$sha=$backend['sha256']??'';
        if(!is_string($library)||!is_file($library)||is_link($library)||!is_string($sha)||!hash_equals($sha,hash_file('sha256',$library))){return new WP_Error('BACKEND_IDENTITY');}
        $api=<<<'CDEF'
typedef struct liq_attr liq_attr; typedef struct liq_image liq_image; typedef struct liq_result liq_result;
typedef struct { unsigned char r,g,b,a; } liq_color;
typedef struct { unsigned int count; liq_color entries[256]; } liq_palette;
liq_attr *liq_attr_create(void); void liq_attr_destroy(liq_attr *);
int liq_set_max_colors(liq_attr *,int); int liq_set_speed(liq_attr *,int); int liq_set_quality(liq_attr *,int,int);
liq_image *liq_image_create_rgba(liq_attr *,const void *,int,int,double); void liq_image_destroy(liq_image *);
int liq_image_add_fixed_color(liq_image *,liq_color);
int liq_image_quantize(liq_image *,liq_attr *,liq_result **); void liq_result_destroy(liq_result *);
int liq_set_dithering_level(liq_result *,float); int liq_set_output_gamma(liq_result *,double);
const liq_palette *liq_get_palette(liq_result *); int liq_write_remapped_image(liq_result *,liq_image *,void *,unsigned long);
int liq_get_remapping_quality(liq_result *); int liq_version(void);
CDEF;
        $q=$attr=$image=$result=$im=null;
        try {
            $q=FFI::cdef($api,$library);$w=$png['header']['width'];$h=$png['header']['height'];
            $pixels=$q->new('unsigned char['.($w*$h*4).']');$im=new Imagick($source);
            for($y=0;$y<$h;$y++){$row=pack('C*',...$im->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR));FFI::memcpy(FFI::addr($pixels[$y*$w*4]),$row,strlen($row));}
            $attr=$q->liq_attr_create();if(FFI::isNull($attr)){return new WP_Error('BACKEND_UNAVAILABLE');}
            foreach([$q->liq_set_max_colors($attr,$colors),$q->liq_set_speed($attr,3),$q->liq_set_quality($attr,0,100)] as $code){if($code!==0){return new WP_Error('QUANTIZER_FAILED');}}
            $image=$q->liq_image_create_rgba($attr,$pixels,$w,$h,.45455);if(FFI::isNull($image)){return new WP_Error('QUANTIZER_FAILED');}
            $transparent=$q->new('liq_color');$transparent->r=$transparent->g=$transparent->b=$transparent->a=0;
            if($q->liq_image_add_fixed_color($image,$transparent)!==0){return new WP_Error('QUANTIZER_FAILED');}
            $result=$q->new('liq_result *');
            if($q->liq_image_quantize($image,$attr,FFI::addr($result))!==0 || $q->liq_set_output_gamma($result,.45455)!==0 || $q->liq_set_dithering_level($result,$dither)!==0){return new WP_Error('QUANTIZER_FAILED');}
            $indexes=$q->new('unsigned char['.($w*$h).']');
            if($q->liq_write_remapped_image($result,$image,$indexes,$w*$h)!==0){return new WP_Error('QUANTIZER_FAILED');}
            $palette=$q->liq_get_palette($result);$count=$palette->count;
            if($count<1||$count>$colors){return new WP_Error('CANDIDATE_INVALID');}
            $plte=$trns='';$visible=[];$zero=null;
            for($i=0;$i<$count;$i++){$c=$palette->entries[$i];$plte.=pack('CCC',$c->r,$c->g,$c->b);$trns.=chr($c->a);if($c->a===0){$zero=$i;}else{$visible[$i]=[$c->r*$c->a/255,$c->g*$c->a/255,$c->b*$c->a/255,$c->a];}}
            if($zero===null||!$visible){return new WP_Error('CANDIDATE_INVALID');}
            $raw=FFI::string($indexes,$w*$h);$cache=[];$outside=$lost=0;
            for($n=0;$n<$w*$h;$n++){
                $a=$pixels[$n*4+3];$idx=ord($raw[$n]);
                if($a===0 && ord($trns[$idx])!==0){$raw[$n]=chr($zero);$outside++;}
                elseif($a>0 && ord($trns[$idx])===0){
                    $key=pack('CCCC',$pixels[$n*4],$pixels[$n*4+1],$pixels[$n*4+2],$a);
                    if(!isset($cache[$key])){$best=null;$distance=INF;$v=[$pixels[$n*4]*$a/255,$pixels[$n*4+1]*$a/255,$pixels[$n*4+2]*$a/255,$a];foreach($visible as $i=>$c){$d=($c[0]-$v[0])**2+($c[1]-$v[1])**2+($c[2]-$v[2])**2+($c[3]-$v[3])**2;if($d<$distance){$best=$i;$distance=$d;}}$cache[$key]=$best;}
                    $raw[$n]=chr($cache[$key]);$lost++;
                }
            }
            $filtered='';for($y=0;$y<$h;$y++){$filtered.="\0".substr($raw,$y*$w,$w);}
            $encoded="\x89PNG\r\n\x1a\n".self::adaptive_chunk('IHDR',pack('NNCCCCC',$w,$h,8,3,0,0,0)).$carry
                .self::adaptive_chunk('PLTE',$plte).self::adaptive_chunk('tRNS',$trns).self::adaptive_chunk('IDAT',gzcompress($filtered,9)).self::adaptive_chunk('IEND','');
            if(!hash_equals($approval,hash_file('sha256',$source))){return new WP_Error('SOURCE_CHANGED');}
            $f=@fopen($target,'xb');if(!$f){return new WP_Error('WRITE_FAILED');}try{$ok=fwrite($f,$encoded)===strlen($encoded)&&fflush($f);}finally{fclose($f);}if(!$ok){return new WP_Error('WRITE_FAILED');}
            $valid=self::inspect($target,true,true);if(is_wp_error($valid)){return $valid;}
            return array('bytes'=>filesize($target),'sha256'=>hash_file('sha256',$target),'width'=>$w,'height'=>$h,'palette_entries'=>$count,
                'colors_requested'=>$colors,'dither'=>$dither,'lossless'=>false,'alpha_loss_permitted'=>true,'processor'=>'png-local-libimagequant-preview-1','library_version'=>$q->liq_version(),
                'library_quality_estimate'=>$q->liq_get_remapping_quality($result),'support_corrections'=>array('outside'=>$outside,'lost'=>$lost));
        }catch(Throwable $e){return new WP_Error('QUANTIZER_FAILED',$e->getMessage());}
        finally{if($im){$im->clear();}if($q && $result!==null && !FFI::isNull($result)){$q->liq_result_destroy($result);}if($q && $image!==null && !FFI::isNull($image)){$q->liq_image_destroy($image);}if($q && $attr!==null && !FFI::isNull($attr)){$q->liq_attr_destroy($attr);}}
    }

    /** Native extension adapter; no shell, FFI, external library path or public write. */
    private static function imagick_palette($source,$target,$colors,$dither,$approval,array $png,$carry) {
        $im=null;
        try {
            $im=new Imagick($source);$w=$png['header']['width'];$h=$png['header']['height'];
            $opaque=null;
            for($y=0;$y<$h&&$opaque===null;$y++){
                $row=$im->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR);
                for($x=0;$x<$w;$x++){if($row[$x*4+3]>=250){$opaque=pack('CCCC',$row[$x*4],$row[$x*4+1],$row[$x*4+2],255);break;}}
            }
            // Reserve support classes so the common finisher can preserve zero/near-opaque masks.
            $palette=array("\0\0\0\0"=>0);$plte="\0\0\0";$trns="\0";
            if($opaque!==null){$palette[$opaque]=1;$plte.=substr($opaque,0,3);$trns.="\xff";}
            if(!$im->quantizeImage(max(2,$colors-count($palette)),Imagick::COLORSPACE_SRGB,0,$dither>0,false)){return new WP_Error('QUANTIZER_FAILED');}
            $scan='';
            for($y=0;$y<$h;$y++){
                $row=$im->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR);$scan.="\0";
                for($x=0;$x<$w;$x++){
                    $a=$row[$x*4+3];$key=$a===0?"\0\0\0\0":pack('CCCC',$row[$x*4],$row[$x*4+1],$row[$x*4+2],$a);
                    if(!isset($palette[$key])){
                        if(count($palette)>=$colors){return new WP_Error('ALPHA_PALETTE_LIMIT');}
                        $palette[$key]=count($palette);$plte.=substr($key,0,3);$trns.=substr($key,3,1);
                    }
                    $scan.=chr($palette[$key]);
                }
            }
            $encoded="\x89PNG\r\n\x1a\n".self::adaptive_chunk('IHDR',pack('NNCCCCC',$w,$h,8,3,0,0,0)).$carry
                .self::adaptive_chunk('PLTE',$plte).self::adaptive_chunk('tRNS',$trns)
                .self::adaptive_chunk('IDAT',gzcompress($scan,1)).self::adaptive_chunk('IEND','');
            if(!hash_equals($approval,hash_file('sha256',$source))){return new WP_Error('SOURCE_CHANGED');}
            $f=@fopen($target,'xb');if(!$f){return new WP_Error('WRITE_FAILED');}
            try{$ok=fwrite($f,$encoded)===strlen($encoded)&&fflush($f);}finally{fclose($f);}
            if(!$ok){return new WP_Error('WRITE_FAILED');}
            $valid=self::inspect($target,true,true);if(is_wp_error($valid)){return $valid;}
            return array('bytes'=>filesize($target),'sha256'=>hash_file('sha256',$target),'width'=>$w,'height'=>$h,
                'palette_entries'=>count($palette),'colors_requested'=>$colors,'dither'=>$dither,'lossless'=>false,
                'alpha_loss_permitted'=>true,'processor'=>'png-imagick-native-1','library_version'=>Imagick::getVersion()['versionString']);
        }catch(Throwable $e){return new WP_Error('QUANTIZER_FAILED',$e->getMessage());}
        finally{if($im){$im->clear();}}
    }

    /** Full-image, dual-background error plus alpha/contour checks supplement sampled SSIM. */
    public static function fidelity($reference,$candidate) {
        $a=@imagecreatefrompng($reference); $info=@getimagesize($candidate);
        $b=$info && $info[2]===IMAGETYPE_PNG ? @imagecreatefrompng($candidate) : @imagecreatefromjpeg($candidate);
        if (!$a || !$b || imagesx($a)!==imagesx($b) || imagesy($a)!==imagesy($b)) { return new WP_Error('DIMENSION_CONFLICT'); }
        if (!class_exists('Imagick')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        try { $aa=new Imagick($reference);$ab=new Imagick($candidate); }
        catch (Throwable $e) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        $mse=$edge_mse=0.;$n=$edge_n=0;$alpha_max=$alpha_changed=$mask_changed=$maximum=0;
        try {
            for ($y=0;$y<imagesy($a);$y++) {
                $last=null;
                $ra=$aa->exportImagePixels(0,$y,imagesx($a),1,'A',Imagick::PIXEL_CHAR);
                $rb=$ab->exportImagePixels(0,$y,imagesx($a),1,'A',Imagick::PIXEL_CHAR);
                for ($x=0;$x<imagesx($a);$x++) {
                    $p=imagecolorsforindex($a,imagecolorat($a,$x,$y));$q=imagecolorsforindex($b,imagecolorat($b,$x,$y));
                    $alpha_max=max($alpha_max,abs($ra[$x]-$rb[$x]));$alpha_changed+=$ra[$x]!==$rb[$x]?1:0;
                    $mask_changed+=($ra[$x]===0)!==($rb[$x]===0)?1:0;
                    $edge=$last!==null && max(abs($p['red']-$last['red']),abs($p['green']-$last['green']),abs($p['blue']-$last['blue']))>24;
                    foreach (array(0,255) as $bg) { foreach(array('red','green','blue') as $ch) {
                        $v=$p[$ch]*(127-$p['alpha'])/127+$bg*$p['alpha']/127;
                        $z=$q[$ch]*(127-$q['alpha'])/127+$bg*$q['alpha']/127;
                        $error=abs($v-$z);$mse+=$error*$error;$n++;$maximum=max($maximum,$error);
                        if($edge){$edge_mse+=$error*$error;$edge_n++;}
                    }}$last=$p;
                }
            }
        } finally {unset($a,$b);$aa->clear();$ab->clear();}
        return array('method'=>'all-pixels-on-black-and-white+horizontal-edge-PSNR','psnr'=>$mse===0.?99.:10*log10(65025/($mse/$n)),
            'edge_psnr'=>$edge_mse===0.?99.:10*log10(65025/($edge_mse/max(1,$edge_n))), 'maximum_error'=>$maximum,
            'alpha_max_8bit'=>$alpha_max,'alpha_changed_pixels'=>$alpha_changed,'transparent_mask_changed_pixels'=>$mask_changed);
    }

    public static function inspect($path, $decode = false, $strip_optional = false) {
        if (!function_exists('inflate_init') || !function_exists('gzcompress')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        $size = @filesize($path);
        if (!$size || $size > self::MAX_BYTES) { return new WP_Error('NEEDS_REVIEW'); }
        $memory = wp_convert_hr_to_bytes(ini_get('memory_limit'));
        if ($memory > 0 && $memory - memory_get_usage(true) < 4 * $size + 16777216) { return new WP_Error('NEEDS_REVIEW'); }
        $raw = file_get_contents($path);
        if (!is_string($raw) || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") { return new WP_Error('CANDIDATE_INVALID'); }
        $offset = 8; $chunks = array(); $idat = ''; $phase = 0; $ihdr = null; $palette = 0; $seen = array(); $end = false;
        while ($offset + 12 <= strlen($raw) && count($chunks) < 512) {
            $length = unpack('N', substr($raw, $offset, 4))[1]; $type = substr($raw, $offset + 4, 4);
            if ($length > self::MAX_BYTES || $offset + 12 + $length > strlen($raw) || !preg_match('/^[A-Za-z]{4}$/D', $type) || !ctype_upper($type[2])) { return new WP_Error('CANDIDATE_INVALID'); }
            $data = substr($raw, $offset + 8, $length); $chunk = substr($raw, $offset, $length + 12);
            if (hash('crc32b', $type . $data, true) !== substr($chunk, -4)) { return new WP_Error('CANDIDATE_INVALID'); }
            if (in_array($type, array('acTL', 'fcTL', 'fdAT'), true)) { return new WP_Error('NEEDS_REVIEW'); }
            // Compressed ancillary text has no bounded metadata decoder in V1.
            if (!$strip_optional && in_array($type, array('zTXt', 'iTXt'), true)) { return new WP_Error('NEEDS_REVIEW'); }
            if ($type === 'iCCP') {
                if (!$ihdr || $phase || isset($seen['sRGB'])) { return new WP_Error('ICC_UNSAFE'); }
                $zero = strpos($data, "\0");
                if (!$zero || $zero > 79 || ($data[$zero + 1] ?? '') !== "\0") { return new WP_Error('ICC_UNSAFE'); }
                $profile = @gzuncompress(substr($data, $zero + 2), 4194304);
                if (!$profile || strlen($profile) < 132 || unpack('N', substr($profile, 0, 4))[1] !== strlen($profile)
                    || substr($profile, 36, 4) !== 'acsp' || !in_array(substr($profile, 16, 4), array('RGB ', 'GRAY'), true)) { return new WP_Error('ICC_UNSAFE'); }
                if (substr($profile, 16, 4) !== (in_array($ihdr['color'], array(0, 4), true) ? 'GRAY' : 'RGB ')) { return new WP_Error('ICC_UNSAFE'); }
                $tags = unpack('N', substr($profile, 128, 4))[1];
                if ($tags > 128 || 132 + 12 * $tags > strlen($profile)) { return new WP_Error('ICC_UNSAFE'); }
                for ($t = 0; $t < $tags; $t++) {
                    $tag = unpack('Noffset/Nsize', substr($profile, 136 + 12 * $t, 8));
                    if ($tag['offset'] < 128 || $tag['offset'] > strlen($profile) || $tag['size'] > strlen($profile) - $tag['offset']) { return new WP_Error('ICC_UNSAFE'); }
                }
                unset($profile);
            }
            if ($type === 'sRGB' && (isset($seen['iCCP']) || $phase || $length !== 1 || ord($data[0]) > 3)) { return new WP_Error('ICC_UNSAFE'); }
            if (($type === 'gAMA' && ($phase || $length !== 4)) || ($type === 'cHRM' && ($phase || $length !== 32))) { return new WP_Error('ICC_UNSAFE'); }
            if (ctype_upper($type[0]) && !in_array($type, array('IHDR', 'PLTE', 'IDAT', 'IEND'), true)) { return new WP_Error('NEEDS_REVIEW'); }
            if (!$chunks && $type !== 'IHDR') { return new WP_Error('CANDIDATE_INVALID'); }
            if (in_array($type, array('IHDR', 'PLTE', 'IEND', 'tRNS', 'iCCP', 'sRGB', 'gAMA', 'cHRM'), true) && isset($seen[$type])) { return new WP_Error('CANDIDATE_INVALID'); }
            $seen[$type] = true;
            if ($type === 'IHDR') {
                if ($length !== 13) { return new WP_Error('CANDIDATE_INVALID'); }
                $ihdr = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $data);
                $channels = array(0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4);
                if (!$ihdr['width'] || !$ihdr['height'] || $ihdr['width'] > self::MAX_PIXELS / $ihdr['height']
                    || !isset($channels[$ihdr['color']]) || $ihdr['depth'] !== 8 || $ihdr['interlace'] !== 0) { return new WP_Error('NEEDS_REVIEW'); }
                if ($ihdr['compression'] || $ihdr['filter']) { return new WP_Error('CANDIDATE_INVALID'); }
                $ihdr['row'] = $ihdr['width'] * $channels[$ihdr['color']] + 1;
            } elseif ($type === 'PLTE') {
                if ($phase || !$length || $length % 3 || $length > 768 || in_array($ihdr['color'], array(0, 4), true)) { return new WP_Error('CANDIDATE_INVALID'); }
                $palette = (int) ($length / 3);
            } elseif ($type === 'tRNS') {
                if ($phase || ($ihdr['color'] === 3 && (!$palette || !$length || $length > $palette))
                    || ($ihdr['color'] === 0 && $length !== 2) || ($ihdr['color'] === 2 && $length !== 6)
                    || in_array($ihdr['color'], array(4, 6), true)) { return new WP_Error('CANDIDATE_INVALID'); }
            } elseif ($type === 'IDAT') {
                if ($phase === 2 || ($ihdr['color'] === 3 && !$palette)) { return new WP_Error('CANDIDATE_INVALID'); }
                $phase = 1; $idat .= $data;
            } elseif ($type === 'IEND') {
                if ($length || !$phase || !$idat) { return new WP_Error('CANDIDATE_INVALID'); }
                $end = true;
            } elseif ($phase === 1) { $phase = 2; }
            $chunks[] = array($type, $chunk); $offset += $length + 12;
            if ($end) { break; }
        }
        if (!$end || $offset !== strlen($raw)) { return new WP_Error('CANDIDATE_INVALID'); }
        unset($raw);
        $out = array('header' => $ihdr, 'chunks' => $chunks, 'idat' => $idat, 'bytes' => $size);
        if (!$decode) { return $out; }
        $expected = $ihdr['row'] * $ihdr['height'];
        $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
        if ($limit > 0 && $limit - memory_get_usage(true) < 5 * $size + 3 * $expected + 16777216) { return new WP_Error('NEEDS_REVIEW'); }
        $context = inflate_init(ZLIB_ENCODING_DEFLATE); $pixels = '';
        if (!$context) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        // Small compressed slices bound transient expansion before the exact size gate.
        for ($i = 0; $i < strlen($idat); $i += 256) {
            $part = @inflate_add($context, substr($idat, $i, 256), $i + 256 >= strlen($idat) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($part === false || strlen($pixels) + strlen($part) > $expected) { return new WP_Error('CANDIDATE_INVALID'); }
            $pixels .= $part;
        }
        if (strlen($pixels) !== $expected || inflate_get_status($context) !== ZLIB_STREAM_END || inflate_get_read_len($context) !== strlen($idat)) { return new WP_Error('CANDIDATE_INVALID'); }
        for ($y = 0; $y < $ihdr['height']; $y++) { if (ord($pixels[$y * $ihdr['row']]) > 4) { return new WP_Error('CANDIDATE_INVALID'); } }
        $out['pixels'] = $pixels;
        return $out;
    }

    /** Compare unprofiled sample values (including RGB behind zero alpha).
     * The caller must separately verify the complete non-IDAT chunk sequence.
     */
    public static function same_samples($source, $candidate, array $header) {
        if (!class_exists('Imagick') || !in_array($header['color'], array(2,6), true)) { return false; }
        $a = $b = null;
        try {
            $a = new Imagick($source); $b = new Imagick($candidate);
            $w = $header['width']; $h = $header['height'];
            if ($a->getImageWidth() !== $w || $b->getImageWidth() !== $w
                || $a->getImageHeight() !== $h || $b->getImageHeight() !== $h) { return false; }
            for ($y=0; $y<$h; $y++) {
                $ar=$a->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR);
                $br=$b->exportImagePixels(0,$y,$w,1,'RGBA',Imagick::PIXEL_CHAR);
                if (!is_array($ar) || count($ar)!==4*$w || $ar!==$br) { return false; }
            }
            return true;
        } catch (Throwable $e) { return false; }
        finally { if ($a) { $a->clear(); } if ($b) { $b->clear(); } }
    }

    private static function refilter($source, array $png) {
        $header=$png['header'];
        if (!class_exists('Imagick') || !in_array($header['color'],array(2,6),true)) { return null; }
        foreach ($png['chunks'] as [$type]) {
            if (!in_array($type,array('IHDR','IDAT','IEND','tRNS','PLTE','iCCP','sRGB','gAMA','cHRM','pHYs','tEXt','tIME'),true)) { return null; }
            // A transparent RGB key or suggested palette can affect the native encoder.
            if (in_array($type,array('tRNS','PLTE'),true)) { return null; }
        }
        $im=null;
        try {
            $im=new Imagick($source);
            $im->stripImage();
            $im->setImageFormat('png');
            $im->setOption('png:color-type',(string)$header['color']);
            $im->setOption('png:bit-depth','8');
            $im->setOption('png:compression-level','9');
            $im->setOption('png:compression-filter','5');
            $im->setOption('png:compression-strategy','0');
            $blob=$im->getImageBlob();
            if (substr($blob,0,8)!=="\x89PNG\r\n\x1a\n" || substr($blob,8,25)!==$png['chunks'][0][1]) { return null; }
            $idat='';
            for($offset=8,$end=strlen($blob);$offset+12<=$end;$offset+=12+$length) {
                $length=unpack('N',substr($blob,$offset,4))[1];
                if ($length>$end-$offset-12) { return null; }
                if (substr($blob,$offset+4,4)==='IDAT') { $idat.=substr($blob,$offset+8,$length); }
            }
            return $idat!==''?$idat:null;
        } catch (Throwable $e) { return null; }
        finally { if ($im) { $im->clear(); } }
    }

    public static function create($source, $candidate, array $policy) {
        if (!function_exists('imagecreatefrompng')) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        if (($policy['intent']['dimensions'] ?? '') !== 'keep') { return new WP_Error('DIMENSION_CONFLICT'); }
        $strip = ($policy['intent']['metadata'] ?? '') === 'strip_optional_png';
        if (!is_file($source) || !is_readable($source)) { return new WP_Error('SOURCE_MISSING'); }
        if ($strip && (!is_string($policy['png_metadata_approval'] ?? null)
            || !hash_equals($policy['png_metadata_approval'], hash_file('sha256', $source)))) { return new WP_Error('PNG_CONSENT_REQUIRED'); }
        if (file_exists($candidate) || is_link($candidate) || realpath($source) === realpath($candidate)) { return new WP_Error('CANDIDATE_INVALID'); }
        $source_sha=hash_file('sha256',$source);
        $a = self::inspect($source, true, $strip); if (is_wp_error($a)) { return $a; }
        $refilter=false;
        if (!$strip) {
            foreach ($a['chunks'] as [$type,$chunk]) {
                if ($type==='caBX' || ($type==='tEXt'
                    && preg_match('/c2pa|jumbf|content[ _-]?credentials|contentauthenticity|\bcaBX\b/i',substr($chunk,8,-4)))) {
                    return new WP_Error('METADATA_PROVENANCE');
                }
            }
        }
        $packed = gzcompress($a['pixels'], 9); if ($packed === false) { return new WP_Error('BACKEND_UNAVAILABLE'); }
        if ($strip && strlen($a['idat']) < strlen($packed)) { $packed = $a['idat']; }
        if (!$strip && !empty($policy['refilter'])) {
            $adaptive=self::refilter($source,$a);
            if ($adaptive!==null && strlen($adaptive)<strlen($packed)) { $packed=$adaptive; $refilter=true; }
        }
        $output = "\x89PNG\r\n\x1a\n"; $written = false; $semantics = ''; $removed = array();
        foreach ($a['chunks'] as $chunk) {
            if ($strip && $chunk[0] === 'eXIf') {
                $exif = WP_Seed_Pixel_Metadata::filter_png_exif(substr($chunk[1], 8, -4));
                if (is_wp_error($exif)) { return $exif; }
                $filtered = $exif === '' ? '' : pack('N', strlen($exif)) . 'eXIf' . $exif . hash('crc32b', 'eXIf' . $exif, true);
                $removed['eXIf'] = strlen($chunk[1]) - strlen($filtered);
                $output .= $filtered; $semantics .= $filtered; continue;
            }
            // Keep colour, palette, alpha and unknown chunks intact. Never decode optional text.
            if ($strip && in_array($chunk[0], array('caBX', 'tEXt', 'zTXt', 'iTXt', 'tIME'), true)) {
                $removed[$chunk[0]] = ($removed[$chunk[0]] ?? 0) + strlen($chunk[1]); continue;
            }
            if ($chunk[0] !== 'IDAT') { $output .= $chunk[1]; $semantics .= $chunk[1]; }
            elseif (!$written) { $output .= pack('N', strlen($packed)) . 'IDAT' . $packed . hash('crc32b', 'IDAT' . $packed, true); $written = true; }
        }
        // Explicit removal is a privacy request, not an automatic storage-saving promise.
        $minimum = $strip ? 1 : max(!empty($policy['refilter'])?4096:65536,(int)ceil($a['bytes']*.05));
        $target=(int)($policy['target_bytes']??0);
        if (!$strip && !empty($policy['refilter']) && $target>0 && $a['bytes']>$target && strlen($output)<=$target) {
            $minimum=min($minimum,$a['bytes']-$target);
        }
        if ($a['bytes'] - strlen($output) < $minimum) { return new WP_Error('NO_BENEFIT'); }
        $handle = @fopen($candidate, 'xb');
        if (!$handle) { return new WP_Error('WRITE_FAILED'); }
        $ok = fwrite($handle, $output) === strlen($output) && fflush($handle);
        fclose($handle);
        if (!$ok) { @unlink($candidate); return new WP_Error('WRITE_FAILED'); }
        unset($output, $packed);
        $b = self::inspect($candidate, true); if (is_wp_error($b)) { return $b; }
        $other = ''; foreach ($b['chunks'] as $chunk) { if ($chunk[0] !== 'IDAT') { $other .= $chunk[1]; } }
        if ($a['header'] !== $b['header'] || $semantics !== $other || !$source_sha
            || !hash_equals($source_sha,hash_file('sha256',$source))) { return new WP_Error('CANDIDATE_INVALID'); }
        if ($refilter && !self::same_samples($source,$candidate,$a['header'])) {
            if (!unlink($candidate)) { return new WP_Error('WRITE_FAILED'); }
            $policy['refilter']=false;
            return self::create($source,$candidate,$policy);
        }
        if (!$refilter && $a['pixels']!==$b['pixels']) { return new WP_Error('CANDIDATE_INVALID'); }
        $decoded = @imagecreatefrompng($candidate);
        if (!$decoded || imagesx($decoded) !== $b['header']['width'] || imagesy($decoded) !== $b['header']['height']) { return new WP_Error('CANDIDATE_INVALID'); }
        unset($decoded);
        return array('sha256' => hash_file('sha256', $candidate), 'bytes' => $b['bytes'], 'width' => $b['header']['width'], 'height' => $b['header']['height'],
            'backend' => $refilter?'Imagick/libpng':'PHP zlib', 'quality' => null, 'refiltered'=>$refilter,
            'metric' => array('lossless' => true, 'scanline_sha256' => hash('sha256', $b['pixels']), 'semantic_sha256' => hash('sha256', $other), 'removed_chunks' => $removed), 'processor' => $strip ? 'png-idat-explicit-metadata-1' : self::VERSION);
    }
}
