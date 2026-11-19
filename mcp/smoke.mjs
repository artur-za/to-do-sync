import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {Client} from '@modelcontextprotocol/sdk/client/index.js';
import {StreamableHTTPClientTransport} from '@modelcontextprotocol/sdk/client/streamableHttp.js';
if(!process.env.FLODO_MCP_URL||!process.env.FLODO_MCP_API_KEY)throw new Error('Set FLODO_MCP_URL and FLODO_MCP_API_KEY');
const url=new URL(process.env.FLODO_MCP_URL);
const transport=new StreamableHTTPClientTransport(url,{requestInit:{headers:{Authorization:'Bearer '+process.env.FLODO_MCP_API_KEY}}});
const client=new Client({name:'Flodo MCP integration verification',version:'1.0.0'});
const call=async(name,args={})=>{const r=await client.callTool({name,arguments:args});assert.equal(r.isError,false,`Tool failed: ${name}`);return r.structuredContent??JSON.parse(r.content[0].text);};
let createdID,deleted=false;
try {
 await client.connect(transport);assert.equal(client.getServerVersion().name,'flodo-open');
 const tools=await client.listTools();assert.equal(tools.tools.length,13);
 const board=await call('get_board');assert.equal(board.timezone,'Europe/Moscow');
 const list=await call('list_tasks',{limit:1});assert.ok(Array.isArray(list.tasks));
 console.log('PASS: official MCP SDK initialize, discovery, account reads');
 if(process.argv.includes('--read-only'))process.exitCode=0;
 else {
  createdID=randomUUID();let r=await call('create_task',{task_id:createdID,title:'[MCP integration verification]',note:'Disposable integration fixture',bucket:'later'});
  assert.equal(r.task.bucket,'later');let v=r.version;
  r=await call('update_task',{task_id:createdID,expected_version:v,title:'[MCP integration verified]',due_date:'2030-12-31T12:00:00Z'});assert.equal(r.task.bucket,'later');v=r.version;
  const stale=await client.callTool({name:'update_task',arguments:{task_id:createdID,expected_version:v-1,title:'Must not overwrite'}});assert.equal(stale.isError,true);
  r=await call('move_task',{task_id:createdID,expected_version:v,bucket:'week'});v=r.version;assert.equal(r.task.bucket,'week');
  r=await call('complete_task',{task_id:createdID,expected_version:v});v=r.version;assert.equal(r.task.bucket,'done');
  r=await call('reopen_task',{task_id:createdID,expected_version:v});v=r.version;assert.equal(r.task.bucket,'week');
  r=await call('delete_task',{task_id:createdID,expected_version:v});deleted=true;assert.equal(r.recoverable,true);
  r=await call('restore_task',{task_id:createdID,expected_version:r.version});deleted=false;assert.equal(r.task.bucket,'week');
  console.log('PASS: create, update, stale-write refusal, explicit move, complete, reopen, delete and restore');
 }
}finally{
 if(createdID&&!deleted){const r=await call('get_task',{task_id:createdID});await call('delete_task',{task_id:createdID,expected_version:r.version});console.log('PASS: only temporary fixture task removed');}
 await client.close();
}
