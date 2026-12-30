<?php
declare(strict_types=1);
/** Minimal mock 115 Open API + OSS upload endpoint for tests. */
$stateDir = getenv('MOCK_115OPEN_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-115open');
if (!is_dir($stateDir)) @mkdir($stateDir, 0777, true);
$stateFile = $stateDir . '/state.json';
function l115(string $f): array { $d=is_file($f)?json_decode((string)@file_get_contents($f),true):null; if(!is_array($d)) $d=[]; return array_merge(['objects'=>[],'uploads'=>[],'mp_uploads'=>[],'mp_init_count'=>0,'mp_part_requests'=>[],'faults'=>[],'renew_count'=>0,'next_id'=>100],$d); }
function s115(string $f, array $s): void { $t=$f.'.tmp'.getmypid(); file_put_contents($t,json_encode($s,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)); @rename($t,$f); }
function j115(array $d,int $status=200): void { http_response_code($status); header('Content-Type: application/json'); echo json_encode($d,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); exit; }
function ok115(mixed $data): void { j115(['state'=>true,'code'=>0,'message'=>'','data'=>$data]); }
function err115(int $code,string $msg): void { j115(['state'=>false,'code'=>$code,'message'=>$msg]); }
function h115(string $n): string { $k='HTTP_'.strtoupper(str_replace('-','_',$n)); if(isset($_SERVER[$k])) return trim((string)$_SERVER[$k]); if(strtolower($n)==='content-type'&&isset($_SERVER['CONTENT_TYPE'])) return trim((string)$_SERVER['CONTENT_TYPE']); if(function_exists('getallheaders')) foreach(getallheaders() as $k=>$v) if(strtolower((string)$k)===strtolower($n)) return trim((string)$v); return ''; }
function form115(): array { $f=[]; parse_str((string)file_get_contents('php://input'),$f); return $f; }
function q115(): array { $q=[]; foreach(explode('&',(string)($_SERVER['QUERY_STRING']??'')) as $p){ if($p==='') continue; $e=strpos($p,'='); if($e===false) $q[rawurldecode($p)]=''; else $q[rawurldecode(substr($p,0,$e))]=rawurldecode(substr($p,$e+1)); } return $q; }
function xml115(string $body,int $status=200): void { http_response_code($status); header('Content-Type: application/xml'); echo $body; exit; }
function sig115(string $method,string $obj,array $q,string $md5,string $ct,string $sk='OSS-SECRET'): string { $date=h115('Date'); $sec=h115('x-oss-security-token'); $oss=[]; if($sec!=='') $oss['x-oss-security-token']=$sec; foreach(['x-oss-callback','x-oss-callback-var'] as $h){ $v=h115($h); if($v!=='') $oss[$h]=$v; } ksort($oss,SORT_STRING); $canon=''; foreach($oss as $k=>$v) $canon.="$k:$v\n"; $keys=array_keys($q); sort($keys,SORT_STRING); $cq=[]; foreach($keys as $k) $cq[]=rawurlencode((string)$k).(((string)$q[$k])===''?'':'='.rawurlencode((string)$q[$k])); $resource='/test-bucket/'.$obj.($cq!==[]?'?'.implode('&',$cq):''); $sts=$method."\n$md5\n$ct\n$date\n".$canon.$resource; return base64_encode(hash_hmac('sha1',$sts,$sk,true)); }

