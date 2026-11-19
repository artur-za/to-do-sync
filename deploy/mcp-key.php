<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
umask(0077);
$options=getopt('',['config:','source:'],$index);
$configPath=$options['config']??__DIR__.'/config.php';
$source=$options['source']??(is_dir(__DIR__.'/src')?__DIR__.'/src':__DIR__.'/../server/src');
function config(): array {static $c;return $c??=require $GLOBALS['configPath'];}
require $source.'/core.php';require $source.'/mcp.php';
try {
    $action=$argv[$index]??'list';
    if ($action==='create') {
        if (stream_isatty(STDOUT)) throw new RuntimeException('Secret output: redirect stdout to a private file, not a terminal.');
        $label=$argv[$index+1]??'';$readOnly=in_array('--read-only',array_slice($argv,$index+2),true);
        $result=mcpCreateKey($label,$readOnly);
    } elseif ($action==='list') $result=['keys'=>mcpListKeys()];
    elseif ($action==='revoke') $result=['revoked'=>mcpRevokeKey($argv[$index+1]??'')];
    else throw new RuntimeException('Actions: create LABEL [--read-only] | list | revoke ID');
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $e) {fwrite(STDERR,'MCP key operation failed: '.get_class($e)."\n");exit(1);}
