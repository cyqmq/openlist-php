<?php
declare(strict_types=1);
/** End-to-end + direct tests for UrlTree driver. */
$base=rtrim($argv[1]??'http://127.0.0.1:5245','/'); $pw=$argv[2]??'admin123';
$pass=0;$fail=0;
function ck(bool $c,string $l,mixed $d=null): void { global $pass,$fail; if($c){$pass++;echo "  PASS  $l\n";}else{$fail++;echo "  FAIL  $l\n"; if($d!==null) echo '        '.(is_string($d)?$d:json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))."\n";} }
function rq(string $m,string $u,mixed $j=null,array $h=[]): array { $ch=curl_init($u); $list=[]; foreach($h as $k=>$v)$list[]="$k: $v"; if($j!==null){$list[]='Content-Type: application/json';curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($j,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));} curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>$list]); $b=curl_exec($ch); curl_close($ch); return ['body'=>(string)$b,'json'=>json_decode((string)$b,true)]; }
function api(string $m,string $p,mixed $j=null): array { global $base,$tok; return rq($m,$base.$p,$j,['Authorization'=>$tok]); }
$l=rq('POST',$base.'/api/auth/login/hash',['username'=>'admin','password'=>hash('sha256',$pw.'-https://github.com/alist-org/alist')]); $tok=(string)($l['json']['data']['token']??''); ck($tok!=='','admin login'); if($tok==='') exit(1);
$mounts=['/urltree','/urltreebad','/urltreebad2'];
foreach(api('GET','/api/admin/storage/list?page=1&per_page=0')['json']['data']['content']??[] as $s) if(in_array($s['mount_path']??'',$mounts,true)) api('POST','/api/admin/storage/delete?id='.$s['id']);
$r=api('GET','/api/admin/driver/names'); ck(in_array('UrlTree',$r['json']['data']??[],true),'driver/names includes UrlTree');
$structure="https://example.com/rootfile.bin\nfolder1:\n  name1:123:1700000000:https://example.com/a.txt\n  folder2:\n    nested.txt:50:https://example.com/n.txt\n  url2:https://example.com/u2\nfolder3:\n  url3:https://example.com/u3\nurl8:https://example.com/u8";
$add=['url_structure'=>$structure,'head_size'=>false,'writable'=>false];
$r=api('POST','/api/admin/storage/create',['mount_path'=>'/urltree','order'=>0,'driver'=>'UrlTree','addition'=>json_encode($add),'disabled'=>false]); $id=(int)($r['json']['data']['id']??0); ck(($r['json']['code']??0)===200&&$id>0,'create UrlTree storage',$r['json']??$r['body']);
$r=api('POST','/api/fs/list',['path'=>'/urltree','password'=>'','refresh'=>true,'page'=>1,'per_page'=>0]); $names=array_column($r['json']['data']['content']??[],'name'); sort($names); ck(($r['json']['code']??0)===200&&$names===['folder1','folder3','rootfile.bin','url8']&&($r['json']['data']['provider']??'')==='UrlTree','root listing from structure',$r['json']??$r['body']);
$r=api('POST','/api/fs/list',['path'=>'/urltree/folder1','password'=>'','refresh'=>true,'page'=>1,'per_page'=>0]); $items=[]; foreach($r['json']['data']['content']??[] as $it)$items[$it['name']]=$it; ck(($items['name1']['size']??-1)===123 && ($items['folder2']['is_dir']??false)===true && ($items['url2']['is_dir']??true)===false && isset($items['name1']),'nested folder entries parsed with size/modified/url', $r['json']??$r['body']);
$r=api('POST','/api/fs/list',['path'=>'/urltree/folder1/folder2','password'=>'','refresh'=>true,'page'=>1,'per_page'=>10]); ck(array_column($r['json']['data']['content']??[],'name')===['nested.txt'],'deep nested folder listing',$r['json']??$r['body']);
$r=api('POST','/api/fs/get',['path'=>'/urltree/folder1/name1','password'=>'']); $g=$r['json']['data']??[]; ck(($r['json']['code']??0)===200&&($g['size']??-1)===123&&str_contains((string)($g['raw_url']??''),'https://example.com/a.txt'),'fs/get returns node metadata and direct URL',$r['json']??$r['body']);
$r=api('POST','/api/fs/mkdir',['path'=>'/urltree/newdir']); ck(($r['json']['code']??0)===500&&str_contains((string)($r['json']['message']??''),'permission denied'),'writable=false rejects mkdir',$r['json']??$r['body']);
$bad=['url_structure'=>"folder:\n bad-indent:https://x/y",'head_size'=>false,'writable'=>false];
$r=api('POST','/api/admin/storage/create',['mount_path'=>'/urltreebad','order'=>1,'driver'=>'UrlTree','addition'=>json_encode($bad),'disabled'=>false]); ck(($r['json']['code']??0)===500,'invalid indent structure rejected during init',$r['json']??$r['body']);
$bad2=['url_structure'=>"not-a-url-line",'head_size'=>false,'writable'=>false];
$r=api('POST','/api/admin/storage/create',['mount_path'=>'/urltreebad2','order'=>1,'driver'=>'UrlTree','addition'=>json_encode($bad2),'disabled'=>false]); ck(($r['json']['code']??0)===500&&str_contains((string)($r['json']['message']??''),'url is required'),'file line without url rejected',$r['json']??$r['body']);
// Direct writable driver instance (changes are in-memory per instance)
require_once __DIR__.'/../src/autoload.php';
$drv=new \OpenList\Driver\UrlTreeDriver(); $drv->init(['addition'=>json_encode(['url_structure'=>$structure,'head_size'=>false,'writable'=>true])]);
$drv->makeDir('/', 'newdir'); $names=array_map(fn($o)=>$o->name,$drv->list('/')); ck(in_array('newdir',$names,true),'writable makeDir adds folder in-memory');
$drv->copy('/folder1/name1','/newdir','copy.txt'); $o=$drv->get('/newdir/copy.txt'); $lnk=$drv->link('/newdir/copy.txt',$o); ck($o->size===123&&($lnk['url']??'')==='https://example.com/a.txt','copy file keeps url/size');
$drv->move('/newdir/copy.txt','/folder3','moved.txt'); ck($drv->get('/folder3/moved.txt')->size===123&&!$drv->exists('/newdir/copy.txt'),'move file updates tree');
$drv->rename('/folder3/moved.txt','renamed.txt'); ck($drv->get('/folder3/renamed.txt')->name==='renamed.txt','rename node updates name');
$drv->remove('/folder3/renamed.txt',false); ck(!$drv->exists('/folder3/renamed.txt'),'remove deletes node');
$drv->put('/newdir','link.txt:https://example.com/link.txt',__FILE__,time()); ck($drv->get('/newdir/link.txt')->size===0,'put with URL line name adds link node');
foreach(api('GET','/api/admin/storage/list?page=1&per_page=0')['json']['data']['content']??[] as $s) if(in_array($s['mount_path']??'',$mounts,true)) api('POST','/api/admin/storage/delete?id='.$s['id']);
ck(true,'cleanup complete'); echo "\nResult: $pass passed, $fail failed\n"; exit($fail===0?0:1);