$method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET')); $path=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/'; $base='http://'.($_SERVER['HTTP_HOST']??'127.0.0.1:5258'); $state=l115($stateFile); $objects=&$state['objects']; $uploads=&$state['uploads']; $mpUploads=&$state['mp_uploads'];
if($path==='/__fault' && $method==='POST'){ $f=json_decode((string)file_get_contents('php://input'),true); $state['faults']=is_array($f)?$f:[]; s115($stateFile,$state); j115(['ok'=>true,'faults'=>$state['faults']]); }
if($path==='/open/refreshToken' && $method==='POST'){ $f=form115(); if(!str_starts_with((string)($f['refresh_token']??''),'REFRESH-TOKEN')) j115(['state'=>0,'code'=>1,'message'=>'invalid refresh token','error'=>'invalid refresh token']); $state['renew_count']++; s115($stateFile,$state); $tok=$state['renew_count']<=1?'EXPIRED-TOKEN':'ACCESS-TOKEN-1'; ok115(['access_token'=>$tok,'refresh_token'=>'REFRESH-TOKEN-2','expires_in'=>3600]); }
if(preg_match('#^/oss/(.+)$#',$path,$m) && in_array($method,['PUT','POST'],true)){
 $obj=rawurldecode($m[1]); $q=q115(); $md5=h115('Content-MD5'); $ct=h115('Content-Type'); $ak='AKOSS';
 // Multipart: initiate / upload part / complete.
 if($method==='POST' && array_key_exists('uploads',$q)){
  if(h115('Authorization')!=='OSS '.$ak.':'.sig115('POST',$obj,$q,'',$ct)) xml115('<Error><Code>SignatureDoesNotMatch</Code></Error>',403);
  $id='mp'.bin2hex(random_bytes(8)); $state['mp_init_count']=(int)($state['mp_init_count']??0)+1; $mpUploads[$id]=['object'=>$obj,'parts'=>[]]; s115($stateFile,$state); xml115('<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult><Bucket>test-bucket</Bucket><Key>'.htmlspecialchars($obj,ENT_XML1).'</Key><UploadId>'.$id.'</UploadId></InitiateMultipartUploadResult>');
 }
 if($method==='PUT' && isset($q['partNumber'],$q['uploadId'])){
  if(h115('Authorization')!=='OSS '.$ak.':'.sig115('PUT',$obj,$q,$md5,$ct)) xml115('<Error><Code>SignatureDoesNotMatch</Code></Error>',403);
  $id=(string)$q['uploadId']; $n=(int)$q['partNumber']; if(!isset($mpUploads[$id])) xml115('<Error><Code>NoSuchUpload</Code></Error>',404);
  $state['mp_part_requests'][]=['uploadId'=>$id,'part'=>$n]; $fp=(int)($state['faults']['fail_part']??0); $rem=(int)($state['faults']['fail_remaining']??0); if($fp>0 && $fp===$n && $rem>0){ $state['faults']['fail_remaining']=$rem-1; s115($stateFile,$state); xml115('<Error><Code>InternalError</Code><Message>injected part failure</Message></Error>',500); }
  $content=(string)file_get_contents('php://input'); if(base64_encode(md5($content,true))!==$md5) xml115('<Error><Code>InvalidDigest</Code></Error>',400);
  $etag='"'.md5($content).'"'; $mpUploads[$id]['parts'][(string)$n]=['etag'=>$etag,'content'=>base64_encode($content)]; s115($stateFile,$state); http_response_code(200); header('ETag: '.$etag); exit;
 }
 if($method==='POST' && isset($q['uploadId'])){
  if(h115('Authorization')!=='OSS '.$ak.':'.sig115('POST',$obj,$q,'',$ct)) xml115('<Error><Code>SignatureDoesNotMatch</Code></Error>',403);
  $id=(string)$q['uploadId']; if(!isset($mpUploads[$id])) xml115('<Error><Code>NoSuchUpload</Code></Error>',404);
  $xml=(string)file_get_contents('php://input'); preg_match_all('#<Part>\s*<PartNumber>(\d+)</PartNumber>\s*<ETag>([^<]+)</ETag>\s*</Part>#i',$xml,$pm,PREG_SET_ORDER);
  $content=''; foreach($pm as $p){ $n=(string)(int)$p[1]; $etag=html_entity_decode(trim($p[2]),ENT_QUOTES|ENT_XML1,'UTF-8'); if(!isset($mpUploads[$id]['parts'][$n]) || trim($mpUploads[$id]['parts'][$n]['etag'])!==trim($etag)) xml115('<Error><Code>InvalidPart</Code></Error>',400); $content.=base64_decode($mpUploads[$id]['parts'][$n]['content']); }
  $sid=explode('/',$obj)[1]??''; if(!isset($uploads[$sid])) xml115('<Error><Code>NoSuchUpload</Code></Error>',404); $u=$uploads[$sid]; $fid='f'.($state['next_id']++); $objects[$fid]=['fid'=>$fid,'pid'=>$u['pid'],'fn'=>$u['name'],'fc'=>'1','fs'=>strlen($content),'pc'=>'pc'.$fid,'sha1'=>sha1($content),'upt'=>time(),'content'=>base64_encode($content),'ico'=>'txt']; unset($uploads[$sid],$mpUploads[$id]); s115($stateFile,$state); j115(['data'=>['pick_code'=>'pc'.$fid,'file_id'=>$fid]]);
 }
}
if(preg_match('#^/oss/(.+)$#',$path,$m) && $method==='PUT'){
 $obj=rawurldecode($m[1]); $q=q115(); $md5=h115('Content-MD5'); $ct=h115('Content-Type'); $ak='AKOSS'; $sig=sig115('PUT',$obj,$q,$md5,$ct);
 if(h115('Authorization')!=='OSS '.$ak.':'.$sig) j115(['error'=>'SignatureDoesNotMatch'],403);
 $sid=explode('/',$obj)[1]??''; if(!isset($uploads[$sid])) j115(['error'=>'no upload'],404); $u=$uploads[$sid]; $content=(string)file_get_contents('php://input'); $id='f'.($state['next_id']++); $objects[$id]=['fid'=>$id,'pid'=>$u['pid'],'fn'=>$u['name'],'fc'=>'1','fs'=>strlen($content),'pc'=>'pc'.$id,'sha1'=>sha1($content),'upt'=>time(),'content'=>base64_encode($content),'ico'=>'txt']; unset($uploads[$sid]); s115($stateFile,$state); j115(['data'=>['pick_code'=>'pc'.$id,'file_id'=>$id]]);
}
if($path==='/download-target' && $method==='GET'){ $id=(string)($_GET['id']??''); if(!isset($objects[$id])){http_response_code(404);exit;} $c=base64_decode((string)($objects[$id]['content']??'')); header('Content-Type: application/octet-stream'); header('Content-Length: '.strlen($c)); echo $c; exit; }
if(!str_starts_with($path,'/open/')){ http_response_code(404); exit; }
if(h115('Authorization')!=='Bearer ACCESS-TOKEN-1') err115(40100000,'unauthorized');
if($path==='/open/refreshToken'){ ok115([]); }
if($path==='/open/user/info'){ $used=0; foreach($objects as $o) if(($o['fc']??'1')==='1') $used+=(int)$o['fs']; ok115(['user_id'=>1,'rt_space_info'=>['all_total'=>['size'=>(string)(10*1024*1024*1024)],'all_remain'=>['size'=>(string)(10*1024*1024*1024-$used)],'all_use'=>['size'=>(string)$used]]]); }
if($path==='/open/ufile/files'){ $cid=(string)($_GET['cid']??'0'); $all=[]; foreach($objects as $o) if((string)$o['pid']===$cid) $all[]=$o; usort($all,fn($a,$b)=>strcmp($a['fn'],$b['fn'])); $limit=(int)($_GET['limit']??200); $off=(int)($_GET['offset']??0); $page=array_slice($all,$off,$limit); $out=[]; foreach($page as $o){ $x=$o; unset($x['content']); $out[]=$x; } j115(['state'=>true,'code'=>0,'message'=>'','data'=>$out,'count'=>count($all)]); }
if($path==='/open/folder/add'){ $f=form115(); $pid=(string)($f['pid']??'0'); $name=(string)($f['file_name']??''); if($name==='') err115(400,'invalid name'); $id='f'.($state['next_id']++); $objects[$id]=['fid'=>$id,'pid'=>$pid,'fn'=>$name,'fc'=>'0','fs'=>0,'pc'=>'','sha1'=>'','upt'=>time(),'content'=>'','ico'=>'folder']; s115($stateFile,$state); ok115(['file_name'=>$name,'file_id'=>$id]); }
if($path==='/open/ufile/update'){ $f=form115(); $id=(string)($f['file_id']??''); if(!isset($objects[$id])) err115(404,'not found'); $objects[$id]['fn']=(string)($f['file_name']??''); s115($stateFile,$state); ok115(['file_name'=>$objects[$id]['fn']]); }
if($path==='/open/ufile/move'){ $f=form115(); $to=(string)($f['to_cid']??'0'); foreach(explode(',',(string)($f['file_ids']??'')) as $id) if(isset($objects[$id])) $objects[$id]['pid']=$to; s115($stateFile,$state); ok115(null); }
if($path==='/open/ufile/copy'){ $f=form115(); $pid=(string)($f['pid']??'0'); $id=(string)($f['file_id']??''); if(!isset($objects[$id])) err115(404,'not found'); $copy=[]; $walk=function(string $src,string $newPid) use (&$walk,&$copy,$objects,&$state){ $o=$objects[$src]; $nid='f'.($state['next_id']++); $n=$o; $n['fid']=$nid; $n['pid']=$newPid; $n['pc']=($o['fc']==='1')?'pc'.$nid:''; $copy[$nid]=$n; foreach($objects as $cid=>$co) if((string)$co['pid']===$src && $cid!==$src) $walk((string)$cid,$nid); }; $walk($id,$pid); foreach($copy as $nid=>$n) $objects[$nid]=$n; s115($stateFile,$state); ok115(null); }
if($path==='/open/ufile/delete'){ $f=form115(); $ids=explode(',',(string)($f['file_ids']??'')); $del=function(string $id) use (&$del,&$objects){ foreach(array_keys($objects) as $cid) if((string)$objects[$cid]['pid']===$id) $del((string)$cid); unset($objects[$id]); }; foreach($ids as $id) if($id!=='') $del($id); s115($stateFile,$state); ok115([]); }
if($path==='/open/ufile/downurl'){ $f=form115(); $pc=(string)($f['pick_code']??''); foreach($objects as $id=>$o) if((string)$o['pc']===$pc){ ok115([$id=>['file_name'=>$o['fn'],'file_size'=>$o['fs'],'pick_code'=>$pc,'sha1'=>$o['sha1'],'url'=>['url'=>$base.'/download-target?id='.$id]]]); } err115(404,'pick_code not found'); }
if($path==='/open/upload/init'){ $f=form115(); $target=(string)($f['target']??''); $pid=preg_replace('/^U_1_/','',$target); $name=(string)($f['file_name']??''); $sid=bin2hex(random_bytes(8)); $uploads[$sid]=['pid'=>$pid,'name'=>$name]; s115($stateFile,$state); ok115(['pick_code'=>'','status'=>0,'sign_key'=>'','sign_check'=>'','file_id'=>'0','target'=>'','bucket'=>'test-bucket','object'=>'upload/'.$sid.'/'.$name,'callback'=>['callback'=>'{"callbackUrl":"http://mock/cb"}','callback_var'=>'{"x:var":"1"}']]); }
if($path==='/open/upload/get_token'){ ok115(['endpoint'=>$base.'/oss','AccessKeyId'=>'AKOSS','AccessKeySecret'=>'OSS-SECRET','SecurityToken'=>'SEC-TOKEN','expiration'=>gmdate('c',time()+3600)]); }
err115(404,'unknown endpoint: '.$path);
