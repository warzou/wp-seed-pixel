<?php
defined('ABSPATH') || exit;

/** Existing WordPress media selector, private review, then existing Pixel jobs. */
final class WP_Seed_Pixel_PNG_Bundle_Admin {
    public static function boot() {
        add_action('admin_menu',static function(){add_media_page('Paquet optimisé','Importer un paquet optimisé','manage_options','pixel-approved-bundle',array(__CLASS__,'render'));});
        add_action('admin_post_pixel_bundle_analyze',array(__CLASS__,'analyze'));
        add_action('admin_post_pixel_bundle_preview',array(__CLASS__,'preview'));
        add_action('wp_ajax_pixel_bundle_install',array(__CLASS__,'install'));
        add_action('admin_enqueue_scripts',static function($hook){if($hook!=='media_page_pixel-approved-bundle'){return;}wp_enqueue_media();wp_enqueue_script('pixel-approved-bundle',plugins_url('../assets/png-bundle.js',__FILE__),array('jquery'),WP_SEED_PIXEL_VERSION,true);});
    }
    private static function url($args=array()){return add_query_arg(array_merge(array('page'=>'pixel-approved-bundle'),$args),admin_url('upload.php'));}
    public static function analyze() {
        if(!current_user_can('manage_options')||!current_user_can('upload_files')){wp_die('Forbidden',403);}check_admin_referer('pixel-bundle-analyze');
        $id=absint($_POST['attachment_id']??0);$file=$_FILES['bundle_file']??array();
        if(($file['error']??-1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])
            ||!preg_match('/\.zip$/iD',$file['name']??'')){$r=new WP_Error('BUNDLE_ARCHIVE_INVALID');}
        else{$r=WP_Seed_Pixel_PNG_Bundle_Archive::analyze($file['tmp_name'],$id);}
        wp_safe_redirect(self::url(is_wp_error($r)?array('code'=>$r->get_error_code()):array('review'=>$r['token'])));exit;
    }
    public static function install() {
        if(!current_user_can('manage_options')){wp_send_json_error(array('code'=>'PERMISSION_DENIED'),403);}check_ajax_referer('pixel-bundle-install','nonce');
        $token=sanitize_text_field($_POST['review']??'');$op=sanitize_key($_POST['operation']??'');
        if($op==='install'){$r=WP_Seed_Pixel_PNG_Bundle_Archive::install($token,sanitize_text_field($_POST['manifest_hash']??''),isset($_POST['lossy']),isset($_POST['metadata']));}
        elseif($op==='progress'){$r=WP_Seed_Pixel_PNG_Bundle_Archive::progress($token);}
        elseif($op==='restore'){$r=WP_Seed_Pixel_PNG_Bundle_Archive::restore($token);}
        else{$r=new WP_Error('INVALID_ACTION');}
        if(is_wp_error($r)){wp_send_json_error(array('code'=>$r->get_error_code(),'message'=>WP_Seed_Pixel_PNG_Import_Admin::message($r->get_error_code())),409);}
        $review=WP_Seed_Pixel_PNG_Bundle_Archive::read($token);$v=is_wp_error($review)?array():get_post_meta($review['attachment_id'],WP_Seed_Pixel_PNG_Import::META,true);
        wp_send_json_success(array('state'=>$v['state']??'review','error'=>$v['error']??null));
    }
    public static function preview() {
        $token=sanitize_text_field($_GET['review']??'');check_admin_referer('pixel-bundle-preview-'.$token);$r=WP_Seed_Pixel_PNG_Bundle_Archive::read($token);
        if(is_wp_error($r)){wp_die('Forbidden',403);}$d=$r['manifest']['files'][$r['before']['relative']];$path=$r['directory'].'/'.$d['file'];$valid=WP_Seed_Pixel_PNG_Bundle::file($path,$d);
        if(is_wp_error($valid)){wp_die('Invalid candidate',409);}nocache_headers();header('Content-Type: image/png');header('X-Content-Type-Options: nosniff');header('Content-Length: '.$d['bytes']);readfile($path);exit;
    }
    public static function render() {
        if(!current_user_can('manage_options')){return;}
        echo '<div class="wrap pixel-bundle"><h1>Importer un paquet optimisé</h1>';
        echo '<style>.pixel-bundle{max-width:1100px}.pixel-bundle section{padding:20px 0;border-bottom:1px solid #c3c4c7}.pixel-bundle input{max-width:100%;box-sizing:border-box}.pixel-bundle p,.pixel-bundle pre{overflow-wrap:anywhere}.pixel-bundle pre{white-space:pre-wrap}.pixel-bundle .previews{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}.pixel-bundle figure{margin:0;background:white;padding:12px}.pixel-bundle img{display:block;max-width:100%;height:auto;max-height:430px;object-fit:contain;margin:auto}.pixel-bundle .dark{background:#202020;color:white}.pixel-bundle .button{white-space:normal;height:auto;min-height:32px}@media(max-width:782px){.pixel-bundle .previews{grid-template-columns:1fr}.pixel-bundle .button{min-height:40px}}</style>';
        if(!WP_Seed_Pixel_PNG_Bundle::enabled()){echo '<p role="alert">L’admission des paquets n’est pas activée pour cet environnement. Aucun traitement lancé.</p></div>';return;}
        if(isset($_GET['code'])){echo '<div class="notice notice-error inline"><p>'.esc_html(self::message(sanitize_key($_GET['code']))).'</p></div>';}
        $token=sanitize_text_field($_GET['review']??'');$r=$token?WP_Seed_Pixel_PNG_Bundle_Archive::read($token):null;
        if(is_wp_error($r)){echo '<p role="alert">'.esc_html(self::message($r->get_error_code())).'</p>';}
        elseif(is_array($r)){
            $id=$r['attachment_id'];$d=$r['manifest']['files'][$r['before']['relative']];$v=get_post_meta($id,WP_Seed_Pixel_PNG_Import::META,true);$state=$v['state']??'verified';
            if(($v['bundle_request_hash']??null)!==$r['manifest_hash']){$state='verified';}
            echo '<section data-bundle-state="'.esc_attr($state).'"><h2>'.esc_html(get_the_title($id)).'</h2><p>Média '.(int)$id.' · '.count($r['manifest']['files']).' fichiers vérifiés · PNG 64 couleurs</p>';
            echo '<table class="widefat striped"><thead><tr><th></th><th>Avant</th><th>Après</th></tr></thead><tbody><tr><th>Dimensions</th><td>'.(int)$r['before']['width'].' × '.(int)$r['before']['height'].'</td><td>'.(int)$d['width'].' × '.(int)$d['height'].'</td></tr><tr><th>Poids du master</th><td>'.esc_html(number_format_i18n($r['before']['bytes'])).' octets</td><td>'.esc_html(number_format_i18n($d['bytes'])).' octets</td></tr></tbody></table>';
            $preview=wp_nonce_url(admin_url('admin-post.php?action=pixel_bundle_preview&review='.$token),'pixel-bundle-preview-'.$token);
            echo '<div class="previews"><figure><figcaption>'.($state==='applied'?'Résultat publié':'Original').'</figcaption><img alt="Média publié" src="'.esc_url(wp_get_attachment_url($id)).'"></figure><figure><figcaption>Paquet approuvé, fond clair</figcaption><img alt="Candidat, fond clair" src="'.esc_url($preview).'"></figure><figure class="dark"><figcaption>Fond sombre</figcaption><img alt="Candidat, fond sombre" src="'.esc_url($preview).'"></figure></div>';
            echo '<form id="pixel-bundle-install" data-state="'.esc_attr($state).'" action="'.esc_url(admin_url('admin-ajax.php')).'" method="post">';wp_nonce_field('pixel-bundle-install','nonce');
            foreach(array('action'=>'pixel_bundle_install','review'=>$token,'manifest_hash'=>$r['manifest_hash']) as $key=>$value){echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';}
            if($state==='verified'){echo '<p><label><input type="checkbox" name="lossy" required> J’accepte la compression avec perte et les dimensions présentées.</label></p><p><label><input type="checkbox" name="metadata" required> J’autorise le retrait des métadonnées facultatives pour ce média.</label></p><button class="button button-primary" name="operation" value="install">Confirmer l’installation</button>';}
            elseif($state==='applied'){echo '<p>Installation terminée. La récupération est conservée selon la politique de cette opération.</p><button class="button" name="operation" value="restore">Restaurer l’original</button>';}
            elseif($state==='restored'){echo '<p>Original et dérivés restaurés.</p>';}
            elseif(in_array($state,array('imported','preparing','awaiting_confirmation','admitting','approved'),true)){echo '<p>Opération interrompue ou préparation en attente.</p><button class="button button-primary" name="operation" value="progress">Reprendre l’installation confirmée</button>';}
            else{echo '<p role="alert">'.esc_html(self::message($v['error']??'REPLACEMENT_REVIEW')).'</p>';}
            echo '<p id="pixel-bundle-status" role="status" aria-live="polite"></p></form><details><summary>Détails avancés</summary><pre>'.esc_html(wp_json_encode(array('state'=>$state,'package_sha256'=>$r['archive_sha256'],'manifest_sha256'=>$r['manifest_hash'],'job'=>$v['replacement_job']??null),JSON_PRETTY_PRINT)).'</pre><p><a href="'.esc_url(admin_url('upload.php?page=pixel-png-import&attachment_id='.$id)).'">Reprise technique Pixel</a></p><p><a href="'.esc_url(admin_url('upload.php?page=wp-seed-pixel')).'">Récupérations et purge contrôlée</a></p></details></section>';
        }
        echo '<section><form action="'.esc_url(admin_url('admin-post.php')).'" method="post" enctype="multipart/form-data">';wp_nonce_field('pixel-bundle-analyze');
        echo '<input type="hidden" name="action" value="pixel_bundle_analyze"><input id="pixel-bundle-media-id" type="hidden" name="attachment_id" required><p><button type="button" id="pixel-bundle-select" class="button">Sélectionner le média cible</button> <span id="pixel-bundle-media-label"></span></p><p><label>Paquet ZIP <input type="file" name="bundle_file" accept=".zip,application/zip" required></label></p><button class="button button-primary">Analyser et vérifier</button></form></section></div>';
    }
    private static function message($code) {
        if($code!=='pixel_locked'){$code=strtoupper($code);}
        if(str_starts_with(strtoupper($code),'BUNDLE_')){return 'Paquet refusé ou analyse expirée. Aucun fichier public remplacé. Code : '.strtoupper($code);}
        return WP_Seed_Pixel_PNG_Import_Admin::message($code);
    }
}
