<?php
/* HLS initial ID3/APIC, read only from an already-prepared private local file.
 * Never touches encrypted, byte-range, fMP4, or unrecognized media payloads. */
require_once dirname(__FILE__).'/mp3_metadata.php';
function dub_radio_cover_prefix($tmp,$root,$key,$parent) {
    if(!preg_match('/^[a-f0-9]{32}$/D',$root) || !preg_match('/^[a-f0-9]{32}-[a-f0-9]{16}$/D',$key)) return '';
    $path=dub_cover_tag_path($tmp,dub_get($parent,'cover_tag','')); if($path==='' || basename($path)!=='cover-'.$root.'.id3') return '';
    $body=@file_get_contents($path);
    if(!is_string($body) || substr($body,0,3)!=='ID3' || strlen($body)>49152+4096) return '';
    $claim=$tmp.'/cover-used-'.$root.'.flag'; $file=@fopen($claim,'x');
    if($file) { @chmod($claim,0600); $ok=fwrite($file,$key)===strlen($key); fclose($file); if(!$ok) { @unlink($claim); return ''; } }
    if(@file_get_contents($claim)!==$key) return '';
    return $body;
}
class DubRadioCoverFilter {
    public $buffer='',$decided=false,$added=0,$provider;
    function __construct($provider) { $this->provider=$provider; }
    function feed($chunk) {
        if($this->decided) return $chunk;
        $this->buffer.=$chunk; $size=strlen($this->buffer);
        $id3=$size>=10 && substr($this->buffer,0,3)==='ID3';
        $aac=$size>=7 && ord($this->buffer[0])===255 && (ord($this->buffer[1])&246)===240;
        $ts=$size>=188 && ord($this->buffer[0])===71;
        if(!$id3 && !$aac && !$ts && $size<188) return '';
        $this->decided=true; $prefix=($id3 || $aac || $ts)?call_user_func($this->provider):'';
        $this->added=strlen($prefix); $output=$prefix.$this->buffer; $this->buffer=''; return $output;
    }
    function finish() { $output=$this->buffer; $this->buffer=''; $this->decided=true; return $output; }
}
