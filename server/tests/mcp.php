<?php
declare(strict_types=1);
$testDir=sys_get_temp_dir().'/flodo-mcp-tests-'.bin2hex(random_bytes(6));
function config(): array {global $testDir;return ['data_dir'=>$testDir,'database_url'=>getenv('TEST_DATABASE_URL')?:null,'timezone'=>'Europe/Moscow','mini_app_url'=>'https://example.com/mini/'];}
require (getenv('FLODO_TEST_CORE')?:__DIR__.'/../src/core.php');require __DIR__.'/../src/mcp.php';
if (!function_exists('postgres')) {function postgres(): bool {return false;}}
$checks=0;
function check(bool $condition,string $label): void {global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;}
function callTool(string $name,array $args=[]): array {global $principal;$r=mcpCallTool($name,$args,$principal);check(!$r['isError'],'tool '.$name);return $r['structuredContent'];}
function rpc(array $message): ?array {global $principal;return mcpDispatch(json_decode(json_encode($message,JSON_THROW_ON_ERROR),false,64,JSON_THROW_ON_ERROR),$principal);}
$ids=[];$listID=null;
try {
 $key=mcpCreateKey('Test key');$principal=mcpAuthenticate('Bearer '.$key['api_key']);check($principal!==null,'Bearer key works');
 check(mcpAuthenticate('', $key['api_key'])!==null,'custom header works');
 check(mcpAuthenticate('Bearer '.$key['api_key'].'x')===null,'bad key rejected');
 check(mcpAuthenticate('Bearer '.$key['api_key'],$key['api_key'])===null,'ambiguous credentials rejected');
 check(mcpAuthenticate('Bearer not-the-mcp-key')===null,'sync-like key not accepted');
 $meta=db()->query("SELECT value FROM meta WHERE key LIKE 'mcp-key:%'")->fetchAll();check(!str_contains(json_encode($meta),$key['api_key']),'only key hashes stored');
 check(!isset(mcpListKeys()[0]['hash']),'list keys hides hash');
 check(mcpOriginAllowed(null)&&mcpOriginAllowed('https://example.com')&&!mcpOriginAllowed('https://evil.example')&&!mcpOriginAllowed('null'),'origin allowlist');
 $init=rpc(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-11-25','capabilities'=>new stdClass(),'clientInfo'=>['name'=>'test','version'=>'1']]]);
 check($init['result']['protocolVersion']===FLODO_MCP_VERSION,'version negotiation');
 check(rpc(['jsonrpc'=>'2.0','id'=>2,'method'=>'ping'])['result'] instanceof stdClass,'ping object');
 check(rpc(['jsonrpc'=>'2.0','method'=>'notifications/initialized'])===null,'notification 202/no reply');
 check(rpc(['jsonrpc'=>'2.0','id'=>3,'method'=>'unknown'])['error']['code']===-32601,'unknown method');
 check(rpc(['jsonrpc'=>'2.0','id'=>4,'method'=>'tools/call','params'=>['name'=>'list_tasks','arguments'=>['extra'=>1]]])['error']['code']===-32602,'unknown argument');
 check(mcpDispatch([], $principal)['error']['code']===-32600,'no batch');
 $readonly=mcpCreateKey('Read only',true);$rp=mcpAuthenticate('Bearer '.$readonly['api_key']);check(count(mcpTools($rp))===4,'read-only discovery');
 $bad=false;try{mcpCallTool('create_task',['title'=>'Forbidden'],$rp);}catch(InvalidArgumentException){$bad=true;}check($bad,'read-only writes refused');
 $list=callTool('create_list',['name'=>'MCP list']);$listID=$list['list']['id'];
 $a=callTool('create_task',['title'=>'MCP first','note'=>'Initial note','list_id'=>$listID]);$id=$a['task']['id'];$ids[]=$id;
 check($a['task']['bucket']==='later','undated creation later');$rev=revision();
 check(callTool('create_task',['task_id'=>$id,'title'=>'MCP first','note'=>'Initial note','list_id'=>$listID])['version']===$a['version']&&revision()===$rev,'explicit UUID retry');
 $bad=mcpCallTool('create_task',['task_id'=>$id,'title'=>'Different'],$principal);check($bad['isError']&&$bad['structuredContent']['error']==='id_exists','no UUID overwrite');
 $future='2030-12-31T12:00:00Z';
 $b=callTool('update_task',['task_id'=>$id,'expected_version'=>$a['version'],'due_date'=>$future,'reminder'=>'2030-12-31T11:00:00+03:00']);
 check($b['task']['bucket']==='later'&&$b['task']['reminder']==='2030-12-31T08:00:00Z','date edit preserves column, timezone normalized');
 $bad=mcpCallTool('update_task',['task_id'=>$id,'expected_version'=>$a['version'],'note'=>'Stale'],$principal);check($bad['isError']&&$bad['structuredContent']['error']==='version_conflict'&&record('task',$id)['value']['note']==='Initial note','stale writes refused');
 $bad=mcpCallTool('update_task',['task_id'=>$id,'expected_version'=>$b['version'],'title'=>'Partial change','due_date'=>'2030-02-31T12:00:00Z'],$principal);check($bad['isError']&&record('task',$id)['value']['title']==='MCP first','invalid date rolls back entire write');
 $r=record('task',$id);$image=['id'=>uuid(),'dataURL'=>'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6wAAAAABJRU5ErkJggg=='];$r['value']['images']=[$image];$r['value']['noteData']='legacy-rtfd';$r=writeRecord('task',$id,$r['value']);
 $c=callTool('update_task',['task_id'=>$id,'expected_version'=>$r['version'],'note'=>'New note']);check(record('task',$id)['value']['images']===[$image]&&!isset(record('task',$id)['value']['noteData']),'note edits preserve images');
 $response=mcpCallTool('get_task',['task_id'=>$id,'include_images'=>true],$principal);check(count($response['content'])===2&&$response['content'][1]['mimeType']==='image/png'&&!isset($response['structuredContent']['task']['images'][0]['dataURL']),'image blocks on request');
 $c=callTool('move_task',['task_id'=>$id,'expected_version'=>$c['version'],'bucket'=>'today']);check($c['task']['bucket']==='today','explicit move');
 writeRecord('settings',FLODO_MCP_SETTINGS,['pinnedTaskID'=>$id]);
 $c=callTool('complete_task',['task_id'=>$id,'expected_version'=>$c['version']]);check($c['task']['bucket']==='done'&&record('settings',FLODO_MCP_SETTINGS)['value']['pinnedTaskID']===null,'completion clears pin');
 $c=callTool('reopen_task',['task_id'=>$id,'expected_version'=>$c['version']]);check($c['task']['bucket']==='today','reopen previous column');
 $d=callTool('delete_task',['task_id'=>$id,'expected_version'=>$c['version']]);check(record('task',$id)['deleted']&&$d['recoverable'],'tombstone and undo');
 $c=callTool('restore_task',['task_id'=>$id,'expected_version'=>$d['version']]);check($c['task']['images'][0]['id']===$image['id']&&$c['task']['bucket']==='today','restore all fields');
 $extra=callTool('create_task',['title'=>'MCP second','bucket'=>'week']);$ids[]=$extra['task']['id'];
 check(callTool('list_tasks',['bucket'=>'today','query'=>'MCP first'])['total']===1,'filters and search');
 $page=callTool('list_tasks',['query'=>'MCP','limit'=>1]);check($page['next_offset']===1,'pagination');
 $rev=revision();rpc(['jsonrpc'=>'2.0','method'=>'tools/call','params'=>['name'=>'create_task','arguments'=>['title'=>'Notification must not write']]]);check(revision()===$rev,'notifications cannot mutate');
 $bad=mcpCallTool('move_task',['task_id'=>$id,'expected_version'=>$c['version'],'bucket'=>'later','before_task_id'=>$extra['task']['id']],$principal);check($bad['isError']&&record('task',$id)['value']['bucket']==='today','invalid destination no partial move');
 $oldVersion=$list['version'];$list=callTool('update_list',['list_id'=>$listID,'expected_version'=>$oldVersion,'name'=>'Renamed']);check($list['list']['name']==='Renamed','list edit');
 check(mcpRevokeKey($readonly['id'])&&mcpAuthenticate('Bearer '.$readonly['api_key'])===null,'revocation immediate');
 mcpRevokeKey($key['id']);$bad=mcpCallTool('update_task',['task_id'=>$id,'expected_version'=>$c['version'],'title'=>'Revoked change'],$principal);check($bad['isError']&&record('task',$id)['value']['title']==='MCP first','key revocation under write lock rolls back');
 echo "PASS: $checks MCP assertions\n";
} finally {
 if(isset($key))mcpRevokeKey($key['id']);if(isset($readonly))mcpRevokeKey($readonly['id']);
 // The PostgreSQL target is isolated CI data; clean only our own fixture rows.
 if(postgres()){
  foreach($ids as $id){db()->prepare('DELETE FROM records WHERE kind=? AND id=?')->execute(['task',$id]);db()->prepare('DELETE FROM conflicts WHERE record_id=?')->execute([$id]);}
  if($listID)db()->prepare('DELETE FROM records WHERE kind=? AND id=?')->execute(['list',$listID]);
 } else {foreach(glob($testDir.'/*')?:[] as $f)unlink($f);if(is_dir($testDir))rmdir($testDir);}
}
