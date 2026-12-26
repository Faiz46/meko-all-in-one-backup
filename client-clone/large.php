<?php
namespace ClientClone;
defined('ABSPATH') || exit;

const BLOCK = 8388608;
const RESERVE = 268435456;

function room($path,$bytes){
    $free=disk_free_space($path);
    ensure($free!==false && $free>$bytes+RESERVE,'Insufficient space. Need '.size_format($bytes+RESERVE).' free on the work volume.');
}
function put_atomic($path,$bytes){
    ensure(file_put_contents($path.'.tmp',$bytes)===strlen($bytes) && rename($path.'.tmp',$path));
}
function seal($data,$secret){
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return $nonce.sodium_crypto_secretbox($data,$nonce,$secret);
}
function unseal($data,$secret){
    ensure(is_string($data) && strlen($data)>=40,'Incomplete encrypted record.');
    $result=sodium_crypto_secretbox_open(substr($data,24),substr($data,0,24),$secret);
    ensure($result!==false,'Incorrect password or damaged archive.');
    return $result;
}
function large_secret($key,$salt){
    ensure(strlen($salt)===16,'Missing archive salt.');
    return sodium_crypto_pwhash(32,$key,$salt,2,67108864,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
}
function catalog($exclude){
    $files=[];
    $total=$allocated=0;
    foreach(['plugins','themes','uploads'] as $top){
        $base=WP_CONTENT_DIR.'/'.$top;
        ensure(!is_link($base),'Symlinks are unsupported.');
        if(!is_dir($base)) continue;
        $tree=new \RecursiveDirectoryIterator($base,\FilesystemIterator::SKIP_DOTS);
        $filter=new \RecursiveCallbackFilterIterator($tree,function($entry)use($exclude){
            $name=substr($entry->getPathname(),strlen(WP_CONTENT_DIR)+1);
            if($name==='plugins/client-clone' || in_array($name,$exclude,true)) return false;
            ensure(!$entry->isLink(),'Symlinks are unsupported.');
            return true;
        });
        foreach(new \RecursiveIteratorIterator($filter) as $file){
            ensure($file->isFile() && $file->isReadable(),'Unreadable or special file.');
            $name=substr($file->getPathname(),strlen(WP_CONTENT_DIR)+1);
            $s=stat($file->getPathname());
            $files[$name]=[$s['size'],$s['mtime'],$s['ctime'],$s['ino']];
            $total+=$s['size'];
            $allocated+=min($s['size'],max(0,$s['blocks']*512));
        }
    }
    ksort($files);
    return [$files,$total,$allocated];
}
// Treat all files as one logical stream, so tiny assets share a block.
function layout($files){
    $pieces=[]; $used=0;
    foreach($files as $rel=>$info){
        ensure(preg_match('~^(plugins|themes|uploads)/~D',$rel) && !str_contains($rel,'\\') && !in_array('..',explode('/',$rel),true) && !str_contains($rel,"\0"),'Illegal path.');
        $size=$info[0]; $off=0;
        do{
            $len=min(BLOCK-$used,$size-$off);
            $pieces[]=[$rel,$off,$len,$size];
            $off+=$len; $used+=$len;
            if($used===BLOCK){yield $pieces; $pieces=[]; $used=0;}
        }while($off<$size);
    }
    if($pieces) yield $pieces;
}
function read_pieces($root,$pieces){
    $data='';
    foreach($pieces as [$name,$off,$len,$size]){
        $path=$root.'/'.$name;
        if(!is_file($path) || filesize($path)!==$size) return null;
        if($len){
            $part=file_get_contents($path,false,null,$off,$len);
            if($part===false || strlen($part)!==$len) return null;
            $data.=$part;
        }
    }
    return $data;
}
function write_pieces($root,$pieces,$data){
    $pos=0;
    foreach($pieces as [$name,$off,$len,$size]){
        $path=$root.'/'.$name;
        if(!is_dir(dirname($path))) ensure(mkdir(dirname($path),0755,true));
        $file=fopen($path,'c+b');
        ensure($file && ftruncate($file,$size) && fseek($file,$off)===0);
        $part=substr($data,$pos,$len);
        if($len && $part!==str_repeat("\0",$len)){
            ensure(fwrite($file,$part)===$len);
        }
        ensure(fclose($file));
        $pos+=$len;
    }
    ensure($pos===strlen($data),'Block size mismatch.');
}
function report_block($job,$phase,$done,$total,$start,$processed){
    $speed=$processed/max(.001,microtime(true)-$start);
    $stats=sprintf('%s %.2f%% | %d / %d bytes | %.1f MiB/s | ETA %.0fs | peak %.1f MiB',
        $phase,100*$done/max(1,$total),$done,$total,$speed/1048576,($total-$done)/max(1,$speed),memory_get_peak_usage(true)/1048576);
    put_atomic("$job/status",$stats);
    \WP_CLI::line($stats);
}
function large_export($job,$key,$opts){
    $exclude=isset($opts['exclude'])?explode(',',$opts['exclude']):[];
    foreach($exclude as $name) ensure(str_starts_with($name,'uploads/') && !str_contains($name,'..'),'Exclusions must be exact paths beneath uploads/.');
    [$files,$total,$allocated]=catalog($exclude);
    $plan=hash('sha256',serialize([ABSPATH,get_option('home'),$exclude,$files]));
    $out=$job.'.cc11.zip';
    ensure(!file_exists($out),'Completed output exists. Use another job name.');
    if(!file_exists("$job/salt")) put_atomic("$job/salt",random_bytes(16));
    $salt=file_get_contents("$job/salt");
    $secret=large_secret($key,$salt);
    if(file_exists("$job/plan")){
        ensure(unseal(file_get_contents("$job/plan"),$secret)===$plan,'Source files changed. Start a new job.');
    }else put_atomic("$job/plan",seal($plan,$secret));
    $estimate=isset($opts['sparse'])?$allocated:$total;
    $existing=0;
    foreach(glob("$job/b-*") as $part) $existing+=filesize($part);
    room($job,max(0,2*$estimate-$existing));
    if(!is_file("$job/database")){
        \WP_CLI::line('Streaming database snapshot');
        $scratch="$job/db-work";
        if(is_dir($scratch)) clean($scratch);
        ensure(mkdir($scratch,0700));
        pack_site("$scratch/db.zip",$key,$scratch,true);
        ensure(rename("$scratch/db.zip","$job/database"));
        clean($scratch);
    }
    $blocks=[]; $done=$processed=0; $start=microtime(true);
    foreach(layout($files) as $i=>$pieces){
        $path="$job/b-$i";
        $data=read_pieces(WP_CONTENT_DIR,$pieces);
        ensure(is_string($data),'Source changed during export.');
        $len=strlen($data);
        $hash=bin2hex(sodium_crypto_generichash($data));
        if(is_file($path)){
            $old=unseal(file_get_contents($path),$secret);
            ensure(substr($old,0,64)===$hash,'Checkpoint mismatch. Restart with a new job.');
            unset($old);
        }else{
            room($job,BLOCK*2);
            $packed=$data===str_repeat("\0",$len)?'Z':'D'.$data;
            put_atomic($path,seal($hash.$packed,$secret));
            unset($packed);
        }
        $blocks[]=[$len,$hash];
        $done+=$len; $processed+=$len;
        report_block($job,'Export',$done,$total,$start,$processed);
        unset($data);
    }
    clearstatcache();
    ensure(catalog($exclude)[0]===$files,'Source changed. Restart with a new job.');
    $dbhash=hash_file('sha256',"$job/database");
    $manifest=seal(json_encode(compact('files','total','blocks','dbhash','allocated','exclude'),JSON_THROW_ON_ERROR),$secret);
    $size=filesize("$job/database")+strlen($manifest);
    foreach($blocks as $i=>$_) $size+=filesize("$job/b-$i");
    room($job,$size);
    \WP_CLI::line('Assembling ZIP64-capable archive');
    $zip=new \ZipArchive;
    ensure($zip->open("$job/build",\ZipArchive::CREATE|\ZipArchive::OVERWRITE)===true);
    ensure($zip->addFromString('salt',$salt) && $zip->addFromString('manifest',$manifest));
    foreach(['database',...array_map(fn($i)=>"b-$i",array_keys($blocks))] as $entry){
        ensure($zip->addFile("$job/$entry",$entry) && $zip->setCompressionName($entry,\ZipArchive::CM_STORE));
    }
    ensure($zip->close() && rename("$job/build",$out));
    clean($job);
    \WP_CLI::success($out);
}
function large_run($args,$opts,$import){
    supported();
    ensure(PHP_INT_SIZE===8 && extension_loaded('sodium'),'Requires 64-bit PHP and sodium.');
    $name=$opts['job']??'';
    ensure(preg_match('/^[a-zA-Z0-9_-]{1,48}$/D',$name),'Specify --job=NAME.');
    $key=rtrim(fgets(STDIN),"\r\n");
    ensure(strlen($key)>=16,'Supply a 16+ character password on standard input.');
    $base=vault();
    $lock=fopen("$base/transfer.lock",'c');
    ensure($lock && flock($lock,LOCK_EX|LOCK_NB),'Another migration is running.');
    $job=$base.($import?'/restore-':'/export-').$name;
    ensure(is_dir($job)||mkdir($job,0700));
    try{
        if($import) large_restore($job,$key,$args,$opts);
        else large_export($job,$key,$opts);
    }finally{fclose($lock);}
}
\WP_CLI::add_command('client-clone large-export',fn($args,$opts)=>large_run($args,$opts,false));
\WP_CLI::add_command('client-clone large-restore',fn($args,$opts)=>large_run($args,$opts,true));

function large_restore($job,$key,$args,$opts){
    ensure(wp_get_environment_type()==='staging' && isset($opts['isolated']),'Use --isolated only on a protected staging destination.');
    ensure(!is_file("$job/committing"),'An earlier cutover was interrupted. Inspect staging and restore the host snapshot before starting again.');
    ensure(!file_exists(WPMU_PLUGIN_DIR.'/client-clone-staging.php'),'Use a fresh staging destination.');
    ensure(stat($job)['dev']===stat(WP_CONTENT_DIR)['dev'],'Work and content directories must share a filesystem.');
    $zip=new \ZipArchive;
    ensure(isset($args[0]) && $zip->open($args[0],\ZipArchive::RDONLY)===true,'Provide a readable .cc11.zip archive.');
    $secret=large_secret($key,$zip->getFromName('salt'));
    $raw=unseal($zip->getFromName('manifest'),$secret);
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $id=hash('sha256',$raw);
    unset($raw);
    if(file_exists("$job/id")) ensure(file_get_contents("$job/id")===$id,'Job already belongs to another backup.');
    else put_atomic("$job/id",$id);
    $root="$job/new";
    foreach(['uploads','plugins','themes'] as $folder){
        ensure(is_dir("$root/$folder") || mkdir("$root/$folder",0755,true));
    }
    $estimate=isset($opts['sparse'])?$m['allocated']:$m['total'];
    $existing=0;
    foreach($m['files'] as $rel=>$info){
        if(is_file("$root/$rel")) $existing+=stat("$root/$rel")['blocks']*512;
    }
    room($job,max(0,$estimate-$existing)+$zip->statName('database')['size']);
    $db="$job/database";
    if(!is_file($db) || hash_file('sha256',$db)!==$m['dbhash']){
        $stream=$zip->getStream('database');
        ensure($stream && file_put_contents($db,$stream)!==false && fclose($stream));
        ensure(hash_file('sha256',$db)===$m['dbhash'],'Database integrity check failed.');
    }
    $done=0; $start=microtime(true);
    $checkpoint=is_file("$job/next")?(int)file_get_contents("$job/next"):0;
    foreach(layout($m['files']) as $i=>$pieces){
        [$len,$hash]=$m['blocks'][$i];
        if($i<$checkpoint){
            $bytes=read_pieces($root,$pieces);
            ensure(is_string($bytes) && bin2hex(sodium_crypto_generichash($bytes))===$hash,'Restored checkpoint is damaged. Use a new job.');
            unset($bytes);
        }else{
            room($job,BLOCK);
            $record=unseal($zip->getFromName("b-$i"),$secret);
            ensure(substr($record,0,64)===$hash && $len<=BLOCK,'Invalid block.');
            $data=$record[64]==='Z'?str_repeat("\0",$len):substr($record,65);
            unset($record);
            ensure(strlen($data)===$len && bin2hex(sodium_crypto_generichash($data))===$hash,'Payload checksum failed.');
            write_pieces($root,$pieces,$data);
            clearstatcache();
            ensure(read_pieces($root,$pieces)===$data,'File read-back failed.');
            unset($data);
            put_atomic("$job/next",(string)($i+1));
        }
        $done+=$len;
        report_block($job,'Restore',$done,$m['total'],$start,$done);
    }
    ensure($done===$m['total'],'Byte count mismatch.');
    $zip->close();
    \WP_CLI::line('Applying database and switching staging folders');
    put_atomic("$job/committing",'1');
    try{
        restore($db,$key,$job,true);
    }catch(\Throwable $e){
        throw new \RuntimeException('Cutover failed. Inspect database and staging before retrying. '.$e->getMessage());
    }
    clean($job);
    \WP_CLI::success('Staging restored. Check the site and save permalinks.');
}
