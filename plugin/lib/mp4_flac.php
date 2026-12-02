<?php
/*
 * Research prototype: lossless FLAC-in-MP4 -> native FLAC, PHP 5.3 compatible.
 * Supports one unencrypted, non-fragmented fLaC audio track with no trimming.
 * Shared validated layout parser for local files and bounded remote range readers.
 * Format references are documented in README_RU.md; no FFmpeg code is copied.
 */
class AliceMp4Flac {
    private $in=null,$length=0,$mdat=array(),$reader=null;
    const MAX_FILE=268435456;
    const MAX_SAMPLES=60000;
    private function fail($code) { throw new Exception($code); }
    private function u32($s,$at=0) {
        if($at<0 || strlen($s)<$at+4) $this->fail('truncated_integer');
        // Keep every parsed integer within signed 32-bit PHP's exact range.
        if(ord($s[$at])>=128) $this->fail('integer_limit');
        return ord($s[$at])*16777216+ord($s[$at+1])*65536+ord($s[$at+2])*256+ord($s[$at+3]);
    }
    private function read($at,$count) {
        if($at<0 || $count<0 || $count>8388608 || $at>$this->length-$count) $this->fail('read_bounds');
        if($this->reader!==null) { $reader=$this->reader;$value=call_user_func($reader,$at,$count);if(!is_string($value) || strlen($value)!==$count)$this->fail('truncated_range');return $value; }
        if(fseek($this->in,$at)!==0) $this->fail('seek_failed');
        $value='';
        while(strlen($value)<$count) {
            $part=fread($this->in,min(65536,$count-strlen($value)));
            if($part===false || $part==='') $this->fail('truncated_file');
            $value.=$part;
        }
        return $value;
    }
    private function boxes($start,$end) {
        $result=array();$at=$start;
        while($at<$end) {
            if(count($result)>=4096 || $end-$at<8) $this->fail('box_layout');
            $head=$this->read($at,8);$size=$this->u32($head);$header=8;
            if($size===1) {
                $large=$this->read($at+8,8);$header=16;
                if($this->u32($large)!==0) $this->fail('large_box');
                $size=$this->u32($large,4);
            } elseif($size===0) $size=$end-$at;
            if($size<$header || $size>$end-$at) $this->fail('box_bounds');
            $result[]=array('type'=>substr($head,4,4),'start'=>$at,'data'=>$at+$header,'end'=>$at+$size);
            $at+=$size;
        }
        return $result;
    }
    private function find($boxes,$type,$required=true) {
        $found=null;
        foreach($boxes as $box) if($box['type']===$type) {
            if($found!==null) $this->fail('duplicate_box');
            $found=$box;
        }
        if($required && $found===null) $this->fail('missing_'.$type);
        return $found;
    }
    private function children($box) { return $this->boxes($box['data'],$box['end']); }
    private function table($box,$width,$max=200000) {
        $data=$this->read($box['data'],$box['end']-$box['data']);
        if(strlen($data)<8 || substr($data,0,4)!=="\0\0\0\0") $this->fail('table_version');
        $count=$this->u32($data,4);
        if($count<1 || $count>$max || strlen($data)!==8+$count*$width) $this->fail('table_bounds');
        return array($data,$count);
    }
    private function scale($box) {
        $version=ord($this->read($box['data'],1));
        $at=$version===0?12:($version===1?20:-1);
        if($at<0 || $box['end']-$box['data']<$at+4) $this->fail('time_header');
        $scale=$this->u32($this->read($box['data']+$at,4));
        if(!$scale) $this->fail('time_scale');
        return $scale;
    }
    private function writeAll($out,$bytes) {
        $at=0;
        while($at<strlen($bytes)) {
            $written=fwrite($out,substr($bytes,$at));
            if($written===false || $written===0) $this->fail('write_failed');
            $at+=$written;
        }
    }
    public function convert($input,$output) {
        foreach(array($input,$output) as $path) {
            $absolute=is_string($path) && strlen($path)>0 && ($path[0]==='/' || (strlen($path)>2 && $path[1]===':' && ($path[2]==='/' || $path[2]===chr(92))));
            if(!$absolute || strpos($path,chr(0))!==false) $this->fail('local_file_required');
        }
        if(file_exists($output)) $this->fail('output_exists');
        $temporary=$output.'.'.substr(sha1(uniqid('',true)),0,16).'.part';
        $out=null;
        try {
            $this->in=@fopen($input,'rb');
            if(!$this->in) $this->fail('input_unavailable');
            $stat=fstat($this->in);$this->length=$stat['size'];
            if($this->length<64 || $this->length>self::MAX_FILE) $this->fail('file_limit');
            $owner=$this;$plan=$this->plan($this->length,function($at,$count) use ($owner) {return $owner->localRead($at,$count);});
            $out=@fopen($temporary,'xb');if(!$out)$this->fail('output_unavailable');@chmod($temporary,0600);
            $this->writeAll($out,base64_decode($plan['header']));$audioBytes=0;
            foreach($plan['segments'] as $segment) {
                $left=$segment['length'];$at=$segment['source'];
                while($left>0) {$n=min(65536,$left);$this->writeAll($out,$this->read($at,$n));$left-=$n;$at+=$n;$audioBytes+=$n;}
            }
            if(!fflush($out)) $this->fail('flush_failed');
            fclose($out);$out=null;fclose($this->in);$this->in=null;
            if(!@rename($temporary,$output)) $this->fail('publish_failed');
            return array('sample_rate'=>$plan['sample_rate'],'channels'=>$plan['channels'],'bits'=>$plan['bits'],'samples'=>$plan['samples'],'audio_bytes'=>$audioBytes,'transcoded'=>false);
        } catch(Exception $error) {
            if(is_resource($out)) fclose($out);
            if(is_resource($this->in)) fclose($this->in);
            $this->in=null;@unlink($temporary);throw $error;
        }
    }

