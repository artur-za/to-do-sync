<?php
declare(strict_types=1);

/** Single-owner authorization-code + PKCE adapter for the existing MCP account. */
final class FlodoOAuthError extends RuntimeException {
    public function __construct(public readonly string $oauthError,string $message,public readonly int $httpStatus=400){parent::__construct($message);}
}
function oauthRandom(): string {return rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');}
function oauthGet(string $kind,string $id): ?array {
    $q=db()->prepare('SELECT value FROM meta WHERE key=?');$q->execute(['oauth:'.$kind.':'.$id]);$raw=$q->fetchColumn();
    return $raw===false?null:json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
function oauthPut(string $kind,string $id,array $value): void {
    db()->prepare('INSERT INTO meta(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value')->execute(['oauth:'.$kind.':'.$id,json_encode($value,JSON_THROW_ON_ERROR)]);
}
function oauthSetup(string $base): array {
    $base=rtrim($base,'/');$u=parse_url($base);
    if (!$u || ($u['scheme']??'')!=='https' || empty($u['host']) || isset($u['user']) || isset($u['pass']) || isset($u['query']) || isset($u['fragment']) || strpbrk($base,"\r\n")!==false) throw new InvalidArgumentException('Use the canonical HTTPS deployment base URL');
    $current=oauthGet('settings','main');
    if ($current && $current['base_url']!==$base) throw new InvalidArgumentException('OAuth base URL differs from the existing setup');
    $value=$current??['base_url'=>$base,'client_id'=>'flodo-open-chatgpt'];oauthPut('settings','main',$value);return $value;
}
function oauthSettings(): ?array {
    $saved=oauthGet('settings','main');if($saved)return $saved;
    if (!empty(config()['public_url'])) return ['base_url'=>rtrim(config()['public_url'],'/'),'client_id'=>'flodo-open-chatgpt'];
    return null;
}
function oauthURLs(): array {
    $s=oauthSettings();if(!$s)throw new FlodoOAuthError('temporarily_unavailable','OAuth has not been configured',503);
    $base=$s['base_url'];return ['issuer'=>$base,'resource'=>$base.'/index.php?route=mcp','authorize'=>$base.'/index.php?route=oauth-authorize','token'=>$base.'/index.php?route=oauth-token','revoke'=>$base.'/index.php?route=oauth-revoke','metadata'=>$base.'/index.php?route=oauth-metadata','protected'=>$base.'/index.php?route=oauth-resource'];
}
function oauthMetadata(): array {
    $u=oauthURLs();return ['issuer'=>$u['issuer'],'authorization_endpoint'=>$u['authorize'],'token_endpoint'=>$u['token'],'revocation_endpoint'=>$u['revoke'],'response_types_supported'=>['code'],'grant_types_supported'=>['authorization_code','refresh_token'],'token_endpoint_auth_methods_supported'=>['none'],'revocation_endpoint_auth_methods_supported'=>['none'],'code_challenge_methods_supported'=>['S256'],'scopes_supported'=>['tasks:read','tasks:write'],'authorization_response_iss_parameter_supported'=>true];
}
function oauthResourceMetadata(): array {$u=oauthURLs();return ['resource'=>$u['resource'],'authorization_servers'=>[$u['issuer']],'scopes_supported'=>['tasks:read','tasks:write'],'bearer_methods_supported'=>['header'],'resource_name'=>'Flodo Open'];}
function oauthRedirects(): array {
    return config()['oauth_redirect_uris']??['https://chatgpt.com/connector_platform_oauth_redirect','https://chat.openai.com/connector_platform_oauth_redirect'];
}
function oauthClient(string $id): void {
    if ($id!==(oauthSettings()['client_id']??null)) throw new FlodoOAuthError('invalid_client','Unknown OAuth client',401);
}
function oauthScopes(string $scope): array {
    $scopes=array_values(array_unique(preg_split('/ +/',trim($scope))?:[]));
    if (!$scopes || !in_array('tasks:read',$scopes,true) || array_diff($scopes,['tasks:read','tasks:write'])) throw new FlodoOAuthError('invalid_scope','Request tasks:read and optionally tasks:write');
    sort($scopes);return $scopes;
}
function oauthResource(string $resource): void {if($resource!==oauthURLs()['resource'])throw new FlodoOAuthError('invalid_target','Token audience must be the Flodo Open MCP endpoint');}
function oauthTransaction(callable $fn): mixed {
    mcpBeginWrite();try{$result=$fn();db()->exec('COMMIT');return $result;}catch(Throwable $e){db()->exec('ROLLBACK');throw $e;}
}
function oauthRateLimit(string $identity): void {
    $minute=(int)floor(time()/60);$id=hash('sha256',$identity.':'.$minute);
    oauthTransaction(function()use($id){$row=oauthGet('rate',$id);if(!$row){oauthPrune();$row=['count'=>0,'expires'=>time()+120];}if($row['count']>=30)throw new FlodoOAuthError('slow_down','Too many requests. Try again in a minute.',429);$row['count']++;oauthPut('rate',$id,$row);});
}
function oauthPrune(): void {
    $q=db()->query("SELECT key,value FROM meta WHERE key LIKE 'oauth:%'");$expired=[];
    foreach($q->fetchAll() as $row){$v=json_decode($row['value'],true);if(isset($v['expires']) && $v['expires']<time())$expired[]=$row['key'];}
    $delete=db()->prepare('DELETE FROM meta WHERE key=?');foreach($expired as $key)$delete->execute([$key]);
}
function oauthAuthorizeRequest(array $a,string $browser): array {
    foreach(['client_id','redirect_uri','response_type','code_challenge','code_challenge_method','state','resource'] as $f)if(!is_string($a[$f]??null))throw new FlodoOAuthError('invalid_request','Missing authorization parameter: '.$f);
    oauthClient($a['client_id']);
    if (!in_array($a['redirect_uri'],oauthRedirects(),true)) throw new FlodoOAuthError('invalid_request','Redirect URI is not registered');
    if ($a['response_type']!=='code') throw new FlodoOAuthError('unsupported_response_type','Only authorization code flow is supported');
    if ($a['code_challenge_method']!=='S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/D',$a['code_challenge'])) throw new FlodoOAuthError('invalid_request','S256 PKCE is required');
    if(strlen($a['state'])<1 || strlen($a['state'])>2048)throw new FlodoOAuthError('invalid_request','Invalid OAuth state');
    oauthResource($a['resource']);$scopeValue=$a['scope']??'tasks:read tasks:write';if(!is_string($scopeValue))throw new FlodoOAuthError('invalid_scope','Invalid scope');$scope=oauthScopes($scopeValue);
    $id=oauthRandom();$csrf=oauthRandom();$record=['client_id'=>$a['client_id'],'redirect_uri'=>$a['redirect_uri'],'challenge'=>$a['code_challenge'],'state'=>$a['state'],'resource'=>$a['resource'],'scopes'=>$scope,'browser_hash'=>hash('sha256',$browser),'csrf_hash'=>hash('sha256',$csrf),'attempts'=>0,'expires'=>time()+600];
    oauthTransaction(function()use($id,$record){oauthPrune();oauthPut('request',hash('sha256',$id),$record);});
    return ['request'=>$id,'csrf'=>$csrf,'scopes'=>$scope];
}
function oauthApprove(array $a,string $browser): array {
    foreach(['request','csrf','decision'] as $f)if(!is_string($a[$f]??null))throw new FlodoOAuthError('invalid_request','Invalid authorization form');
    // Return validation failures as values so failed-attempt counters commit.
    $result=oauthTransaction(function()use($a,$browser){
        $hash=hash('sha256',$a['request']);$r=oauthGet('request',$hash);
        if (!$r || $r['expires']<time() || !empty($r['used']) || $r['attempts']>=5 || !hash_equals($r['browser_hash'],hash('sha256',$browser)) || !hash_equals($r['csrf_hash'],hash('sha256',$a['csrf']))) return new FlodoOAuthError('invalid_request','Authorization expired. Connect again from ChatGPT.');
        $suffix=['state'=>$r['state'],'iss'=>oauthURLs()['issuer']];
        if ($a['decision']==='deny'){$r['used']=true;oauthPut('request',$hash,$r);return ['redirect'=>$r['redirect_uri'].'?'.http_build_query(['error'=>'access_denied']+$suffix)];}
        if ($a['decision']!=='allow') return new FlodoOAuthError('invalid_request','Invalid authorization decision');
        $key=is_string($a['api_key']??null)?mcpAuthenticate('',trim($a['api_key'])):null;
        if (!$key || (in_array('tasks:write',$r['scopes'],true)&&!in_array('write',$key['scopes'],true))) {
            $r['attempts']++;oauthPut('request',$hash,$r);return new FlodoOAuthError('access_denied','Ключ не подошёл или не разрешает запрошенные действия.',403);
        }
        $code=oauthRandom();$r['used']=true;oauthPut('request',$hash,$r);
        oauthPut('code',hash('sha256',$code),['client_id'=>$r['client_id'],'redirect_uri'=>$r['redirect_uri'],'challenge'=>$r['challenge'],'resource'=>$r['resource'],'scopes'=>$r['scopes'],'key_id'=>$key['id'],'expires'=>time()+120]);
        return ['redirect'=>$r['redirect_uri'].'?'.http_build_query(['code'=>$code]+$suffix)];
    });
    if($result instanceof FlodoOAuthError)throw $result;return $result;
}
function oauthKeyActive(string $id,array $scopes): bool {
    $q=db()->prepare('SELECT value FROM meta WHERE key=?');$q->execute(['mcp-key:'.$id]);$raw=$q->fetchColumn();if($raw===false)return false;$key=json_decode($raw,true);
    return in_array('read',$key['scopes'],true) && (!in_array('tasks:write',$scopes,true)||in_array('write',$key['scopes'],true));
}
function oauthGrantActive(string $id): bool {
    $g=oauthGet('grant',$id);return $g && empty($g['revoked']) && $g['expires']>time() && oauthKeyActive($g['key_id'],$g['scopes']);
}
function oauthIssue(array $grant,string $family): array {
    $access='flodo_at_'.oauthRandom();$refresh='flodo_rt_'.oauthRandom();
    oauthPut('access',hash('sha256',$access),['family'=>$family,'client_id'=>$grant['client_id'],'key_id'=>$grant['key_id'],'resource'=>$grant['resource'],'scopes'=>$grant['scopes'],'issuer'=>oauthURLs()['issuer'],'expires'=>min(time()+3600,$grant['expires'])]);
    oauthPut('refresh',hash('sha256',$refresh),['family'=>$family,'client_id'=>$grant['client_id'],'resource'=>$grant['resource'],'scopes'=>$grant['scopes'],'used'=>false,'expires'=>$grant['expires']]);
    return ['access_token'=>$access,'refresh_token'=>$refresh,'token_type'=>'Bearer','expires_in'=>min(3600,$grant['expires']-time()),'scope'=>implode(' ',$grant['scopes'])];
}
function oauthExchange(array $a): array {
    if (!is_string($a['client_id']??null)) throw new FlodoOAuthError('invalid_client','client_id is required',401);
    oauthClient($a['client_id']);
    if(isset($a['client_secret']))throw new FlodoOAuthError('invalid_client','This public client uses PKCE without a client secret',401);
    if (!is_string($a['resource']??null)) throw new FlodoOAuthError('invalid_target','resource is required');oauthResource($a['resource']);
    $result=oauthTransaction(function()use($a){
        if (($a['grant_type']??null)==='authorization_code') {
            if(!is_string($a['code']??null)||!is_string($a['redirect_uri']??null)||!is_string($a['code_verifier']??null)||!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$a['code_verifier']))return new FlodoOAuthError('invalid_grant','Invalid code exchange');
            $hash=hash('sha256',$a['code']);$c=oauthGet('code',$hash);$challenge=rtrim(strtr(base64_encode(hash('sha256',$a['code_verifier'],true)),'+/','-_'),'=');
            if(!$c||$c['expires']<time()||$c['client_id']!==$a['client_id']||$c['redirect_uri']!==$a['redirect_uri']||$c['resource']!==$a['resource']||!hash_equals($c['challenge'],$challenge)||!oauthKeyActive($c['key_id'],$c['scopes']))return new FlodoOAuthError('invalid_grant','Authorization code invalid or expired');
            if(!empty($c['used'])){if(!empty($c['family'])&&($g=oauthGet('grant',$c['family']))){$g['revoked']=true;oauthPut('grant',$c['family'],$g);}return new FlodoOAuthError('invalid_grant','Authorization code already used');}
            $family=bin2hex(random_bytes(16));$g=['client_id'=>$c['client_id'],'key_id'=>$c['key_id'],'resource'=>$c['resource'],'scopes'=>$c['scopes'],'expires'=>time()+30*86400,'revoked'=>false];oauthPut('grant',$family,$g);
            $c['used']=true;$c['family']=$family;oauthPut('code',$hash,$c);return oauthIssue($g,$family);
        }
        if (($a['grant_type']??null)==='refresh_token') {
            if(!is_string($a['refresh_token']??null))return new FlodoOAuthError('invalid_grant','Refresh token required');
            $hash=hash('sha256',$a['refresh_token']);$r=oauthGet('refresh',$hash);
            if(!$r||$r['expires']<time()||$r['client_id']!==$a['client_id']||$r['resource']!==$a['resource']||!oauthGrantActive($r['family']))return new FlodoOAuthError('invalid_grant','Refresh token invalid or expired');
            $g=oauthGet('grant',$r['family']);
            if($r['used']){$g['revoked']=true;oauthPut('grant',$r['family'],$g);return new FlodoOAuthError('invalid_grant','Refresh token reuse detected');}
            $scopes=$r['scopes'];
            if(isset($a['scope'])){if(!is_string($a['scope']))return new FlodoOAuthError('invalid_scope','Invalid scope');$scopes=oauthScopes($a['scope']);if(array_diff($scopes,$r['scopes']))return new FlodoOAuthError('invalid_scope','Refresh cannot increase scopes');}
            $r['used']=true;oauthPut('refresh',$hash,$r);$g['scopes']=$scopes;
            return oauthIssue($g,$r['family']);
        }
        return new FlodoOAuthError('unsupported_grant_type','Use authorization_code or refresh_token');
    });
    if($result instanceof FlodoOAuthError)throw $result;return $result;
}
function oauthAuthenticate(string $token): ?array {
    if(!preg_match('/^flodo_at_[A-Za-z0-9_-]{43}$/D',$token))return null;
    $a=oauthGet('access',hash('sha256',$token));if(!$a||$a['expires']<=time()||!oauthGrantActive($a['family']))return null;
    $u=oauthURLs();if($a['issuer']!==$u['issuer']||$a['resource']!==$u['resource'])return null;
    return ['id'=>$a['key_id'],'scopes'=>in_array('tasks:write',$a['scopes'],true)?['read','write']:['read'],'oauth_family'=>$a['family']];
}
function oauthRevoke(array $a): void {
    oauthClient(is_string($a['client_id']??null)?$a['client_id']:'');
    if(!is_string($a['token']??null))throw new FlodoOAuthError('invalid_request','token is required');
    oauthTransaction(function()use($a){
        foreach(['access','refresh'] as $kind){$t=oauthGet($kind,hash('sha256',$a['token']));if($t&&$t['client_id']===$a['client_id']&&($g=oauthGet('grant',$t['family']))){$g['revoked']=true;oauthPut('grant',$t['family'],$g);}}
    });
}
function oauthEscape(string $s): string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function oauthPage(array $form,string $error=''): never {
    // Chromium sends Origin: null for form POSTs with no-referrer. Send only the
    // origin so the browser can submit without revealing the OAuth request URL.
    header('Content-Type: text/html; charset=utf-8');header('Referrer-Policy: origin');header('X-Frame-Options: DENY');header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    $write=in_array('tasks:write',$form['scopes'],true);$e='oauthEscape';
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><title>Подключить Flodo Open</title><style>*{box-sizing:border-box}body{margin:0;min-height:100svh;display:grid;place-items:center;padding:24px;background:#172b32;color:#edf3f2;font:16px/1.5 system-ui,-apple-system,sans-serif}.card{width:100%;max-width:420px;padding:28px;border:1px solid #ffffff20;border-radius:24px;background:#ffffff08}h1{font-size:25px;line-height:1.2;margin:16px 0}p{color:#b4c6c7}.mark{font-size:28px;color:#a6e2bb}label{display:block;font-size:14px;margin-bottom:8px}input{width:100%;border:1px solid #ffffff28;border-radius:12px;padding:13px;font:inherit;background:#ffffff09;color:inherit}input:focus{outline:2px solid #75bc98;outline-offset:2px}.buttons{display:flex;gap:12px;margin-top:24px}button{border:0;border-radius:999px;padding:12px 18px;font:inherit;cursor:pointer;background:#ffffff14;color:inherit}button[value=deny]{order:-1}button[value=allow]{background:#a6e2bb;color:#143026;flex:1}.error{color:#ffb3af}.small{font-size:13px}</style><main class="card"><div class="mark">✓</div><h1>Подключить Flodo Open</h1><p>Разрешить ChatGPT '.($write?'читать и изменять':'читать').' твои задачи и списки?</p><form method="post" action="'.$e(oauthURLs()['authorize']).'"><input type="hidden" name="request" value="'.$e($form['request']).'"><input type="hidden" name="csrf" value="'.$e($form['csrf']).'"><label for="key">Ключ доступа Flodo Open</label><input id="key" name="api_key" type="password" autocomplete="current-password" placeholder="flodo_mcp_…" spellcheck="false" autofocus><p class="small">Введи ключ, созданный для твоего аккаунта. Ключ не передаётся в ChatGPT — приложение получит отдельный токен доступа.</p>'.($error!==''?'<p role="alert" class="error">'.$e($error).'</p>':'').'<div class="buttons"><button name="decision" value="allow">Подключить</button><button name="decision" value="deny">Отмена</button></div></form></main></html>';exit;
}
// A browser may apply the consent form's form-action policy to an entire 303
// chain. Finish the same-origin POST before navigating to the registered callback.
function oauthReturn(string $callback): never {
    if (!str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
        header('Location: '.$callback, true, 303);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    $url = oauthEscape($callback);
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Возврат в ChatGPT</title>',
         '<meta http-equiv="refresh" content="0;url=', $url, '">',
         '<a href="', $url, '" rel="noreferrer">Вернуться в ChatGPT</a></html>';
    exit;
}
function oauthHttp(string $route): never {
    header('Cache-Control: no-store');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');
    try {
        if($route==='oauth-metadata')jsonReply(oauthMetadata());
        if($route==='oauth-resource')jsonReply(oauthResourceMetadata());
        $method=$_SERVER['REQUEST_METHOD'];
        if($route==='oauth-authorize'){
            $browser=$_COOKIE['__Host-flodo-oauth']??'';
            if($method==='GET'){
                oauthRateLimit('authorize:'.($_SERVER['REMOTE_ADDR']??'unknown'));
                if(!is_string($browser)||!preg_match('/^[A-Za-z0-9_-]{43}$/D',$browser))$browser=oauthRandom();
                $form=oauthAuthorizeRequest($_GET,$browser);setcookie('__Host-flodo-oauth',$browser,['expires'=>time()+600,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);oauthPage($form);
            }
            if($method==='POST'){
                $url = parse_url(oauthURLs()['authorize']);
                $origin = $url['scheme'].'://'.$url['host'];
                if (isset($url['port']) && $url['port'] !== 443) $origin .= ':'.$url['port'];
                if (($_SERVER['HTTP_ORIGIN'] ?? null) !== $origin) {
                    throw new FlodoOAuthError('access_denied', 'Untrusted form origin', 403);
                }
                if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)throw new FlodoOAuthError('invalid_request','Form too large',413);
                try{$result=oauthApprove($_POST,is_string($browser)?$browser:'');oauthReturn($result['redirect']);}
                catch(FlodoOAuthError $e){
                    if($e->oauthError==='access_denied' && isset($_POST['request'],$_POST['csrf']) && is_string($_POST['request']) && ($r=oauthGet('request',hash('sha256',$_POST['request']))))oauthPage(['request'=>$_POST['request'],'csrf'=>$_POST['csrf'],'scopes'=>$r['scopes']],$e->getMessage());
                    if ($e->oauthError === 'invalid_request' && str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html')) {
                        http_response_code(400);
                        header('Content-Type: text/html; charset=utf-8');
                        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
                        echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
                             '<title>Подключение Flodo Open</title><h1>Сессия этой формы завершена</h1>',
                             '<p>Вернись в ChatGPT и проверь статус Flodo Open. Если подключение ещё ожидает подтверждения, открой новую форму в ChatGPT.</p></html>';
                        exit;
                    }
                    throw $e;
                }
            }
            throw new FlodoOAuthError('invalid_request','Use GET or POST',405);
        }
        if($method!=='POST')throw new FlodoOAuthError('invalid_request','Use POST',405);
        if(!mcpOriginAllowed($_SERVER['HTTP_ORIGIN']??null))throw new FlodoOAuthError('access_denied','Untrusted origin',403);
        if(!preg_match('~^application/x-www-form-urlencoded(?:\s*;|$)~i',$_SERVER['CONTENT_TYPE']??''))throw new FlodoOAuthError('invalid_request','Use form-encoded requests',415);
        if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)throw new FlodoOAuthError('invalid_request','Request too large',413);
        oauthRateLimit('token:'.($_SERVER['REMOTE_ADDR']??'unknown'));
        if($route==='oauth-token')jsonReply(oauthExchange($_POST));
        if($route==='oauth-revoke'){oauthRevoke($_POST);jsonReply([]);}
        throw new FlodoOAuthError('invalid_request','Unknown OAuth route',404);
    }catch(FlodoOAuthError $e){jsonReply(['error'=>$e->oauthError,'error_description'=>$e->getMessage()],$e->httpStatus);}
}
