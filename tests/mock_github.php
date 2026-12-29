<?php
declare(strict_types=1);
$p=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/'; $m=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
header('Content-Type: application/json');
if($p==='/login/oauth/access_token'&&$m==='POST'){ parse_str((string)file_get_contents('php://input'),$f); if(($f['client_id']??'')==='test-client'&&($f['client_secret']??'')==='test-secret'&&($f['code']??'')==='good-code'){ echo json_encode(['access_token'=>'gh-token','token_type'=>'bearer']); exit; } http_response_code(400); echo json_encode(['error'=>'bad_verification_code']); exit; }
if($p==='/api/user'){ $a=$_SERVER['HTTP_AUTHORIZATION']??''; if($a!=='Bearer gh-token'){ http_response_code(401); echo json_encode(['message'=>'Bad credentials']); exit; } echo json_encode(['id'=>4242,'login'=>'ghuser','name'=>'GH User','email'=>'gh@example.com','avatar_url'=>'https://example.com/a.png']); exit; }
http_response_code(404); echo json_encode(['error'=>'not_found']);
