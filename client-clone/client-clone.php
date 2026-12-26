<?php
/*
Plugin Name: Meko All-in-One Backup
Description: Private single-site transfers from WordPress to staging. Open Tools → Meko All-in-One Backup.
Version: 1.1.0-rc2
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
function pack_site($path,$key,$dir,$dbOnly=false){
    global $wpdb,$wp_version;
    $zip=new \ZipArchive;
    ensure($zip->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)===true);
    $meta=['version'=>$wp_version,'prefix'=>$wpdb->prefix,'url'=>get_option('home'),'root'=>ABSPATH,'tables'=>[],'files'=>[]];
    ensure(!query('SHOW TRIGGERS'),'Triggers are unsupported.');
    query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    try {
        foreach(tables() as $name){
            $schema=array_values((array)query("SHOW CREATE TABLE `$name`")[0])[1];
            ensure(!preg_match('/FOREIGN KEY|GENERATED ALWAYS|DATA DIRECTORY|INDEX DIRECTORY/i',$schema),'Unsupported table features in '.$name);
            $out=fopen("$dir/$name.rows",'wb');
            $count=0;
            $digest=hash_init('sha256');
            $connection=$wpdb->dbh;
            ensure($connection instanceof \mysqli,'A standard mysqli connection is required.');
            $rows=$connection->query("SELECT * FROM `$name`",MYSQLI_USE_RESULT);
            ensure($rows instanceof \mysqli_result,'Unable to stream table.');
            try {
                while($row=$rows->fetch_assoc()){
                    $line=base64_encode(serialize((array)$row))."\n";
                    ensure(fwrite($out,$line)===strlen($line));
                    hash_update($digest,$line);
                    $count++;
                }
                ensure(!$connection->errno,'Database stream interrupted.');
            } finally { $rows->free(); }
            ensure(fclose($out));
            $meta['tables'][$name]=[$schema,$count,hash_final($digest)];
            ensure($zip->addFile("$dir/$name.rows","db/$name"));
        }
    } finally { query('ROLLBACK'); }
    if(!$dbOnly) foreach(['plugins','themes','uploads'] as $folder){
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
function restore($path,$key,$dir,$prepared=false){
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
    ensure(!query('SHOW TRIGGERS'),'Triggers are unsupported.');
    ensure(!array_diff($wpdb->tables('all'),array_keys($m['tables'])),'Core tables missing.');
    $existing=tables();
    ensure(!array_diff($existing,array_keys($m['tables'])),'Use a clean staging install without extra tables.');
    $folders=['plugins','themes','uploads'];
    if(!$prepared) foreach($folders as $f) ensure(mkdir("$dir/new/$f",0755,true));
    foreach($m['files'] as $rel=>$hash){
        ensure(preg_match('~^(plugins|themes|uploads)/~',$rel) && !str_contains($rel,'\\') && !in_array('..',explode('/',$rel),true) && !str_contains($rel,"\0"),'Invalid archive path.');
        $dest="$dir/new/$rel";
        if(!is_dir(dirname($dest))) ensure(mkdir(dirname($dest),0755,true));
        $in=$zip->getStream('content/'.$rel);
        ensure($in && ($out=fopen($dest,'xb')));
        ensure(stream_copy_to_stream($in,$out)!==false && fclose($out) && fclose($in) && hash_file('sha256',$dest)===$hash,'File verification failed.');
    }
    ensure(is_dir("$dir/new/plugins/client-clone") || mkdir("$dir/new/plugins/client-clone"));
    foreach(['client-clone.php','dashboard.js','large.php'] as $asset)
        ensure(copy(__DIR__.'/'.$asset,"$dir/new/plugins/client-clone/$asset"));
    $tag=bin2hex(random_bytes(6));
    $reverse=[];
    $committed=$installed=false;
    $created=$old=$moves=$swap=[];
    try {
        foreach($m['tables'] as $name=>$definition){
            [$schema,$count]=$definition;
            $digest=hash_init('sha256');
            ensure(preg_match('/^\w+$/D',$name) && str_starts_with($name,$wpdb->prefix) && str_starts_with($schema,"CREATE TABLE `$name` ("),'Unexpected table definition.');
            $tmp='cc_'.$tag.'_'.count($created);
            query("CREATE TABLE `$tmp`".substr($schema,strlen("CREATE TABLE `$name`")));
            $created[]=$tmp;
            $in=$zip->getStream("db/$name");
            ensure($in);
            $n=0;
            $batch=[];
            $bytes=0;
            while(($line=fgets($in))!==false){
                hash_update($digest,$line);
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
                $record='('.implode(',',$values).')';
                $batch[]=$record;
                $bytes+=strlen($record);
                $n++;
                if(count($batch)>=100 || $bytes>=262144 || $n===$count){
                    query("INSERT INTO `$tmp` VALUES ".implode(',',$batch));
                    ensure(!$wpdb->get_var('SHOW COUNT(*) WARNINGS'),'Database reported a conversion warning.');
                    $batch=[];
                    $bytes=0;
                }
            }
            ensure(fclose($in) && $n===$count,'Row count mismatch.');
            if(isset($definition[2])) ensure(hash_equals($definition[2],hash_final($digest)),'Database checksum mismatch.');
            $reverse[]="`$name` TO `$tmp`";
            if(in_array($name,$existing,true)){
                $backup=$tmp.'_old';
                $swap[]="`$name` TO `$backup`";
                $old[]=$backup;
                $reverse[]="`$backup` TO `$name`";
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
        $installed=true;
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
        $committed=true;
        $home=$wpdb->get_var("SELECT option_value FROM `{$wpdb->options}` WHERE option_name='home'");
        $theme=$wpdb->get_var("SELECT option_value FROM `{$wpdb->options}` WHERE option_name='stylesheet'");
        ensure($home===$url && $theme && is_file(WP_CONTENT_DIR."/themes/$theme/style.css"),'Destination URL or theme verification failed. Changes reverted.');
    } catch(\Throwable $e){
        if($committed) query('RENAME TABLE '.implode(',',$reverse));
        if($installed) unlink($guard);
        foreach(array_reverse($moves) as [$from,$to]) ensure(rename($from,$to),'Folder recovery failed. Restore your host snapshot.');
        foreach($created as $t) $wpdb->query("DROP TABLE IF EXISTS `$t`");
        throw $e;
    }
    foreach($old as $t) $wpdb->query("DROP TABLE `$t`");
    $GLOBALS["cc_restore_ok"]=true;
    wp_cache_flush();
}

function supported(){
    ensure(!is_multisite(),'Single-site administrator access required.');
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

function vault(){
    $path=defined('CLIENT_CLONE_DIR')?CLIENT_CLONE_DIR:sys_get_temp_dir().'/cc-'.hash_hmac('sha256',ABSPATH,wp_salt());
    if(!is_dir($path)) ensure(@mkdir($path,0700,true),'Cannot create backup directory.');
    $real=realpath($path);
    ensure($real && !is_link($path) && is_writable($real) && !(fileperms($real)&0077),'Use a private writable backup directory with mode 0700.');
    foreach([ABSPATH,$_SERVER['DOCUMENT_ROOT']??'',WP_CONTENT_DIR] as $root){
        if($root && realpath($root)) ensure(!str_starts_with($real.'/',realpath($root).'/'),'Use a backup directory outside the web root.');
    }
    return $real;
}
function transfer($key,$input=null){
    supported();
    ensure(strlen($key)>=16,'Use at least 16 password characters.');
    $base=vault();
    $lock=fopen("$base/transfer.lock",'c');
    ensure($lock && flock($lock,LOCK_EX|LOCK_NB),'A transfer is running.');
    $id=gmdate('Ymd-His').'-'.bin2hex(random_bytes(6));
    $dir="$base/work-$id";
    ensure(mkdir($dir,0700));
    @set_time_limit(0);
    try {
        if($input){
            restore($input,$key,$dir);
            return 'Restored. Sign in with the source account and save Settings → Permalinks.';
        }
        pack_site("$dir/site.zip",$key,$dir);
        ensure(rename("$dir/site.zip","$base/$id.zip"));
        return "$base/$id.zip";
    } finally {
        if(!glob("$dir/old-*") || !empty($GLOBALS['cc_restore_ok'])) clean($dir);
        fclose($lock);
    }
}
function authorize(){
    ensure(current_user_can('manage_options') && current_user_can('install_plugins') && current_user_can('unfiltered_html'),'Site administrator required.');
}
function backup_path($name){
    ensure(preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}\.zip$/D',$name),'Invalid backup name.');
    $p=vault().'/'.$name;
    ensure(is_file($p) && !is_link($p),'Backup missing.');
    return $p;
}
add_action('admin_post_cc_file',function(){
    try{
        authorize();
        $name=sanitize_file_name($_POST['backup']??'');
        check_admin_referer('cc_file_'.$name);
        $file=backup_path($name);
        if(isset($_POST['delete'])){
            ensure(unlink($file));
            wp_safe_redirect(admin_url('tools.php?page=client-clone'));
            exit;
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="'.$name.'"');
        header('Content-Length: '.filesize($file));
        readfile($file);
        exit;
    }catch(\Throwable $e){wp_die(esc_html($e->getMessage()));}
});
add_action('wp_ajax_cc_job',function(){
    check_ajax_referer('cc_job');
    try{
        authorize();
        supported();
        $op=$_POST['op']??'';
        $key=wp_unslash($_POST['key']??'');
        if($op==='export') wp_send_json_success(basename(transfer($key)));
        ensure(wp_get_environment_type()==='staging','Staging only.');
        $id=$_POST['id']??'';
        ensure(preg_match('/^[a-f0-9]{64}$/D',$id),'Invalid upload ID.');
        $base=vault();
        $path=$base.'/upload-'.get_current_user_id().'-'.$id;
        $fp=fopen($path,'c+b');
        ensure($fp && flock($fp,LOCK_EX|LOCK_NB),'Upload busy.');
        $offset=fstat($fp)['size'];
        if($op==='offset') wp_send_json_success($offset);
        if($op==='chunk'){
            $chunk=$_FILES['chunk']['tmp_name']??'';
            ensure(is_uploaded_file($chunk) && (int)$_POST['offset']===$offset && filesize($chunk)<=1048576,'Upload interrupted. Retry or check server upload limits.');
            ensure(fseek($fp,$offset)===0 && fwrite($fp,file_get_contents($chunk))===filesize($chunk));
            wp_send_json_success(ftell($fp));
        }
        ensure($op==='restore' && ($_POST['confirm']??'')==='yes' && $offset>0 && $offset===(int)$_POST['size'],'Incomplete upload or missing confirmation.');
        $message=transfer($key,$path);
        unlink($path);
        wp_clear_auth_cookie();
        wp_send_json_success($message);
    }catch(\Throwable $e){
        wp_send_json_error($e instanceof \RuntimeException?$e->getMessage():'Operation failed. Check server logs before retrying.');
    }
});
function scheduled(){
    try{
        ensure(defined('CLIENT_CLONE_KEY') && defined('CLIENT_CLONE_DIR'),'Configure a private directory and key.');
        $file=transfer(CLIENT_CLONE_KEY);
        update_option('cc_last_backup',basename($file),false);
    }catch(\Throwable $e){update_option('cc_last_backup','Failed at '.gmdate('c'),false);}
}
add_action('cc_daily','ClientClone\\scheduled');
add_action('init',function(){
    if(defined('CLIENT_CLONE_DAILY') && CLIENT_CLONE_DAILY && wp_get_environment_type()==='production'){
        if(!wp_next_scheduled('cc_daily')) wp_schedule_event(time()+3600,'daily','cc_daily');
    }elseif(wp_next_scheduled('cc_daily')) wp_clear_scheduled_hook('cc_daily');
});
register_deactivation_hook(__FILE__,function(){wp_clear_scheduled_hook('cc_daily');});
if(defined('WP_CLI') && WP_CLI){
    \WP_CLI::add_command('client-clone export',function(){
        \WP_CLI::line(transfer(rtrim(fgets(STDIN),"\r\n")));
    });
    \WP_CLI::add_command('client-clone restore',function($args,$opts){
        ensure(isset($opts['isolated']) && !empty($args[0]) && is_file($args[0]),'Provide an archive and --isolated.');
        \WP_CLI::line(transfer(rtrim(fgets(STDIN),"\r\n"),$args[0]));
    });
}
add_action('admin_menu',function(){
    add_management_page('Meko All-in-One Backup','Meko All-in-One Backup','manage_options','client-clone',function(){
        echo '<div class="wrap" id="cc"><h1>Meko All-in-One Backup <small>1.1 RC2</small></h1>';
        try{authorize();supported();$dir=vault();}
        catch(\Throwable $e){echo '<p>'.esc_html($e->getMessage()).'</p></div>';return;}
        wp_enqueue_script('cc-dashboard',plugins_url('dashboard.js',__FILE__),[],'1.0-rc1',true);
        $stage=wp_get_environment_type()==='staging';
        ?>
        <style>
        #cc{max-width:970px;color:#163548}#cc h1{font-weight:650;margin:22px 0}#cc small{font-size:12px;color:#526776}
        #cc section{background:white;padding:22px;border:1px solid #d4dfe2;border-radius:10px;margin:18px 0}
        #cc h2{margin:0 0 16px}#cc .button-primary{background:#07655c;border-color:#07655c}
        #cc .row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:12px 0}
        #cc progress{width:100%;accent-color:#07655c}#cc output{display:block;font-weight:600;margin-top:10px}
        </style>
        <section><h2><?=esc_html(home_url())?></h2>
        <?=esc_html(ucfirst(wp_get_environment_type()).' · WordPress '.$GLOBALS['wp_version'].' · PHP '.PHP_VERSION.' · '.size_format(disk_free_space($dir)).' free · '.size_format(wp_max_upload_size()).' per request')?>
        <p>ZIP encryption available · Daily backup <?=wp_next_scheduled('cc_daily')?'enabled':'off'?> · Last scheduled result <?=esc_html(get_option('cc_last_backup','none'))?></p>
        </section>
        <section><h2>Large sites · WP-CLI</h2>
        <p>For multi-gigabyte sites, use <code>wp client-clone large-export</code> and <code>wp client-clone large-restore</code> over SSH. Use a private key file and follow the bundled README. Large archives require the CLI restore command.</p>
        </section>
        <section><form id="cc-job" data-nonce="<?=esc_attr(wp_create_nonce('cc_job'))?>">
        <h2><?=$stage?'Transfer site':'Create encrypted backup'?></h2>
        <label>Archive password <input required type="password" name="key" minlength="16" autocomplete="new-password" placeholder="16 characters minimum"></label>
        <button class="button button-primary" value="export">Create backup</button>
        <?php if($stage):?>
        <hr><h3>Replace this staging site</h3>
        <p>Only restore a trusted Meko All-in-One Backup archive. This replaces accounts, plugins, themes, uploads and database tables.</p>
        <div class="row"><input type="file" name="archive" accept=".zip"><button class="button" value="restore">Upload and restore</button></div>
        <label><input type="checkbox" name="isolated"> I took a host snapshot, isolated staging and blocked external traffic.</label>
        <?php else: ?><p>Restore is locked outside staging.</p><?php endif;?>
        <progress hidden></progress><output aria-live="polite"></output></form></section>
        <section><h2>Saved backups</h2>
        <?php $files=array_reverse(glob($dir.'/*.zip'));
        if(!$files) echo '<p>No backups saved yet.</p>';
        foreach($files as $file){
            $name=basename($file);
            if(!preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}\.zip$/D',$name)) continue;
            echo '<form class="row" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('cc_file_'.$name);
            echo '<input type="hidden" name="action" value="cc_file"><input type="hidden" name="backup" value="'.esc_attr($name).'"><code>'.esc_html($name).'</code>'.esc_html(size_format(filesize($file))).'<button class="button">Download</button><button class="button-link-delete" name="delete">Delete</button></form>';
        } ?>
        <p>Store a separate copy off site. Temporary storage can be cleared by your host.</p></section></div>
        <?php
    });
});

if(defined('WP_CLI') && WP_CLI) require_once __DIR__.'/large.php';
