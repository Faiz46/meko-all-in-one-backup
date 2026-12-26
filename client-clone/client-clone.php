<?php
/*
Plugin Name: Client Clone
Description: Private single-site transfers from WordPress to staging. Open Tools → Client Clone.
Version: 0.1.0
Requires PHP: 8.1
Update URI: false
License: GPL-2.0-or-later
*/
namespace ClientClone;
defined('ABSPATH') || exit;

function ensure($ok, $msg='Transfer failed. Check free space and permissions.') {
    if (!$ok) throw new \RuntimeException($msg);
}
function query($sql) {
    global $wpdb;
    ensure($wpdb->query($sql)!==false,'Database operation failed. Check permissions, schema and server compatibility.');
    return $wpdb->last_result;
}
function tables() {
    global $wpdb;
    $out=[];
    foreach(query('SHOW FULL TABLES') as $row){
        [$name,$type]=array_values((array)$row);
        if(!str_starts_with($name,$wpdb->prefix)) continue;
        ensure($type==='BASE TABLE' && preg_match('/^\w+$/D',$name),'Unsupported view or table name.');
        $out[]=$name;
    }
    return $out;
}
function pack_site($path,$key,$dir){
    global $wpdb,$wp_version;
    $zip=new \ZipArchive;
    ensure($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)===true);
    $meta=['version'=>$wp_version,'prefix'=>$wpdb->prefix,'url'=>get_option('home'),'root'=>ABSPATH,'tables'=>[],'files'=>[]];
    query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    try {
        foreach(tables() as $name){
            $schema=array_values((array)query("SHOW CREATE TABLE `$name`")[0])[1];
            ensure(!preg_match('/FOREIGN KEY|GENERATED ALWAYS|DATA DIRECTORY|INDEX DIRECTORY/i',$schema),'Unsupported table features in '.$name);
            $out=fopen("$dir/$name.rows",'wb');
            $count=0;
            do {
                $rows=query("SELECT * FROM `$name` LIMIT $count,200");
                foreach($rows as $row){
                    $line=base64_encode(serialize((array)$row))."\n";
                    ensure(fwrite($out,$line)===strlen($line));
                    $count++;
                }
            } while(count($rows)===200);
            ensure(fclose($out));
            $meta['tables'][$name]=[$schema,$count];
            ensure($zip->addFile("$dir/$name.rows","db/$name"));
        }
    } finally { query('ROLLBACK'); }
    foreach(['plugins','themes','uploads'] as $folder){
        $base=WP_CONTENT_DIR.'/'.$folder;
        if(!is_dir($base)) continue;
        ensure(!is_link($base),'Linked folders are unsupported.');
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base,\FilesystemIterator::SKIP_DOTS)) as $file){
            ensure(!$file->isLink(),'Linked files are unsupported.');
            $rel=substr($file->getPathname(),strlen(WP_CONTENT_DIR)+1);
            if(str_starts_with($rel,'plugins/client-clone/')) continue;
            $hash=hash_file('sha256',$file->getPathname());
            ensure($hash && $zip->addFile($file->getPathname(),'content/'.$rel));
            $meta['files'][$rel]=$hash;
        }
    }
    ensure($zip->addFromString('client-clone.json',json_encode($meta,JSON_THROW_ON_ERROR)));
    for($i=0;$i<$zip->numFiles;$i++) ensure($zip->setEncryptionIndex($i,\ZipArchive::EM_AES_256,$key));
    ensure($zip->close(),'Archive creation failed. Check disk space and changing files.');
}
function rewrite($v,$map,$depth=0){
    ensure($depth<64,'Unsupported nested data.');
    if(is_array($v)){
        $result=[];
        foreach($v as $k=>$item) $result[is_string($k)?strtr($k,$map):$k]=rewrite($item,$map,$depth+1);
        return $result;
    }
    if(!is_string($v) || strtr($v,$map)===$v) return $v;
    if(is_serialized($v)){
        $data=@unserialize($v,['allowed_classes'=>false]);
        ensure($data!==false && !preg_match('/(?:^|[;{}])(?:O|C|R|r):\d+:/',$v),'Serialized object or reference needs manual migration.');
        return serialize(rewrite($data,$map,$depth+1));
    }
    return strtr($v,$map);
}
function restore($path,$key,$dir){
    global $wpdb,$wp_version;
    ensure(wp_get_environment_type()==='staging','Destination must be marked staging.');
    $zip=new \ZipArchive;
    ensure($zip->open($path)===true && $zip->setPassword($key),'Cannot open archive.');
    $raw=$zip->getFromName('client-clone.json');
    ensure($raw,'Wrong password or invalid backup.');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $url=get_option('home');
    ensure($m['url'] && $m['url']!==$url && $m['prefix']===$wpdb->prefix && $m['version']===$wp_version,'Use a different URL, matching WordPress version and matching table prefix.');
    $map=[$m['url']=>$url,str_replace('/','\\/',$m['url'])=>str_replace('/','\\/',$url),$m['root']=>ABSPATH];
    $existing=tables();
    ensure(!array_diff($existing,array_keys($m['tables'])),'Use a clean staging install without extra tables.');
    $folders=['plugins','themes','uploads'];
    foreach($folders as $f) ensure(mkdir("$dir/new/$f",0755,true));
    foreach($m['files'] as $rel=>$hash){
        ensure(preg_match('~^(plugins|themes|uploads)/~',$rel) && !str_contains($rel,'\\') && !in_array('..',explode('/',$rel),true) && !str_contains($rel,"\0"),'Invalid archive path.');
        $dest="$dir/new/$rel";
        if(!is_dir(dirname($dest))) ensure(mkdir(dirname($dest),0755,true));
        $in=$zip->getStream('content/'.$rel);
        ensure($in && ($out=fopen($dest,'xb')));
        ensure(stream_copy_to_stream($in,$out)!==false && fclose($out) && fclose($in) && hash_file('sha256',$dest)===$hash,'File verification failed.');
    }
    ensure(mkdir("$dir/new/plugins/client-clone") && copy(__FILE__,"$dir/new/plugins/client-clone/client-clone.php"));
    $tag=bin2hex(random_bytes(6));
    $created=$old=$moves=$swap=[];
    try {
        foreach($m['tables'] as $name=>[$schema,$count]){
            ensure(preg_match('/^\w+$/D',$name) && str_starts_with($name,$wpdb->prefix) && str_starts_with($schema,"CREATE TABLE `$name` ("),'Unexpected table definition.');
            $tmp='cc_'.$tag.'_'.count($created);
            query("CREATE TABLE `$tmp`".substr($schema,strlen("CREATE TABLE `$name`")));
            $created[]=$tmp;
            $in=$zip->getStream("db/$name");
            ensure($in);
            $n=0;
            while(($line=fgets($in))!==false){
                $row=unserialize(base64_decode($line,true),['allowed_classes'=>false]);
                ensure(is_array($row));
                $values=[];
                foreach($row as $col=>$v){
                    if($name===$wpdb->options && $col==='option_value'){
                        if($row['option_name']==='blog_public') $v='0';
                        if($row['option_name']==='rewrite_rules') $v='';
                    }
                    $values[]=$v===null?'NULL':"X'".bin2hex(rewrite($v,$map))."'";
                }
                query("INSERT INTO `$tmp` VALUES (".implode(',',$values).")");
                $n++;
            }
            ensure(fclose($in) && $n===$count,'Row count mismatch.');
            if(in_array($name,$existing,true)){
                $backup=$tmp.'_old';
                $swap[]="`$name` TO `$backup`";
                $old[]=$backup;
            }
            $swap[]="`$tmp` TO `$name`";
        }
        $mu=WPMU_PLUGIN_DIR;
        ensure(is_dir($mu)||mkdir($mu));
        $guard=$mu.'/client-clone-staging.php';
        ensure(!file_exists($guard),'Existing staging guard found. Use a fresh destination.');
        ensure(file_put_contents($guard, <<<'GUARD'
<?php
if(wp_get_environment_type()==='staging'){
    add_filter('pre_wp_mail','__return_false',PHP_INT_MAX);
    add_filter('pre_option_blog_public','__return_zero');
    add_filter('woocommerce_available_payment_gateways','__return_empty_array',PHP_INT_MAX);
    add_filter('pre_http_request',function(){return new WP_Error('staging','Outbound requests disabled.');},PHP_INT_MAX);
}
GUARD
        ));
        foreach($folders as $f){
            $target=WP_CONTENT_DIR.'/'.$f;
            ensure(!is_link($target));
            if(is_dir($target)){
                ensure(rename($target,"$dir/old-$f"));
                $moves[]=["$dir/old-$f",$target];
            }
            ensure(rename("$dir/new/$f",$target));
            $moves[]=[$target,"$dir/new/$f"];
        }
        query('RENAME TABLE '.implode(',',$swap));
    } catch(\Throwable $e){
        foreach(array_reverse($moves) as [$from,$to]) ensure(rename($from,$to),'Folder recovery failed. Restore your host snapshot.');
        foreach($created as $t) $wpdb->query("DROP TABLE IF EXISTS `$t`");
        throw $e;
    }
    foreach($old as $t) $wpdb->query("DROP TABLE `$t`");
    wp_cache_flush();
}

