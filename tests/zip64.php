<?php
$path=tempnam(sys_get_temp_dir(),'cc64');
try {
    $zip=new ZipArchive;
    if($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new Exception('Open failed');
    for($i=0;$i<65537;$i++){
        if(!$zip->addFromString("b-$i",'')) throw new Exception('Entry failed');
    }
    if(!$zip->close() || $zip->open($path)!==true || $zip->numFiles!==65537 || $zip->getNameIndex(65536)!=='b-65536')
        throw new Exception('ZIP64 read failed');
    $zip->close();
    if(!str_contains(file_get_contents($path),"PK\x06\x06")) throw new Exception('Missing ZIP64 end record');
    echo "ZIP64 directory verified, 65,537 entries\n";
} finally {unlink($path);}
