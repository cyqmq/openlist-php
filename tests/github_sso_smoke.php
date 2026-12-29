<?php
declare(strict_types=1);
/** GitHub SSO test (mock GitHub on 127.0.0.1:5259). */
$base=rtrim($argv[1]??'http://127.0.0.1:5245','/'); $pw=$argv[2]??'admin123'; $mock=rtrim($argv[3]??'http://127.0.0.1:5259','/');
$pass=0;$fail=0;
function ck2(bool $c,string $l,mixed $d=null): void { global $pass,$fail; if($c){$pass++;echo "  PASS  $l\n";}else{$fail++;echo "  FAIL  $l\n"; if($d!==null) echo '        '.(is_string($d)?$d:json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))."\n";} }
function rq2(string $m,string $u,mixed $j=null,array $h=[]): array { $ch=curl_init($u); $rh=[]; $list=[]; foreach($h as $k=>$v)$list[]="$k: $v"; if($j!==null){$list[]='Content-Type: application/json';curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($j));} curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>$list,CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$rh):int{ $line=trim($line); if(preg_match('#^HTTP/\S+\s+(\d{3})#',$line,$mm))$rh=['@status'=>$mm[1]]; elseif(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$rh[strtolower(trim($k))]=trim($v);} return strlen($line)+2; }]); $b=curl_exec($ch); curl_close($ch); return ['status'=>(int)($rh['@status']??0),'headers'=>$rh,'body'=>(string)$b,'json'=>json_decode((string)$b,true)]; }
function api2(string $m,string $p,mixed $j=null,string $t=''): array { global $base,$tok; return rq2($m,$base.$p,$j,['Authorization'=>$t!==''?$t:$tok]); }
$l=rq2('POST',$base.'/api/auth/login/hash',['username'=>'admin','password'=>hash('sha256',$pw.'-https://github.com/alist-org/alist')]); $tok=(string)($l['json']['data']['token']??''); ck2($tok!=='','admin login'); if($tok==='') exit(1);
foreach(api2('GET','/api/admin/user/list?page=1&per_page=0')['json']['data']['content']??[] as $u) if(($u['username']??'')==='ghuser') api2('POST','/api/admin/user/delete?id='.$u['id']);
api2('POST','/api/admin/setting/save',[
 ['key'=>'sso_login_enabled','value'=>'true'],['key'=>'sso_login_platform','value'=>'Github'],
 ['key'=>'sso_client_id','value'=>'test-client'],['key'=>'sso_client_secret','value'=>'test-secret'],
 ['key'=>'sso_endpoint_name','value'=>$mock],['key'=>'sso_auto_register','value'=>'true'],['key'=>'sso_postmessage_origin','value'=>'https://front.example.test'],
]);
$r=rq2('GET',$base.'/api/auth/sso?method=login'); $loc=(string)($r['headers']['location']??''); parse_str((string)parse_url($loc,PHP_URL_QUERY),$q);
ck2($r['status']===302&&str_starts_with($loc,$mock.'/login/oauth/authorize?')&&($q['client_id']??'')==='test-client'&&($q['scope']??'')==='read:user'&&strlen((string)($q['state']??''))===16,'GitHub SSO redirect builds authorize URL',$loc);
$st=(string)($q['state']??''); $r=rq2('GET',$base.'/api/auth/sso_callback?method=login&code=good-code&state='.rawurlencode($st)); preg_match('/postMessage\((\{.*?\}),/',$r['body'],$m); $pl=isset($m[1])?json_decode($m[1],true):null; $t=(string)($pl['token']??'');
ck2($r['status']===200&&($pl['username']??'')==='ghuser'&&($pl['sso_id']??'')==='4242'&&$t!==''&&str_contains($r['body'],'https://front.example.test'),'GitHub callback exchanges token, fetches api/user and returns postMessage HTML',$r['body']);
$r=api2('GET','/api/me',null,$t); ck2(($r['json']['data']['username']??'')==='ghuser','GitHub SSO JWT authenticates /api/me',$r['json']??$r['body']);
$r=rq2('GET',$base.'/api/auth/sso?method=login'); parse_str((string)parse_url((string)($r['headers']['location']??''),PHP_URL_QUERY),$q); $r=rq2('GET',$base.'/api/auth/sso_callback?method=login&code=bad-code&state='.rawurlencode((string)($q['state']??''))); ck2(($r['json']['code']??0)===400,'bad GitHub code rejected',$r['json']??$r['body']);
foreach(api2('GET','/api/admin/user/list?page=1&per_page=0')['json']['data']['content']??[] as $u) if(($u['username']??'')==='ghuser') api2('POST','/api/admin/user/delete?id='.$u['id']);
api2('POST','/api/admin/setting/save',[['key'=>'sso_login_enabled','value'=>'false']]); ck2(true,'cleanup complete'); echo "\nResult: $pass passed, $fail failed\n"; exit($fail===0?0:1);