    // Random-access metadata reader; never reads the mdat audio payload.
    public function localRead($at,$count) {
        if(fseek($this->in,$at)!==0)$this->fail('seek_failed');$v='';while(strlen($v)<$count){$b=fread($this->in,$count-strlen($v));if($b===false || $b==='')$this->fail('truncated_file');$v.=$b;}return $v;
    }
    public function plan($length,$reader) {
        if($length<64 || $length>self::MAX_FILE || !is_callable($reader))$this->fail('file_limit');
        $this->length=$length;$this->reader=$reader;
        try {
            $roots=$this->boxes(0,$this->length);
            if($this->find($roots,'moof',false)!==null) $this->fail('fragmented_mp4');
            $moov=$this->children($this->find($roots,'moov'));
            if($this->find($moov,'mvex',false)!==null) $this->fail('fragmented_mp4');
            $track=$this->children($this->find($moov,'trak'));
            $media=$this->children($this->find($track,'mdia'));
            $handler=$this->find($media,'hdlr');
            if(substr($this->read($handler['data'],12),8,4)!=='soun') $this->fail('not_audio');
            $info=$this->children($this->find($media,'minf'));
            $tables=$this->children($this->find($info,'stbl'));
            $stsd=$this->find($tables,'stsd');
            if($this->u32($this->read($stsd['data'],8),4)!==1) $this->fail('sample_descriptions');
            $entry=$this->find($this->boxes($stsd['data']+8,$stsd['end']),'fLaC');
            $audioHeader=$this->read($entry['data'],28);
            if(substr($audioHeader,8,2)!=="\0\0") $this->fail('audio_entry_version');
            $extra=$this->boxes($entry['data']+28,$entry['end']);
            if($this->find($extra,'sinf',false)!==null) $this->fail('encrypted_audio');
            $dfla=$this->find($extra,'dfLa');
            if($dfla['end']-$dfla['data']<42) $this->fail('flac_config');
            $config=$this->read($dfla['data'],42);
            if(substr($config,0,4)!=="\0\0\0\0" || (ord($config[4])&127)!==0 || substr($config,5,3)!=="\0\0\x22") $this->fail('flac_streaminfo');
            $streaminfo=substr($config,8,34);
            $rate=ord($streaminfo[10])*4096+ord($streaminfo[11])*16+(ord($streaminfo[12])>>4);
            $channels=((ord($streaminfo[12])>>1)&7)+1;
            $bits=((ord($streaminfo[12])&1)*16)+(ord($streaminfo[13])>>4)+1;
            if($rate<1 || $bits<4 || $bits>32) $this->fail('flac_parameters');
            if($this->scale($this->find($media,'mdhd'))!==$rate) $this->fail('timebase_conversion');
            $stsz=$this->find($tables,'stsz');$sz=$this->read($stsz['data'],$stsz['end']-$stsz['data']);
            if(strlen($sz)<12 || substr($sz,0,4)!=="\0\0\0\0") $this->fail('sample_size_version');
            $constant=$this->u32($sz,4);$samples=$this->u32($sz,8);
            if($samples<1 || $samples>self::MAX_SAMPLES || strlen($sz)!==($constant?12:12+4*$samples)) $this->fail('sample_sizes');
            $sizes=array();
            for($i=0;$i<$samples;$i++) {
                $size=$constant?$constant:$this->u32($sz,12+4*$i);
                if($size<2 || $size>1048576) $this->fail('packet_limit');
                $sizes[]=$size;
            }
            $stco=$this->find($tables,'stco',false);$co64=$this->find($tables,'co64',false);
            if(($stco===null)===($co64===null)) $this->fail('chunk_offsets');
            $co=$this->table($stco!==null?$stco:$co64,$stco!==null?4:8,self::MAX_SAMPLES);
            $offsets=array();
            for($i=0;$i<$co[1];$i++) {
                $pos=8+$i*($stco!==null?4:8);
                if($co64!==null && $this->u32($co[0],$pos)!==0) $this->fail('large_offset');
                $offsets[]=$this->u32($co[0],$pos+($stco!==null?0:4));
            }
            $sc=$this->table($this->find($tables,'stsc'),12,self::MAX_SAMPLES);$runs=array();$previous=0;
            for($i=0;$i<$sc[1];$i++) {
                $at=8+12*$i;$first=$this->u32($sc[0],$at);$count=$this->u32($sc[0],$at+4);$description=$this->u32($sc[0],$at+8);
                if($first<1 || $first<=$previous || $first>count($offsets) || $count<1 || $count>$samples || $description!==1) $this->fail('sample_chunks');
                $runs[]=array($first,$count);$previous=$first;
            }
            if($runs[0][0]!==1) $this->fail('first_chunk');
            $ts=$this->table($this->find($tables,'stts'),8,self::MAX_SAMPLES);$described=0;$total=0;
            for($i=0;$i<$ts[1];$i++) {
                $at=8+8*$i;$count=$this->u32($ts[0],$at);$delta=$this->u32($ts[0],$at+4);
                if($count<1 || $count>$samples-$described || $delta<1) $this->fail('sample_timing');
                $described+=$count;$total+=$count*$delta;
                if($total>2147483647) $this->fail('duration_limit');
            }
            if($described!==$samples) $this->fail('timing_count');
            $streamTotal=(ord($streaminfo[13])&15)*4294967296.0+$this->u32($streaminfo,14);
            if($streamTotal!==0.0 && $streamTotal!=(float)$total) $this->fail('trimmed_stream');
            if($streamTotal===0.0) {
                $streaminfo[13]=chr(ord($streaminfo[13])&240);
                $streaminfo=substr($streaminfo,0,14).pack('N',$total).substr($streaminfo,18);
            }
            $edits=$this->find($track,'edts',false);
            if($edits!==null) {
                $elst=$this->find($this->children($edits),'elst');
                $ed=$this->read($elst['data'],$elst['end']-$elst['data']);
                if(strlen($ed)!==20 || substr($ed,0,4)!=="\0\0\0\0" || $this->u32($ed,4)!==1 ||
                   $this->u32($ed,12)!==0 || substr($ed,16,4)!=="\0\x01\0\0") $this->fail('nontrivial_edit');
                $movieScale=$this->scale($this->find($moov,'mvhd'));
                if($movieScale>1000000) $this->fail('movie_time_scale_limit');
                // Movie duration has a coarser integer timebase than audio samples.
                // Permit at most one movie tick of rounding; reject real trimming.
                $difference=abs((float)$this->u32($ed,8)*$rate-(float)$total*$movieScale);
                if(function_exists('dub_debug'))dub_debug('flac_edit_timing',array('movie_ticks'=>$this->u32($ed,8),'movie_scale'=>$movieScale,'sample_rate'=>$rate,'samples'=>$total,'difference'=>$difference));
                if($difference>$rate)$this->fail('trimmed_edit');
            }
            $this->mdat=array();
            foreach($roots as $box) if($box['type']==='mdat') $this->mdat[]=array($box['data'],$box['end']);
            if(!$this->mdat) $this->fail('missing_mdat');
            $segments=array();
            $index=0;$run=0;$audioBytes=0;
            foreach($offsets as $chunk=>$offset) {
                while(isset($runs[$run+1]) && $runs[$run+1][0]<=$chunk+1) $run++;
                if($runs[$run][1]>$samples-$index) $this->fail('chunk_sample_count');
                for($n=0;$n<$runs[$run][1];$n++) {
                    $size=$sizes[$index++];$inside=false;
                    foreach($this->mdat as $range) if($offset>=$range[0] && $offset<=$range[1]-$size) $inside=true;
                    if(!$inside) $this->fail('packet_outside_mdat');
                    $last=count($segments)-1;
                    if($last>=0 && $segments[$last]['source']+$segments[$last]['length']===$offset)$segments[$last]['length']+=$size;
                    else $segments[]=array('source'=>$offset,'length'=>$size,'output'=>42+$audioBytes);
                    $offset+=$size;$audioBytes+=$size;
                }
            }
            if($index!==$samples) $this->fail('incomplete_samples');

            $this->reader=null;
            return array('header'=>base64_encode("fLaC\x80\0\0\x22".$streaminfo),'segments'=>$segments,'length'=>42+$audioBytes,'sample_rate'=>$rate,'channels'=>$channels,'bits'=>$bits,'samples'=>$total,'transcoded'=>false);
        } catch(Exception $e) {$this->reader=null;throw $e;}
    }
}
