<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
umask(0077);$options=getopt('',['config:','source:'],$index);
$configPath=$options['config']??__DIR__.'/config.php';$source=$options['source']??(is_dir(__DIR__.'/src')?__DIR__.'/src':__DIR__.'/../server/src');
function config(): array {static $c;return $c??=require $GLOBALS['configPath'];}
require $source.'/core.php';require $source.'/mcp.php';
try {
    $settings=oauthSetup($argv[$index]??'');$u=oauthURLs();
    echo json_encode(['client_id'=>$settings['client_id'],'token_endpoint_auth_method'=>'none','issuer'=>$u['issuer'],'authorization_endpoint'=>$u['authorize'],'token_endpoint'=>$u['token'],'resource_metadata'=>$u['protected'],'authorization_metadata'=>$u['metadata']],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $e){fwrite(STDERR,'OAuth setup failed: '.get_class($e)."\n");exit(1);}
