<?php
/** SSH installer: read a replacement BotFather token from private stdin. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
umask(0077);
$path = realpath($argv[1] ?? '');
if ($argc !== 2 || !$path || !is_file($path)) {
    fwrite(STDERR,"Usage: php rotate-bot-token.php /absolute/private/config.php < private-input\n");
    exit(2);
}
$replacement = trim((string)fgets(STDIN, 256));
if (!preg_match('/^([1-9][0-9]{4,}):[A-Za-z0-9_-]{30,}$/D', $replacement, $parts)) {
    fwrite(STDERR,"Invalid token format.\n");
    exit(2);
}
$lock = fopen(dirname($path).'/.bot-rotation.lock','c');
if (!$lock || !flock($lock,LOCK_EX)) exit(1);
$config = require $path;
if (!is_array($config) || !isset($config['bot_token']) ||
    $parts[1] !== explode(':',$config['bot_token'],2)[0]) {
    fwrite(STDERR,"Token belongs to a different bot.\n");
    exit(1);
}
$ch = curl_init('https://api.telegram.org/bot'.$replacement.'/getMe');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12]);
if (!empty($config['telegram_api_ip'])) {
    curl_setopt($ch,CURLOPT_RESOLVE,['api.telegram.org:443:'.$config['telegram_api_ip']]);
}
$identity = json_decode((string)curl_exec($ch),true);
if (curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200 || !($identity['ok'] ?? false)
    || (string)($identity['result']['id'] ?? '')!==$parts[1]) {
    fwrite(STDERR,"Telegram did not verify the replacement for this bot.\n");
    exit(1);
}
if (hash_equals($config['bot_token'],$replacement)) {
    echo "Current credential verified.\n";
    exit;
}
$config['bot_token']=$replacement;
$tmp=tempnam(dirname($path),'.bot-');
if ($tmp===false) exit(1);
try {
    $source="<?php\nreturn ".var_export($config,true).";\n";
    if (file_put_contents($tmp,$source)!==strlen($source) || !chmod($tmp,0600) ||
        (require $tmp)!==$config || !rename($tmp,$path)) {
        throw new RuntimeException('Could not install verified token');
    }
} finally {
    if (is_file($tmp)) unlink($tmp);
}
echo "Replacement verified for the same bot and installed.\n";