function supported(){
    ensure(current_user_can('manage_options') && current_user_can('install_plugins') && !is_multisite(),'Single-site administrator access required.');
    ensure(class_exists('ZipArchive') && \ZipArchive::isEncryptionMethodSupported(\ZipArchive::EM_AES_256),'Enable PHP ZIP with AES-256 support.');
    ensure(!wp_using_ext_object_cache() && get_option('siteurl')===get_option('home') && WP_PLUGIN_DIR===WP_CONTENT_DIR.'/plugins' && basename(__DIR__)==='client-clone','Use standard paths, matching Home and Site URLs and no persistent object cache.');
}
function clean($dir){
    if(!is_dir($dir)) return;
    foreach(new \FilesystemIterator($dir) as $item){
        $p=$item->getPathname();
        if(!$item->isLink() && $item->isDir()) clean($p);
        else @unlink($p);
    }
    @rmdir($dir);
}
add_action('admin_menu',function(){
    add_management_page('Client Clone','Client Clone','manage_options','client-clone',function(){
        echo '<div class="wrap"><h1>Client Clone</h1><p>'.esc_html(home_url().' · '.wp_get_environment_type().' · Upload limit '.size_format(wp_max_upload_size())).'</p>';
        try { supported(); } catch(\Throwable $e){ echo esc_html($e->getMessage()); return; }
        foreach(['export','import'] as $mode){
            echo '<form class="card" method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><h2>'.($mode==='export'?'Export a site':'Restore to staging').'</h2>';
            if($mode==='import' && wp_get_environment_type()!=='staging'){
                echo '<p>Restore is locked. Set WP_ENVIRONMENT_TYPE to staging on a fresh, isolated destination.</p></form>';
                continue;
            }
            wp_nonce_field('client_clone_'.$mode);
            echo '<input type="hidden" name="action" value="client_clone"><input type="hidden" name="mode" value="'.$mode.'">';
            if($mode==='export') echo '<p>Includes prefixed tables, plugins, themes and uploads. Save a unique random password in your password manager.</p>';
            else echo '<p>Only use your own trusted Client Clone archive. This replaces staging files and accounts with the source copy.</p><input required type="file" name="backup" accept=".zip"><p><label><input required type="checkbox" name="confirm" value="yes"> I have isolated staging, blocked external traffic and taken a host snapshot.</label></p>';
            echo '<p><label>Archive password (16+ characters)<br><input required type="password" autocomplete="new-password" minlength="16" name="key" class="regular-text"></label></p>';
            submit_button($mode==='export'?'Download backup':'Replace staging site');
            echo '</form>';
        }
        echo '</div>';
    });
});
add_action('admin_post_client_clone',function(){
    $message='Transfer failed.';
    try {
        supported();
        $mode=$_POST['mode']??'';
        ensure(in_array($mode,['export','import'],true),'Invalid request or upload too large.');
        check_admin_referer('client_clone_'.$mode);
        $key=wp_unslash($_POST['key']??'');
        ensure(strlen($key)>=16,'Enter at least 16 characters.');
        $dir=sys_get_temp_dir().'/client-clone-'.bin2hex(random_bytes(16));
        ensure(mkdir($dir,0700));
        register_shutdown_function(__NAMESPACE__.'\\clean',$dir);
        @set_time_limit(0);
        if($mode==='export'){
            $path="$dir/site.zip";
            pack_site($path,$key,$dir);
            while(ob_get_level() && @ob_end_clean()){}
            nocache_headers();
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="client-clone-'.gmdate('Ymd-His').'.zip"');
            header('Content-Length: '.filesize($path));
            readfile($path);
            exit;
        }
        ensure(($_POST['confirm']??'')==='yes' && is_uploaded_file($_FILES['backup']['tmp_name']??''),'Check the confirmation and PHP upload limits.');
        restore($_FILES['backup']['tmp_name'],$key,$dir);
        wp_clear_auth_cookie();
        $message='Restored. Sign in using the source administrator account and save Settings → Permalinks.';
    } catch(\Throwable $e){
        $message=$e instanceof \RuntimeException?$e->getMessage():'Transfer interrupted. Check the server logs and staging snapshot.';
    }
    wp_die(esc_html($message),'Client Clone',['response'=>isset($e)?400:200]);
});
