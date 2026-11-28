<?php
defined('ABSPATH') || exit;

/** Presentation only. All writes remain in the coordinator and existing Jobs engine. */
final class WP_Seed_Pixel_PNG_Import_Admin {
    public static function message($code) {
        $automatic=array('AUTO_POLICY_REVOKED'=>'Le réglage ou les droits ont changé. Le PNG original est conservé.',
            'AUTO_METADATA_CONSENT'=>'Des métadonnées facultatives sont présentes. Le retrait automatique n’est pas autorisé.',
            'AUTO_SCHEDULE_FAILED'=>'La reprise n’a pas pu être planifiée. Vérifiez WP-Cron.',
            'METADATA_PROVENANCE'=>'Provenance ou authenticité détectée. Le PNG original est conservé.');
        if(isset($automatic[$code])){return $automatic[$code];}
        $messages=array(
            'OK'=>'Opération terminée.',
            'SOURCE_CHANGED'=>'Le fichier a changé depuis son analyse. Rien ne sera remplacé sans une nouvelle vérification.',
            'POLICY_REVOKED'=>'Cette source ne fait plus partie des images autorisées.',
            'POLICY_PREVIEW_ONLY'=>'La politique sélectionnée n’est pas disponible pour ce pilote. Aucun remplacement effectué.',
            'NOT_SUPPORTED'=>'Ce fichier ou ses métadonnées nécessitent une vérification. L’original est conservé.',
            'NEEDS_REVIEW'=>'Ce fichier ou ses références nécessitent une vérification. L’original est conservé. Consultez les détails techniques avant une nouvelle tentative.',
            'NATIVE_JPEG_CONFIRMATION_REQUIRED'=>'Une proposition JPEG est disponible. L’original PNG est conservé ; utilisez le parcours natif de comparaison PNG/JPEG avant toute conversion.',
            'METADATA_REVIEW'=>'Des métadonnées non prises en charge empêchent le remplacement. L’original est conservé.',
            'ICC_UNSAFE'=>'Le profil colorimétrique nécessite une vérification avant optimisation.',
            'PERMISSION_DENIED'=>'Vous n’avez pas l’autorisation nécessaire pour cette opération.',
            'PNG_CONSENT_REQUIRED'=>'Confirmez la modification avec perte et le retrait des métadonnées avant d’appliquer.',
            'REPLACEMENT_REVIEW'=>'L’opération doit être vérifiée avant de poursuivre. La récupération est conservée.',
            'pixel_locked'=>'Une autre opération est en cours. Réessayez après sa fin.',
            'CLAIM_CONFLICT'=>'L’état de l’opération a changé. Rechargez la fiche avant de poursuivre.',
            'CHECKPOINT_PENDING'=>'Étape privée enregistrée. La préparation doit reprendre avant toute confirmation.',
            'CHECKPOINT_INVALID'=>'Le journal ou un fichier intermédiaire ne correspond plus à ses empreintes. L’original est conservé.',
            'POLICY_CHANGED'=>'Les réglages ont changé depuis l’admission. Cette préparation ne peut pas être réutilisée.',
            'ADMISSION_INTERRUPTED'=>'L’opération interrompue a été vérifiée. Aucun nouveau job n’a été retrouvé.',
            'BACKEND_UNAVAILABLE'=>'Le moteur de quantification requis n’est pas disponible sur cet environnement.',
            'QUALITY_REJECTED'=>'La proposition ne satisfait pas les critères de qualité. L’original est conservé.',
            'ALPHA_FIDELITY_REQUIRED'=>'Aucune proposition au poids demandé ne respecte la transparence choisie. L’original est conservé.',
            'PREVIEW_REQUIRED'=>'Ouvrez la comparaison et attendez le chargement de la proposition avant de l’appliquer.',
            'LOSSY_DISABLED'=>'La préparation avec perte est désactivée dans la politique PNG.',
            'TARGET_UNREACHABLE'=>'Le poids demandé ne peut pas être atteint avec ces choix et le seuil de qualité.',
            'METADATA_RECOVERY_RETAINED'=>'Une récupération de métadonnées est déjà liée à ce média. Aucun remplacement n’a été lancé.',
            'LOCAL_BACKEND_UNAVAILABLE'=>'Ce parcours est limité à l’environnement local validé.',
        );
        return $messages[$code]??'L’opération n’a pas abouti. Consultez les détails techniques avant de réessayer.';
    }
    private static function form($id,$operation,$label,$primary=false,$candidate='') {
        echo '<form class="pixel-action" action="'.esc_url(admin_url('admin-post.php')).'" method="post">';
        wp_nonce_field('pixel-png-import');
        foreach(array('action'=>'wp_seed_pixel_png_import','operation'=>$operation,'attachment_id'=>$id,'candidate_sha'=>$candidate) as $key=>$value){echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';}
        if($operation==='confirm'){
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);
            if(($v['method']??'')==='lossless'){
                echo '<p><label><input type="checkbox" name="confirmed" required> J’autorise l’optimisation PNG sans perte, avec conservation des métadonnées.</label></p>';
            }else{
            if(($v['method']??'')==='jpeg'){echo '<p><label><input type="checkbox" name="confirmed" required> J’accepte la conversion de ce PNG opaque en JPEG avec perte.</label></p>';}
            else{
            echo '<p><label><input type="checkbox" name="confirmed" required> J’accepte la perte liée à la réduction de palette, y compris sur les pixels semi-transparents, et le redimensionnement indiqué s’il y en a un.</label></p>';
            }
            echo '<p><label><input type="checkbox" name="metadata_confirmed" required> J’autorise le retrait des métadonnées facultatives de cette image.</label></p>';
            }
        }
        submit_button($label,$primary?'primary':'secondary','submit',false);echo '</form>';
    }
    private static function manual_form($id) {
        $p=WP_Seed_Pixel_PNG_Import::media_policy();
        $path=WP_Seed_Pixel_Files::path(get_attached_file($id,true));
        $png=is_wp_error($path)?$path:WP_Seed_Pixel_PNG_Processor::inspect($path,false,true);
        if(is_wp_error($png)){echo '<p>'.esc_html(self::message($png->get_error_code())).'</p>';return;}
        echo '<p>'.esc_html($png['header']['width'].' × '.$png['header']['height'].' · '.number_format_i18n($png['bytes']).' octets').'</p>';
        $optional=array_intersect(array('caBX','tEXt','zTXt','iTXt','tIME','eXIf'),array_column($png['chunks'],0));
        if($optional){echo '<p>Métadonnées facultatives détectées : '.esc_html(implode(', ',$optional)).'.</p>';}
        if(in_array('caBX',$optional,true)){echo '<p>Le mode sans perte conserve le bloc de provenance. Pixel ne vérifie pas la validité d’une signature après recompression.</p>';}
        $reviewed=$p['lossy']&&current_user_can('upload_files')&&WP_Seed_Pixel_PNG_Import::reviewed_alpha($id);
        echo '<form class="pixel-action" action="'.esc_url(admin_url('admin-post.php')).'" method="post"'.($reviewed?' enctype="multipart/form-data"':'').'>';
        wp_nonce_field('pixel-png-import');
        echo '<input type="hidden" name="action" value="wp_seed_pixel_png_import"><input type="hidden" name="operation" value="media_prepare"><input type="hidden" name="attachment_id" value="'.esc_attr($id).'">';
        $use_policy=$p['lossy']||$p['priority']==='strict';
        echo '<fieldset><legend><strong>Méthode</strong></legend><p><label><input type="radio" name="png_method" value="palette" '.checked($use_policy,true,false).' '.disabled(!$use_policy,true,false).'> Utiliser la stratégie PNG</label></p><p><label><input type="radio" name="png_method" value="lossless" '.checked(!$use_policy,true,false).'> Sans perte, sans plafond</label></p></fieldset>';
        if($use_policy){
            self::policy_fields($p,false);
            echo '<p><label>Largeur maximale facultative (px) <input type="number" name="max_width" min="320" max="4096"></label></p>';
        }
        if($p['lossy']){
            echo '<p><label><input type="checkbox" name="prepare_lossy" value="1"> J’autorise la préparation privée d’un candidat avec perte.</label></p><p><label><input type="checkbox" name="prepare_metadata" value="1"> J’autorise le retrait des métadonnées facultatives dans cette proposition privée, dont la provenance si présente.</label></p>';
        }
        if($reviewed){echo '<p><label>PNG corrigé validé <input type="file" name="reviewed_alpha_file" accept="image/png"></label></p>';}
        submit_button('Préparer un PNG optimisé','primary','submit',false);echo '</form>';
    }
    private static function policy_fields(array $p,$site) {
        $choices=array('priority'=>array('Stratégie PNG',self::strategies()),
            'resize'=>array('Redimensionner si nécessaire',array('1'=>'Oui','0'=>'Non')),
            'alpha'=>array('Fidélité de la transparence',array('bounded'=>'Écart alpha limité','exact'=>'Alpha exact à la taille proposée','mask'=>'Masque et transparence conservés')));
        if($site){
            $choices['lossy']=array('Optimisation avec perte',array('1'=>'Activée','0'=>'Désactivée'));
            $choices['warn_visual']=array('Avertissement visuel renforcé',array('1'=>'Activé','0'=>'Désactivé'));
        }
        foreach($choices as $key=>[$label,$values]){
            echo '<p><label>'.esc_html($label).' <select name="'.esc_attr($key).'">';
            foreach($values as $value=>$text){echo '<option value="'.esc_attr($value).'" '.selected((string)(is_bool($p[$key])?(int)$p[$key]:$p[$key]),(string)$value,false).'>'.esc_html($text).'</option>';}
            echo '</select></label></p>';
        }
        foreach(array('target_bytes'=>array('Poids cible (octets)',10000,16777216),'palette'=>array('Nombre maximal de couleurs',16,256),'min_psnr'=>array('Seuil bloquant PSNR (dB, 0 : désactivé)',0,60)) as $key=>[$label,$min,$max]){
            echo '<p><label>'.esc_html($label).' <input type="number" name="'.esc_attr($key).'" min="'.esc_attr($min).'" max="'.esc_attr($max).'" value="'.esc_attr($p[$key]).'"></label></p>';
        }
    }
    private static function strategies() {
        return array('balanced'=>'Équilibré','aggressive'=>'Agressif','strict'=>'Fidélité stricte');
    }
    private static function media_settings() {
        echo '<details class="pixel-policy"><summary>Politique PNG de la médiathèque</summary><form action="'.esc_url(admin_url('admin-post.php')).'" method="post">';
        wp_nonce_field('pixel-png-import');
        echo '<input type="hidden" name="action" value="wp_seed_pixel_png_import"><input type="hidden" name="operation" value="media_settings">';
        self::policy_fields(WP_Seed_Pixel_PNG_Import::media_policy(),true);
        $p=WP_Seed_Pixel_PNG_Import::media_policy();
        foreach(array('auto_lossy'=>'Autoriser la compression PNG avec perte pour les futurs téléversements en mode Automatique',
            'auto_metadata'=>'Autoriser le retrait automatique des métadonnées facultatives (hors provenance protégée)') as $key=>$label){
            echo '<p><label><input type="hidden" name="'.esc_attr($key).'" value="0"><input type="checkbox" name="'.esc_attr($key).'" value="1" '.checked($p[$key],true,false).'> '.esc_html($label).'</label></p>';
        }
        echo '<p><a href="'.esc_url(admin_url('upload.php?page=wp-seed-pixel-host')).'">Mode de traitement des nouveaux médias</a></p>';
        echo '<p><a href="'.esc_url(admin_url('upload.php?page=wp-seed-pixel#pixel-maintenance')).'">Réglages de conservation et récupérations</a></p>';
        submit_button('Enregistrer la politique PNG','secondary','submit',false);echo '</form></details>';
    }
    private static function recovery($id,array $v) {
        if(($v['method']??'')==='jpeg'){$b=WP_Seed_Pixel_Format_Conversion::record($id);return is_array($b)&&!empty(WP_Seed_Pixel_Format_Conversion::view($b['item'],$b['record'],$b['directory'])['restore_available']);}
        if(empty($v['replacement_job'])){return false;}
        global $wpdb;
        $item=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.WP_Seed_Pixel_Job_Store::table('items')." WHERE job_id=%d AND attachment_id=%d AND kind='operation'",$v['replacement_job'],$id),ARRAY_A);
        if(!$item){return false;}$view=WP_Seed_Pixel_Quarantine::inspect($item);
        return !is_wp_error($view)&&!empty($view['rollback_available']);
    }
    private static function policy() {
        $p=WP_Seed_Pixel_PNG_Import::settings();
        echo '<details class="pixel-policy"><summary>Politique du pilote et importation</summary><p>Sources autorisées individuellement. Aucun traitement des autres médias.</p><p>'.esc_html('Profil : '.($p['profile']??'legacy').' ; palette : '.$p['palette'].' ; poids cible : '.$p['target_bytes'].' octets (0 = non imposé).').'</p>';
        echo '<p>Conservation : '.esc_html(wp_json_encode(WP_Seed_Pixel_Retention::settings())).'.</p><p><a href="'.esc_url(admin_url('upload.php?page=wp-seed-pixel')).'">Réglages et récupérations WP Seed Pixel</a></p>';
        echo '<form action="'.esc_url(admin_url('admin-post.php')).'" method="post" enctype="multipart/form-data">';wp_nonce_field('pixel-png-import');
        echo '<input type="hidden" name="action" value="wp_seed_pixel_png_import"><input type="hidden" name="operation" value="upload"><p><label>Fichier PNG <input type="file" name="png_file" accept="image/png" required></label></p><p><label><input type="checkbox" name="authorize_source" required> Autoriser la politique pilote enregistrée pour ce fichier uniquement.</label></p>';
        if(!$p['enabled']){echo '<p>Le profil doit être configuré explicitement avant cette importation.</p>';}
        else{submit_button('Importer le PNG','secondary','submit',false);}echo '</form></details>';
    }
    public static function render() {
        if(!current_user_can('manage_options')){return;}
        $only=absint($_GET['attachment_id']??0);
        $manual=$only&&WP_Seed_Pixel_PNG_Import::manual_eligible($only);
        echo '<div class="wrap pixel-png-import-local"><h1>Optimisation PNG</h1>';
        if(!$manual&&!WP_Seed_Pixel_PNG_Import::available()&&!WP_Seed_Pixel_PNG_Import_Admission::manual_available()){echo '<p>Ce parcours attend une validation d’intégration pour cet environnement. Aucun traitement n’est lancé.</p></div>';return;}
        echo '<style>.pixel-png-import-local{max-width:1120px}.pixel-png-import-local p,.pixel-png-import-local pre{overflow-wrap:anywhere}.pixel-png-import-local pre{white-space:pre-wrap}.pixel-png-import-local input{max-width:100%;box-sizing:border-box}.pixel-png-import-local section{padding:20px 0;border-bottom:1px solid #c3c4c7}.pixel-preview-pair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;max-width:850px}.pixel-preview-pair figure{margin:0;min-width:0;padding:12px;background:#fff}.pixel-preview-pair img{display:block;max-width:100%;height:auto;max-height:440px;object-fit:contain;margin:8px auto}.pixel-preview-pair .pixel-dark{background:#202020;color:#fff}.pixel-action{margin:12px 0}.pixel-png-import-local details{margin:16px 0}.pixel-stats{display:flex;flex-wrap:wrap;gap:24px;margin:16px 0}.pixel-stats div{min-width:130px}.pixel-stats dt{font-weight:600}.pixel-stats dd{margin:4px 0}.pixel-advanced{border-top:1px solid #ddd;padding-top:12px}@media(max-width:782px){.pixel-preview-pair{grid-template-columns:minmax(0,1fr)}.pixel-png-import-local .button{max-width:100%;height:auto;min-height:40px;white-space:normal}}</style>';
        if(isset($_GET['result'])){$code=sanitize_text_field($_GET['result']);echo '<div class="notice '.($code==='OK'?'notice-success':'notice-warning').' inline"><p>'.esc_html(self::message($code)).'</p></div>';}
        if(!$manual){
            if(WP_Seed_Pixel_PNG_Import_Admission::manual_available()){self::media_settings();}
            if(WP_Seed_Pixel_PNG_Import::available()){self::policy();}else{echo '</div>';return;}
        }else{echo '<p><a href="'.esc_url(get_edit_post_link($only,'raw')).'">Retour à la fiche média</a> · <a href="'.esc_url(admin_url('upload.php?page=pixel-png-import')).'">Politique PNG</a></p>';}
        $args=array('post_type'=>'attachment','post_status'=>'inherit','numberposts'=>100,'meta_key'=>WP_Seed_Pixel_PNG_Import::META,'orderby'=>'ID','order'=>'DESC');
        if($only){$args['include']=array($only);}
        if($manual){unset($args['meta_key']);}
        foreach(get_posts($args) as $post){
            $id=$post->ID;if(!current_user_can('edit_post',$id)){continue;}
            $v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);$state=$v['state']??($manual?'new':'review');$d=$v['descriptor']??array();$meta=wp_get_attachment_metadata($id);
            $before=$v['before']??array();$oldBytes=$before['bytes']??0;$newBytes=$d['bytes']??0;
            echo '<section data-pixel-state="'.esc_attr($state).'"><h2>'.esc_html($post->post_title).'</h2>';
            if($manual&&($state==='new'||(is_array($v)&&WP_Seed_Pixel_PNG_Import_Admission::manual($v)&&in_array($state,array('cancelled','unchanged'),true)&&WP_Seed_Pixel_PNG_Import::permitted($id,true)))){
                if($state==='unchanged'){echo '<p>Aucun gain suffisant : l’original reste inchangé.</p>';}
                if($state==='cancelled'){echo '<p>Optimisation annulée. L’original est conservé.</p>';}
                self::manual_form($id);
            }elseif(in_array($state,array('imported','queued','preparing'),true)){
                echo '<p>L’original est conservé. L’analyse prépare une proposition sans remplacer l’image.</p>';
                self::form($id,'prepare','Analyser et optimiser',true);
                if($manual){self::form($id,'cancel','Annuler');}
            }elseif($state==='awaiting_confirmation'){
                echo '<p>Proposition prête. Aucune image publiée n’a encore été remplacée.</p>';
                echo '<dl class="pixel-stats"><div><dt>Original</dt><dd>'.esc_html(($before['width']??0).' × '.($before['height']??0)).'</dd><dd>'.esc_html(number_format_i18n($oldBytes)).' octets</dd></div><div><dt>Proposition</dt><dd>'.esc_html(($d['width']??0).' × '.($d['height']??0)).'</dd><dd>'.esc_html(number_format_i18n($newBytes)).' octets</dd></div><div><dt>Gain</dt><dd>'.esc_html($oldBytes?number_format_i18n(100*(1-$newBytes/$oldBytes),2):'0').' %</dd><dd>'.(!empty($d['lossless'])?'Sans perte':'Avec perte').'</dd></div></dl>';
                if($manual&&!empty($d['lossless'])){echo '<p>Les pixels et les métadonnées sont conservés. Les signatures de provenance protégées bloquent le traitement.</p>';}
                $preview=esc_url(wp_nonce_url(admin_url('admin-post.php?action=wp_seed_pixel_png_preview&attachment_id='.$id),'pixel-png-preview-'.$id));
                $label=($v['method']??'')==='jpeg'?'Proposition JPEG':(($v['method']??'')==='lossless'?'Proposition PNG sans perte':'Proposition PNG '.($d['palette_entries']??64).' couleurs');
                echo '<div class="pixel-preview-pair"><figure><figcaption>Original</figcaption><img alt="Original importé" src="'.esc_url(wp_get_attachment_url($id)).'"></figure><figure><figcaption>'.esc_html($label).'</figcaption><img alt="Proposition optimisée" src="'.$preview.'"></figure></div>';
                $q=$v['preparation']['selected']['quality']??array();
                $options=$v['policy']['media_options']??array();
                if(isset($v['policy']['reviewed_alpha'])){echo '<p>PNG corrigé validé, conservé sans réencodage du master.</p>';}
                if(!empty($options)&&empty($d['lossless'])){
                    echo '<p>'.esc_html((self::strategies()[$options['priority']]??$options['priority']).' · cible : '.number_format_i18n($options['target_bytes']).' octets').'</p>';
                    echo '<p>'.esc_html(!empty($options['warn_visual'])?'La palette et le redimensionnement peuvent altérer les détails et les contours. Comparez les deux images avant d’appliquer.':'Proposition avec perte.').'</p>';
                    if(isset($v['preparation']['lossless_bytes'])){echo '<p>Essai sans perte : '.esc_html(number_format_i18n($v['preparation']['lossless_bytes'])).' octets, au-dessus de la cible.</p>';}
                    if(isset($q['alpha_max_8bit'])&&empty($q['opaque'])){echo '<p>Écart alpha maximum à la taille proposée : '.esc_html($q['alpha_max_8bit']).' / 255.</p>';}
                }
                if(isset($q['psnr'])){echo '<p>Fidélité mesurée (PSNR) : '.esc_html(number_format_i18n($q['psnr'],1)).' dB.</p>';}
                elseif(isset($q['mse'])&&(float)$q['mse']===0.0){echo '<p>Aucun écart mesuré sur les deux fonds à la taille de comparaison.</p>';}
                if(($q['alpha0_mask_exact']??false)===true&&!($q['opaque']??true)){echo '<p>Les zones entièrement transparentes sont conservées.</p>';}
                if(empty($q['opaque'])){echo '<details><summary>Transparence : original et proposition sur fond sombre</summary><div class="pixel-preview-pair"><figure class="pixel-dark"><figcaption>Original</figcaption><img alt="Contours de l’original sur fond sombre" src="'.esc_url(wp_get_attachment_url($id)).'"></figure><figure class="pixel-dark"><figcaption>Proposition</figcaption><img alt="Contours de la proposition sur fond sombre" src="'.$preview.'"></figure></div></details>';}
                if(!empty($v['error'])){echo '<p role="status">'.esc_html(self::message($v['error'])).'</p>';}
                self::form($id,'confirm','Appliquer',true,$d['sha256']??'');self::form($id,'cancel','Annuler');
            }elseif($state==='applied'){
                echo '<p><strong>Optimisation terminée.</strong> '.esc_html(number_format_i18n($newBytes)).' octets · '.esc_html($oldBytes?number_format_i18n(100*(1-$newBytes/$oldBytes),2):'0').' % de gain.</p><p>'.count($meta['sizes']??array()).' tailles WordPress renseignées ; fichiers et dimensions vérifiés par la transaction.</p>';
                echo '<div class="pixel-preview-pair">';
                if(WP_Seed_Pixel_PNG_Import::automatic($v)&&!empty($before['relative'])){
                    $original=trailingslashit(wp_get_upload_dir()['baseurl']).implode('/',array_map('rawurlencode',explode('/',$before['relative'])));
                    echo '<figure><figcaption>Original</figcaption><img alt="PNG original" src="'.esc_url($original).'"></figure>';
                }
                echo '<figure><figcaption>Résultat</figcaption><img alt="PNG optimisé" src="'.esc_url(wp_get_attachment_url($id)).'"></figure></div>';
                if(self::recovery($id,$v)){echo '<p>Une récupération est disponible selon la politique figée pour cette opération.</p>';self::form($id,'restore','Restaurer l’original');}else{echo '<p>Aucune restauration disponible pour cette opération.</p>';}
            }elseif($state==='restored'){echo '<p>Original et dérivés restaurés. Aucun fichier de récupération n’a été purgé.</p>';}
            elseif($state==='cancelled'){echo '<p>Optimisation annulée. L’original est conservé.</p>';}
            elseif($state==='unchanged'){echo '<p>Aucun gain suffisant : l’original reste inchangé.</p>';}
            elseif(in_array($state,array('admitting','approved'),true)){echo '<p role="status">L’opération est en cours ou attend une reprise sécurisée. Rechargez cette fiche pour consulter son état.</p>';}
            else{echo '<p role="alert">'.esc_html(self::message($v['error']??'REPLACEMENT_REVIEW')).'</p>';if(empty($v['replacement_job'])){if(!WP_Seed_Pixel_PNG_Import::automatic($v)){self::form($id,'prepare','Analyser et optimiser',true);}self::form($id,'cancel','Annuler');}}
            if (in_array($state,array('unchanged','awaiting_confirmation','applied'),true)&&!empty($v['preparation']['target_exceeded'])) {
                echo '<p>Plafond de poids dépassé : la fidélité stricte conserve les pixels et les dimensions.</p>';
            }
            echo '<details class="pixel-advanced"><summary>Détails techniques et reprise</summary><pre>'.esc_html(wp_json_encode(array('state'=>$state,'code'=>$v['error']??null,'attachment_id'=>$id,'job_id'=>$v['replacement_job']??0,'source_sha256'=>$v['source_sha256']??'','sizes'=>$meta['sizes']??array()),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre>';
            if($state==='admitting'){self::form($id,'reconcile','Vérifier l’opération interrompue');}
            elseif($state==='approved'){self::form($id,'step','Reprendre l’opération');}
            elseif($state==='review'&&!empty($v['replacement_job'])&&self::recovery($id,$v)){self::form($id,'restore','Restaurer l’original');}
            echo '</details></section>';
        }
        echo '</div>';
    }
}
