<?php
require_once dirname(__FILE__).'/../plugin/lib/common.php';
$passed=0;
function verify_json($ok,$label) { global $passed; if(!$ok) { echo 'FAIL '.$label."\n"; exit(1); } $passed++; echo 'PASS '.$label."\n"; }
function rejects_json($raw) { try { dub_json($raw); } catch(Exception $e) { return $e->getMessage()==='json_invalid'; } return false; }
$a=dub_json('{"id":1234567890123456789,"negative":-1234567890123456789,"ten":1000000000}');
verify_json($a['id']==='1234567890123456789' && $a['negative']==='-1234567890123456789' && $a['ten']==='1000000000','signed 64-bit and ten-digit integer tokens remain exact strings');
$a=dub_json('{"small":42,"zero":0,"negative":-7,"fraction":1234567890.25,"exp":1e12,"yes":true,"no":false,"nil":null}');
verify_json($a['small']===42 && $a['zero']===0 && $a['negative']===-7 && $a['fraction']===1234567890.25 && $a['exp']==1e12 && $a['yes']===true && $a['no']===false && $a['nil']===null,'normal JSON scalar types and decimal/exponent numbers remain unchanged');
$text='prefix "1234567890123456789"; путь; slash /; backslash '.chr(92).' and quote "';
$a=dub_json(json_encode(array('1234567890123456789'=>$text)));
verify_json(isset($a['1234567890123456789']) && $a['1234567890123456789']===$text,'numeric keys and quoted or escaped numeric text remain untouched');
$long=str_repeat('Abcd0123456789+/=',16384);
$raw='{"state":{"playing":true,"playerState":{"id":1234567890123456789,"type":"Track"}},"extra":{"appState":'.json_encode($long).'}}';
$a=dub_json($raw);
verify_json($a['state']['playing']===true && $a['state']['playerState']['id']==='1234567890123456789' && $a['extra']['appState']===$long,'large Glagol-shaped appState parses without recursive string matching');
$escaped=str_repeat(chr(92).'" end; ',16384);
$a=dub_json('{"text":'.json_encode($escaped).',"id":987654321098765432}');
verify_json($a['text']===$escaped && $a['id']==='987654321098765432','large escaped strings do not consume the native regex stack');
$a=dub_json("{\n\t\"rows\" : [ 1234567890123456789 , { \"id\" : -987654321098765432 } ] }");
verify_json($a['rows'][0]==='1234567890123456789' && $a['rows'][1]['id']==='-987654321098765432','whitespace and nested array/object integer values preserve precision');
$bad=array('[012345678901]','[-012345678901]','[+123456789012]','[1 123456789012]','[123456789012x]','{123456789012:1}'); $ok=true;
foreach($bad as $s) if(!rejects_json($s)) $ok=false;
verify_json($ok,'integer preservation cannot repair invalid number syntax');
$bad=array('{"text":"unterminated','{"text":"bad'.chr(92).'x"}',array(),null,42,'true','1234567890123456789'); $ok=true;
foreach($bad as $s) if(!rejects_json($s)) $ok=false;
verify_json($ok,'truncated strings, invalid escapes, non-string inputs and scalar roots fail closed');
$old=ini_get('pcre.recursion_limit'); ini_set('pcre.recursion_limit','8');
$a=dub_json($raw); ini_set('pcre.recursion_limit',$old);
verify_json($a['extra']['appState']===$long && $a['state']['playerState']['id']==='1234567890123456789','JSON parsing works even with a tiny PCRE recursion limit');
$path=$argv[1].'/long-json.json'; dub_write($path,$raw); $a=dub_read($path); @unlink($path);
verify_json(isset($a['extra']['appState']) && $a['extra']['appState']===$long,'private file read uses the same stack-safe JSON path');
echo 'TOTAL '.$passed." JSON parser checks passed\n";
