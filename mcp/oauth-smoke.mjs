import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {Client} from '@modelcontextprotocol/sdk/client/index.js';
import {auth,discoverOAuthServerInfo} from '@modelcontextprotocol/sdk/client/auth.js';
import {StreamableHTTPClientTransport} from '@modelcontextprotocol/sdk/client/streamableHttp.js';
if(!process.env.FLODO_MCP_URL||!process.env.FLODO_MCP_TEST_API_KEY)throw new Error('Set FLODO_MCP_URL and a temporary FLODO_MCP_TEST_API_KEY');
const endpoint=new URL(process.env.FLODO_MCP_URL);
let tokens,verifier,redirect,discovery;
const state=randomUUID();
const provider={
 redirectUrl:'https://chatgpt.com/connector_platform_oauth_redirect',
 clientMetadata:{redirect_uris:['https://chatgpt.com/connector_platform_oauth_redirect'],token_endpoint_auth_method:'none',grant_types:['authorization_code','refresh_token'],response_types:['code'],scope:'tasks:read tasks:write'},
 clientInformation:()=>({client_id:'flodo-open-chatgpt'}),
 tokens:()=>tokens,saveTokens:value=>{tokens=value;},
 codeVerifier:()=>verifier,saveCodeVerifier:value=>{verifier=value;},
 redirectToAuthorization:value=>{redirect=value;},state:()=>state,
 discoveryState:()=>discovery,saveDiscoveryState:value=>{discovery=value;},
 invalidateCredentials:()=>{tokens=undefined;}
};
const unauthorized=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'});assert.equal(unauthorized.status,401);
const prm=/resource_metadata="([^"]+)"/.exec(unauthorized.headers.get('www-authenticate'))[1];
const info=await discoverOAuthServerInfo(endpoint,{resourceMetadataUrl:new URL(prm)});
assert.equal(info.authorizationServerMetadata.issuer,endpoint.origin+endpoint.pathname.replace(/\/index\.php$/,''));
assert.equal(info.authorizationServerMetadata.authorization_response_iss_parameter_supported,true);
assert.equal(await auth(provider,{serverUrl:endpoint,resourceMetadataUrl:new URL(prm)}),'REDIRECT');
assert.equal(redirect.searchParams.get('code_challenge_method'),'S256');assert.equal(redirect.searchParams.get('state'),state);
const page=await fetch(redirect);assert.equal(page.status,200);assert.equal(page.headers.get('referrer-policy'),'origin');
const cookie=page.headers.get('set-cookie').split(';')[0],html=await page.text();
const hidden=name=>new RegExp('name="'+name+'" value="([^"]+)"').exec(html)[1];
const form=new URLSearchParams({request:hidden('request'),csrf:hidden('csrf'),decision:'allow',api_key:process.env.FLODO_MCP_TEST_API_KEY});
const approved=await fetch(info.authorizationServerMetadata.authorization_endpoint,{
 method:'POST',headers:{Accept:'text/html','Content-Type':'application/x-www-form-urlencoded',Origin:redirect.origin,Cookie:cookie},body:form,redirect:'manual'
});
assert.equal(approved.status,200);
const returnPage=await approved.text();
const callback=new URL(/<a href="([^"]+)"/.exec(returnPage)[1].replaceAll('&amp;','&'));
assert.equal(callback.origin+callback.pathname,provider.redirectUrl);
assert.equal(callback.searchParams.get('state'),state);
assert.equal(callback.searchParams.get('iss'),info.authorizationServerMetadata.issuer);
assert.equal(await auth(provider,{serverUrl:endpoint,authorizationCode:callback.searchParams.get('code')}),'AUTHORIZED');assert.ok(tokens.access_token.startsWith('flodo_at_'));
console.log('PASS: official SDK discovers issuer, opens owner form, completes PKCE and validates the token response');
const client=new Client({name:'OAuth verification',version:'1.0'}),transport=new StreamableHTTPClientTransport(endpoint,{authProvider:provider});let taskID;
try{
 await client.connect(transport);const tools=await client.listTools();assert.equal(tools.tools.length,13);
 const board=await client.callTool({name:'get_board',arguments:{}});assert.equal(board.isError,false);
 taskID=randomUUID();const created=await client.callTool({name:'create_task',arguments:{task_id:taskID,title:'[OAuth MCP verification]',bucket:'later'}});assert.equal(created.isError,false);
 const deleted=await client.callTool({name:'delete_task',arguments:{task_id:taskID,expected_version:created.structuredContent.version}});assert.equal(deleted.isError,false);taskID=undefined;
 const oldRefresh=tokens.refresh_token;assert.equal(await auth(provider,{serverUrl:endpoint}),'AUTHORIZED');assert.notEqual(tokens.refresh_token,oldRefresh);
 console.log('PASS: OAuth MCP discovery, account read, temporary task create/delete, SDK refresh rotation');
}finally{
 if(taskID){const current=await client.callTool({name:'get_task',arguments:{task_id:taskID}});if(!current.isError)await client.callTool({name:'delete_task',arguments:{task_id:taskID,expected_version:current.structuredContent.version}});}
 await client.close();
}
const revoked=await fetch(info.authorizationServerMetadata.revocation_endpoint,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({client_id:'flodo-open-chatgpt',token:tokens.access_token})});assert.equal(revoked.status,200);
const after=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json',Authorization:'Bearer '+tokens.access_token},body:'{}'});assert.equal(after.status,401);
console.log('PASS: revoked OAuth token rejected; temporary task removed');
