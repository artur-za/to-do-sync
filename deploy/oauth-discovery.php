<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
umask(0077);$options=getopt('',['config:','source:'],$index);
$configPath=$options['config']??__DIR__.'/config.php';$source=$options['source']??(is_dir(__DIR__.'/src')?__DIR__.'/src':__DIR__.'/../server/src');
function config(): array {static $c;return $c??=require $GLOBALS['configPath'];}
require $source.'/core.php';require $source.'/mcp.php';
try {
    $root=$argv[$index]??'';if(!str_starts_with($root,'/')||!is_dir($root))throw new RuntimeException('Pass the absolute domain document root');
    $path=trim(parse_url(oauthURLs()['issuer'],PHP_URL_PATH)??'','/');
    if(!preg_match('~^[A-Za-z0-9/_-]*$~D',$path))throw new RuntimeException('Unsupported deployment path');
    $target='/'.($path!==''?$path.'/':'').'index.php';
    $issuerPath=$path!==''?'/'.preg_quote($path,'~'):'';
    $resourcePath='/'.preg_quote(($path!==''?$path.'/':'').'index.php','~');
    $block="# BEGIN Flodo OAuth discovery\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^oauth-authorization-server".$issuerPath."/?$ ".$target."?route=oauth-metadata [L]\nRewriteRule ^oauth-protected-resource".$resourcePath."/?$ ".$target."?route=oauth-resource [L]\n</IfModule>\n# END Flodo OAuth discovery\n";
    $dir=rtrim($root,'/').'/.well-known';if(!is_dir($dir))mkdir($dir,0755);$file=$dir.'/.htaccess';
    $current=is_file($file)?file_get_contents($file):'';
    if(str_contains($current,'# BEGIN Flodo OAuth discovery'))$updated=preg_replace('~# BEGIN Flodo OAuth discovery.*?# END Flodo OAuth discovery\n?~s',$block,$current);
    else $updated=$current.($current!==''?"\n":'').$block;
    file_put_contents($file.'.next',$updated);chmod($file.'.next',0644);rename($file.'.next',$file);
    echo "OAuth well-known routes installed; unrelated rewrite rules preserved\n";
}catch(Throwable $e){fwrite(STDERR,'Discovery installation failed: '.get_class($e)."\n");exit(1);}
