<?php
declare(strict_types=1);
$testDir=sys_get_temp_dir().'/flodo-oauth-tests-'.bin2hex(random_bytes(6));
function config(): array {global $testDir;return ['data_dir'=>$testDir,'database_url'=>getenv('TEST_DATABASE_URL')?:null,'mini_app_url'=>'https://example.com/flodo-open/mini/','timezone'=>'Europe/Moscow'];}
require (getenv('FLODO_TEST_CORE')?:__DIR__.'/../src/core.php');require __DIR__.'/../src/mcp.php';
if(!function_exists('postgres')){function postgres(): bool{return false;}}
$checks=0;$keys=[];
function check(bool $c,string $why): void{global $checks;if(!$c)throw new RuntimeException('FAIL: '.$why);$checks++;}
function reject(callable $fn,string $code,string $why): void {try{$fn();}catch(FlodoOAuthError $e){check($e->oauthError===$code,$why);return;}throw new RuntimeException('FAIL: expected rejection '.$why);}
function authArgs(string $verifier): array {return ['client_id'=>'flodo-open-chatgpt','redirect_uri'=>'https://chatgpt.com/connector_platform_oauth_redirect','response_type'=>'code','state'=>'test-state-123','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'code_challenge_method'=>'S256','resource'=>oauthURLs()['resource'],'scope'=>'tasks:read tasks:write'];}
function approveCode(string $key,string $verifier,?array $arguments=null): array {
 $form=oauthAuthorizeRequest($arguments??authArgs($verifier),'test-browser');
 $response=oauthApprove(['request'=>$form['request'],'csrf'=>$form['csrf'],'decision'=>'allow','api_key'=>$key],'test-browser');
 parse_str(parse_url($response['redirect'],PHP_URL_QUERY),$query);return $query;
}
function exchangeCode(string $code,string $verifier): array{return oauthExchange(['grant_type'=>'authorization_code','client_id'=>'flodo-open-chatgpt','code'=>$code,'code_verifier'=>$verifier,'redirect_uri'=>'https://chatgpt.com/connector_platform_oauth_redirect','resource'=>oauthURLs()['resource']]);}
try {
 oauthSetup('https://example.com/flodo-open');
 check(oauthMetadata()['authorization_response_iss_parameter_supported']&&oauthMetadata()['code_challenge_methods_supported']===['S256'],'metadata advertises issuer echo and PKCE');
 check(oauthResourceMetadata()['authorization_servers']===['https://example.com/flodo-open'],'resource discovery');
 $key=mcpCreateKey('OAuth test');$keys[]=$key['id'];$ro=mcpCreateKey('OAuth read only',true);$keys[]=$ro['id'];$verifier=oauthRandom();
 foreach(['redirect_uri'=>'https://evil.example/','resource'=>'https://evil.example/mcp','code_challenge_method'=>'plain','client_id'=>'unknown','state'=>''] as $field=>$value){$a=authArgs($verifier);$a[$field]=$value;reject(fn()=>oauthAuthorizeRequest($a,'test-browser'),match($field){'resource'=>'invalid_target','client_id'=>'invalid_client',default=>'invalid_request'},'reject '.$field);}
 $form=oauthAuthorizeRequest(authArgs($verifier),'test-browser');
 reject(fn()=>oauthApprove(['request'=>$form['request'],'csrf'=>$form['csrf'],'decision'=>'allow','api_key'=>$key['api_key']],'other-browser'),'invalid_request','browser binding');
 reject(fn()=>oauthApprove(['request'=>$form['request'],'csrf'=>'bad-csrf','decision'=>'allow','api_key'=>$key['api_key']],'test-browser'),'invalid_request','CSRF binding');
 reject(fn()=>oauthApprove(['request'=>$form['request'],'csrf'=>$form['csrf'],'decision'=>'allow','api_key'=>$ro['api_key']],'test-browser'),'access_denied','read-only key cannot approve write scope');
 reject(fn()=>oauthApprove(['request'=>$form['request'],'csrf'=>$form['csrf'],'decision'=>'allow','api_key'=>'invalid'],'test-browser'),'access_denied','bad owner key');
 $denied=oauthApprove(['request'=>$form['request'],'csrf'=>$form['csrf'],'decision'=>'deny'],'test-browser');parse_str(parse_url($denied['redirect'],PHP_URL_QUERY),$denial);
 check($denial['error']==='access_denied'&&$denial['state']==='test-state-123'&&$denial['iss']==='https://example.com/flodo-open','denial echoes state and issuer');
 $query=approveCode($key['api_key'],$verifier);check(isset($query['code'])&&$query['state']==='test-state-123'&&$query['iss']==='https://example.com/flodo-open','successful redirect bound to state and issuer');
 reject(fn()=>exchangeCode($query['code'],oauthRandom()),'invalid_grant','wrong verifier');
 $tokens=exchangeCode($query['code'],$verifier);$principal=mcpAuthenticate('Bearer '.$tokens['access_token']);
 check($principal!==null&&$principal['scopes']===['read','write']&&isset($principal['oauth_family']),'OAuth access accepted by existing MCP');
 check(mcpAuthenticate('', $tokens['access_token'])===null,'OAuth token cannot substitute an API key in custom header');
 $result=mcpCallTool('get_board',[],$principal);check(!$result['isError'],'OAuth reads real MCP tools');
 $rows=db()->query("SELECT value FROM meta WHERE key LIKE 'oauth:%'")->fetchAll();$stored=json_encode($rows);
 check(!str_contains($stored,$tokens['access_token'])&&!str_contains($stored,$tokens['refresh_token'])&&!str_contains($stored,$key['api_key']),'tokens and owner key not persisted in plaintext');
 $refresh=['grant_type'=>'refresh_token','client_id'=>'flodo-open-chatgpt','refresh_token'=>$tokens['refresh_token'],'resource'=>oauthURLs()['resource']];
 $rotated=oauthExchange($refresh);check($rotated['refresh_token']!==$tokens['refresh_token']&&mcpAuthenticate('Bearer '.$rotated['access_token'])!==null,'refresh rotates secret');
 reject(fn()=>oauthExchange($refresh),'invalid_grant','refresh reuse refused');check(mcpAuthenticate('Bearer '.$rotated['access_token'])===null,'refresh replay revokes entire family');
 $query=approveCode($key['api_key'],$verifier);$tokens=exchangeCode($query['code'],$verifier);
 reject(fn()=>exchangeCode($query['code'],$verifier),'invalid_grant','one-use auth code');check(mcpAuthenticate('Bearer '.$tokens['access_token'])===null,'code replay revokes family');
 $readArgs=authArgs($verifier);$readArgs['scope']='tasks:read';$query=approveCode($ro['api_key'],$verifier,$readArgs);$tokens=exchangeCode($query['code'],$verifier);$p=mcpAuthenticate('Bearer '.$tokens['access_token']);check(count(mcpTools($p))===4,'read scope survives OAuth');
 oauthRevoke(['client_id'=>'flodo-open-chatgpt','token'=>$tokens['access_token']]);check(mcpAuthenticate('Bearer '.$tokens['access_token'])===null,'RFC7009 revocation');
 $query=approveCode($key['api_key'],$verifier);$tokens=exchangeCode($query['code'],$verifier);mcpRevokeKey($key['id']);check(mcpAuthenticate('Bearer '.$tokens['access_token'])===null,'revoking parent key revokes OAuth');
 $query=approveCode($ro['api_key'],$verifier,$readArgs);$tokens=exchangeCode($query['code'],$verifier);$hash=hash('sha256',$tokens['access_token']);$access=oauthGet('access',$hash);$access['expires']=time()-1;oauthPut('access',$hash,$access);check(mcpAuthenticate('Bearer '.$tokens['access_token'])===null,'expired access denied');
 $access['expires']=time()+1000;$access['resource']='https://evil.example';oauthPut('access',$hash,$access);check(mcpAuthenticate('Bearer '.$tokens['access_token'])===null,'wrong audience denied');
 $query=approveCode($ro['api_key'],$verifier,$readArgs);$tokens=exchangeCode($query['code'],$verifier);
 reject(fn()=>oauthExchange(['client_id'=>'flodo-open-chatgpt','grant_type'=>'refresh_token','refresh_token'=>$tokens['refresh_token'],'resource'=>oauthURLs()['resource'],'scope'=>'tasks:read tasks:write']),'invalid_scope','refresh cannot escalate scope');
 echo "PASS: $checks OAuth assertions\n";
}finally{
 foreach($keys as $id)mcpRevokeKey($id);
 if(postgres())db()->exec("DELETE FROM meta WHERE key LIKE 'oauth:%'");
 else{foreach(glob($testDir.'/*')?:[] as $f)unlink($f);if(is_dir($testDir))rmdir($testDir);}
}
