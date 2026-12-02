<?php
/* PHP 5.3. Separate, bounded JPEGs; only the confirmed current lease publishes. */
function dub_external_image_path($tmp,$path) {
    if(!is_string($path) || !preg_match('/^art-[a-f0-9]{32}\.jpg$/D',basename($path)) || is_link($path)) return '';
    $base=realpath($tmp);$file=realpath($path);
    return $base!==false && $file!==false && dirname($file)===$base && is_file($file)?$file:'';
}
function dub_external_image_save($tmp,$id,$picture) {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id) || dub_picture_mime($picture)!=='image/jpeg' || !dub_cover_displayable(dub_picture_info($picture))) return '';
    $path=$tmp.'/art-'.$id.'.jpg';dub_write($path,$picture);return realpath($path);
}
function dub_external_image_collect($tmp) {
    $used=array();
    foreach(array('lease-*.json','audio-ready-*.json') as $pattern) foreach((array)glob($tmp.'/'.$pattern) as $p) {
        $s=dub_read($p);$file=dub_external_image_path($tmp,dub_get($s,'artwork_file',''));if($file!=='')$used[$file]=true;
    }
    foreach((array)glob($tmp.'/art-*.jpg') as $candidate) {
        $file=dub_external_image_path($tmp,$candidate);if($file==='')continue;
        if(!preg_match('/^art-([a-f0-9]{32})\.jpg$/D',basename($file),$m))continue;
        if(!isset($used[$file]) && !is_file($tmp.'/audio-job-'.$m[1].'.json') && filemtime($file)<time()-600)@unlink($file);
    }
}
class DubExternalArtwork {
    public $tmp,$systemTmp;
    function __construct($tmp,$systemTmp=null) {
        $this->tmp=$tmp;
        $this->systemTmp=$systemTmp===null?(string)getenv('FS_PREFIX').'/tmp':$systemTmp;
    }
    function target($name) {return $this->systemTmp.'/'.$name;}
    function state() {return dub_read($this->tmp.'/external-artwork.json');}
    function save($s) {dub_write($this->tmp.'/external-artwork.json',$s);}
    function lock() {
        $f=@fopen($this->tmp.'/external-artwork.lock','c');
        if(!$f || !flock($f,LOCK_EX|LOCK_NB)) {if($f)fclose($f);throw new Exception('external_artwork_busy');}
        return $f;
    }
    function writeTarget($name,$bytes) {
        $path=$this->target($name);if(is_link($path)) throw new Exception('external_artwork_symlink');
        dub_write($path,$bytes);@chmod($path,0644);
    }
    function publish($image,$title,$artist,$generation) {
        $lock=$this->lock();
        try {$this->publishLocked($image,$title,$artist,$generation);}
        catch(Exception $e){flock($lock,LOCK_UN);fclose($lock);throw $e;}
        flock($lock,LOCK_UN);fclose($lock);
    }
    function publishLocked($image,$title,$artist,$generation) {
        clearstatcache();$state=$this->state();$picture=null;
        if($image!=='') {
            $path=dub_external_image_path($this->tmp,$image);
            $picture=$path!==''?@file_get_contents($path):false;
            if(!is_string($picture) || dub_picture_mime($picture)!=='image/jpeg') throw new Exception('external_artwork_invalid');
            if(!dub_cover_displayable(dub_picture_info($picture)))$picture=null;
        }
        $title=str_replace(array("\r","\n"),array(' ',' '),dub_media_text($title,''));
        $artist=str_replace(array("\r","\n"),array(' ',' '),dub_media_text($artist,''));
        $tags='title = '.$title."\nartist = ".$artist."\nalbum = \n";
        $targets=array('audio_player_cover.jpg'=>$picture,'audio_player_tags.properties'=>$tags);
        if(empty($state['active'])) {
            $state=array('active'=>true,'files'=>array());
            foreach($targets as $name=>$bytes) {
                $path=$this->target($name);
                if(is_link($path) || (file_exists($path) && !is_file($path))) throw new Exception('external_artwork_target');
                $exists=is_file($path);$old=$exists?@file_get_contents($path):'';
                if(!is_string($old)) throw new Exception('external_artwork_backup');
                if($exists) dub_write($this->tmp.'/external-backup-'.$name,$old);
                $state['files'][$name]=array('existed'=>$exists,'original_hash'=>hash('sha256',$old));
            }
        }
        $state['generation']=$generation;
        foreach($targets as $name=>$bytes) $state['files'][$name]['expected']=$bytes===null?null:hash('sha256',$bytes);
        // Journal before publication so restart/uninstall can recover a partial write.
        $this->save($state);
        try {
            foreach($targets as $name=>$bytes) {
                if($bytes===null) {if(is_link($this->target($name)))throw new Exception('external_artwork_symlink');if(is_file($this->target($name)) && !@unlink($this->target($name)))throw new Exception('external_artwork_remove');}
                else $this->writeTarget($name,$bytes);
            }
        } catch(Exception $e) {try{$this->restoreLocked();}catch(Exception $ignored){}throw $e;}
        dub_debug('external_cover_published',array('bytes'=>$picture===null?0:strlen($picture)));
    }
    function restore() {
        if(!is_file($this->tmp.'/external-artwork.json')) return;
        $lock=$this->lock();
        try {$this->restoreLocked();} catch(Exception $e){flock($lock,LOCK_UN);fclose($lock);throw $e;}
        flock($lock,LOCK_UN);fclose($lock);
    }
    function restoreLocked() {
        clearstatcache();$state=$this->state();if(empty($state['active']))return;
        foreach(array('audio_player_cover.jpg','audio_player_tags.properties') as $name) {
            $info=dub_get(dub_get($state,'files',array()),$name,array());if(!$info)continue;
            $path=$this->target($name);if(is_link($path))continue;
            $expected=dub_get($info,'expected');
            $ours=$expected===null?!file_exists($path):(is_file($path) && hash_file('sha256',$path)===$expected);
            if(!$ours)continue; // Another player has already replaced the globals.
            if(!empty($info['existed'])) {
                $old=@file_get_contents($this->tmp.'/external-backup-'.$name);
                if(!is_string($old) || hash('sha256',$old)!==$info['original_hash'])throw new Exception('external_artwork_backup');
                $this->writeTarget($name,$old);
            } elseif(is_file($path) && !@unlink($path))throw new Exception('external_artwork_remove');
        }
        $state['active']=false;$this->save($state);dub_debug('external_cover_restored');
    }
}
