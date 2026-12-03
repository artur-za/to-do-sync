"""Exercise the real PHP entrypoints without Telegram network calls or real data."""
import importlib.util
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request

ROOT=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('prepare_http',ROOT/'deploy/prepare.py')
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

@unittest.skipUnless(shutil.which('php'),'PHP CLI needed for HTTP integration')
class HTTPTests(unittest.TestCase):
    def start_server(self,root,env=None):
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(root)],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        self.addCleanup(lambda: (proc.terminate(),proc.wait(timeout=5)))
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1',port),timeout=.1):break
            except OSError:time.sleep(.03)
        return f'http://127.0.0.1:{port}'
    def request(self,base,path,body=None,headers=None):
        req=urllib.request.Request(base+path,data=None if body is None else json.dumps(body).encode(),headers=headers or {})
        try:
            with urllib.request.urlopen(req,timeout=5) as r:return r.status,r.read(),r.headers
        except urllib.error.HTTPError as e:return e.code,e.read(),e.headers
    def test_sqlite_installed_api_and_public_boundaries(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp);settings=root/'settings.json'
            settings.write_text(json.dumps({'public_url':'https://example.com','owner_id':'123456','bot_username':'example_test_bot','bot_token':'123456:'+('a'*35)}))
            bundle=m.prepare(settings,root/'bundle');public=root/'public';private=root/'private'
            subprocess.run(['php',str(bundle/'install.php'),str(public),str(private)],check=True,capture_output=True)
            base=self.start_server(public)
            self.assertEqual(self.request(base,'/index.php?route=health')[0],200)
            for route in ['sync','mini-sync','webhook']:
                self.assertEqual(self.request(base,'/index.php?route='+route,{})[0],401)
            token=json.loads(settings.read_text())['sync_token']
            code,data,_=self.request(base,'/index.php?route=sync',{'operations':[]},{'Authorization':'Bearer '+token})
            self.assertEqual(code,200);self.assertEqual(json.loads(data)['records'],[])
            code,data,headers=self.request(base,'/mini/index.php')
            self.assertEqual(code,200);self.assertIn('Content-Security-Policy',headers)
            for path in ['/private/config.php','/data/flodo.sqlite','/server/src/core.php','/.env']:
                self.assertEqual(self.request(base,path)[0],404)
    def test_mcp_streamable_http_api_key_and_isolation(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp);settings=root/'settings.json'
            settings.write_text(json.dumps({'public_url':'https://example.com','owner_id':'123456','bot_username':'example_test_bot','bot_token':'123456:'+('a'*35)}))
            bundle=m.prepare(settings,root/'bundle');public=root/'public';private=root/'private'
            subprocess.run(['php',str(bundle/'install.php'),str(public),str(private)],check=True,capture_output=True)
            def create_key(read_only=False):
                command=['php',str(private/'mcp-key.php'),'create','HTTP test']
                if read_only:command.append('--read-only')
                return json.loads(subprocess.check_output(command))
            key=create_key();read_only=create_key(True)
            base=self.start_server(public);path='/index.php?route=mcp'
            headers={'Authorization':'Bearer '+key['api_key'],'Content-Type':'application/json','Accept':'application/json, text/event-stream'}
            init={'jsonrpc':'2.0','id':1,'method':'initialize','params':{'protocolVersion':'2025-06-18','capabilities':{},'clientInfo':{'name':'HTTP test','version':'1'}}}
            code,data,_=self.request(base,path,init)
            self.assertEqual(code,401);self.assertNotIn(b'oauth',data.lower())
            self.assertEqual(self.request(base,path,init,dict(headers,Authorization='Bearer invalid'))[0],401)
            self.assertEqual(self.request(base,path,init,dict(headers,Origin='https://evil.example'))[0],403)
            self.assertEqual(self.request(base,path,init,{**headers,'MCP-Protocol-Version':'unsupported'})[0],400)
            self.assertEqual(self.request(base,path,None,headers)[0],405)
            code,data,_=self.request(base,path,init,headers)
            self.assertEqual(code,200);self.assertEqual(json.loads(data)['result']['serverInfo']['name'],'flodo-open')
            code,data,_=self.request(base,path,{'jsonrpc':'2.0','method':'notifications/initialized'},headers)
            self.assertEqual(code,202);self.assertEqual(data,b'')
            listing={'jsonrpc':'2.0','id':2,'method':'tools/list'}
            tools=json.loads(self.request(base,path,listing,headers)[1])['result']['tools']
            self.assertGreater(len(tools),8)
            ro_headers=dict(headers,Authorization='Bearer '+read_only['api_key'])
            ro_tools=json.loads(self.request(base,path,listing,ro_headers)[1])['result']['tools']
            self.assertEqual(len(ro_tools),4)
            self.assertTrue(all(t['annotations']['readOnlyHint'] for t in ro_tools))
            create={'jsonrpc':'2.0','id':3,'method':'tools/call','params':{'name':'create_task','arguments':{'title':'HTTP task'}}}
            self.assertEqual(json.loads(self.request(base,path,create,ro_headers)[1])['error']['code'],-32602)
            task=json.loads(self.request(base,path,create,headers)[1])['result']['structuredContent']
            self.assertEqual(task['task']['bucket'],'later')
            sync_token=json.loads(settings.read_text())['sync_token']
            snapshot=json.loads(self.request(base,'/index.php?route=sync',{'operations':[]},{'Authorization':'Bearer '+sync_token})[1])
            self.assertEqual(snapshot['records'][0]['value']['id'],task['task']['id'])
            self.assertEqual(self.request(base,path,init,dict(headers,Authorization='Bearer '+sync_token))[0],401)
            self.assertEqual(self.request(base,'/index.php?route=sync',{'operations':[]},headers)[0],401)
            subprocess.run(['php',str(private/'mcp-key.php'),'revoke',key['id']],check=True,capture_output=True)
            self.assertEqual(self.request(base,path,init,headers)[0],401)

    def test_oauth_browser_form_pkce_and_mcp_token(self):
        import base64,hashlib,html,re,urllib.parse
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp);settings=root/'settings.json'
            settings.write_text(json.dumps({'public_url':'https://example.com','mini_app_url':'https://mini.example.com','owner_id':'123456','bot_username':'example_test_bot','bot_token':'123456:'+('a'*35)}))
            bundle=m.prepare(settings,root/'bundle');public=root/'public';private=root/'private'
            subprocess.run(['php',str(bundle/'install.php'),str(public),str(private)],check=True,capture_output=True)
            key=json.loads(subprocess.check_output(['php',str(private/'mcp-key.php'),'create','OAuth HTTP test']))
            base=self.start_server(public)
            _,body,headers=self.request(base,'/index.php?route=mcp')
            self.assertIn('resource_metadata=',headers['WWW-Authenticate'])
            code,body,_=self.request(base,'/index.php?route=oauth-metadata');metadata=json.loads(body)
            self.assertEqual(code,200);self.assertEqual(metadata['issuer'],'https://example.com')
            self.assertEqual(metadata['code_challenge_methods_supported'],['S256'])
            verifier='v'*64;challenge=base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip('=')
            args={'client_id':'flodo-open-chatgpt','redirect_uri':'https://chatgpt.com/connector_platform_oauth_redirect','response_type':'code','state':'state-for-http-test','code_challenge':challenge,'code_challenge_method':'S256','resource':'https://example.com/index.php?route=mcp','scope':'tasks:read tasks:write'}
            code,body,headers=self.request(base,'/index.php?route=oauth-authorize&'+urllib.parse.urlencode(args))
            self.assertEqual(code,200);self.assertIn(b'type="password"',body);self.assertEqual(headers['X-Frame-Options'],'DENY')
            self.assertEqual(headers.get_all('Referrer-Policy'),['origin'])
            self.assertIn('HttpOnly',headers['Set-Cookie']);self.assertIn('; secure;',headers['Set-Cookie'].lower())
            cookie=headers['Set-Cookie'].split(';')[0]
            fields={name:html.unescape(re.search('name="'+name+'" value="([^"]+)"',body.decode()).group(1)) for name in ['request','csrf']}
            fields.update(api_key=key['api_key'],decision='allow')
            class NoRedirect(urllib.request.HTTPRedirectHandler):
                def redirect_request(self,*args,**kwargs):return None
            opener=urllib.request.build_opener(NoRedirect())
            def form_request(path,values,cookie_value=None,origin=None,accept=None):
                h={'Content-Type':'application/x-www-form-urlencoded'}
                if cookie_value:h['Cookie']=cookie_value
                if origin is not None:h['Origin']=origin
                if accept:h['Accept']=accept
                req=urllib.request.Request(base+path,data=urllib.parse.urlencode(values).encode(),headers=h)
                try:
                    with opener.open(req,timeout=5) as r:return r.status,r.read(),r.headers
                except urllib.error.HTTPError as e:return e.code,e.read(),e.headers
            authorize='/index.php?route=oauth-authorize'
            for origin in [None,'null','https://mini.example.com']:
                self.assertEqual(form_request(authorize,fields,cookie,origin)[0],403)
            self.assertEqual(form_request(authorize,fields,origin='https://example.com')[0],400)
            self.assertEqual(form_request(authorize,dict(fields,csrf='invalid'),cookie,'https://example.com')[0],400)
            code,body,headers=form_request(authorize,fields,cookie,'https://example.com','text/html')
            self.assertEqual(code,200)
            self.assertEqual(headers['Cache-Control'],'no-store')
            self.assertNotIn(key['api_key'].encode(),body)
            callback=html.unescape(re.search(r'<a href="([^"]+)"',body.decode()).group(1))
            self.assertIn(('content="0;url='+html.escape(callback,quote=True)+'"').encode(),body)
            self.assertEqual(callback.split('?')[0],args['redirect_uri'])
            self.assertEqual(headers['Referrer-Policy'],'no-referrer')
            code,reused,_=form_request(authorize,fields,cookie,'https://example.com','text/html')
            self.assertEqual(code,400)
            self.assertIn('Вернись в ChatGPT'.encode(),reused)
            self.assertNotIn(key['api_key'].encode(),reused)
            returned=urllib.parse.parse_qs(urllib.parse.urlsplit(callback).query)
            self.assertEqual(returned['iss'],['https://example.com']);self.assertEqual(returned['state'],[args['state']])
            exchange={'client_id':args['client_id'],'grant_type':'authorization_code','code':returned['code'][0],'code_verifier':verifier,'redirect_uri':args['redirect_uri'],'resource':args['resource']}
            wrong=dict(exchange,code_verifier='x'*64);self.assertEqual(form_request('/index.php?route=oauth-token',wrong)[0],400)
            code,body,_=form_request('/index.php?route=oauth-token',exchange);self.assertEqual(code,200);tokens=json.loads(body)
            init={'jsonrpc':'2.0','id':1,'method':'initialize','params':{'protocolVersion':'2025-06-18','capabilities':{},'clientInfo':{'name':'HTTP test','version':'1'}}}
            headers={'Content-Type':'application/json','Authorization':'Bearer '+tokens['access_token']}
            self.assertEqual(self.request(base,'/index.php?route=mcp',init,headers)[0],200)
            self.assertEqual(self.request(base,'/index.php?route=sync',{'operations':[]},headers)[0],401)
            code,body,_=form_request('/index.php?route=oauth-token',{'client_id':args['client_id'],'grant_type':'refresh_token','refresh_token':tokens['refresh_token'],'resource':args['resource']})
            self.assertEqual(code,200);rotated=json.loads(body);self.assertNotEqual(tokens['refresh_token'],rotated['refresh_token'])
            self.assertEqual(form_request('/index.php?route=oauth-revoke',{'client_id':args['client_id'],'token':rotated['access_token']})[0],200)
            headers['Authorization']='Bearer '+rotated['access_token'];self.assertEqual(self.request(base,'/index.php?route=mcp',init,headers)[0],401)

    def test_vercel_entrypoints_deny_unauthenticated_calls(self):
        env=dict(os.environ,OWNER_ID='123456',BOT_TOKEN='123456:'+('a'*35),PUBLIC_URL='https://example.com',DATABASE_URL='postgresql://unused:unused@127.0.0.1/unused?sslmode=require',SYNC_TOKEN='a'*64,WEBHOOK_SECRET='b'*64,CRON_SECRET='c'*64)
        base=self.start_server(ROOT,env)
        self.assertEqual(self.request(base,'/api/index.php?route=health')[0],200)
        for route in ['sync','mini-sync','webhook']:
            self.assertEqual(self.request(base,'/api/index.php?route='+route,{})[0],401)
        self.assertEqual(self.request(base,'/api/cron.php')[0],401)
        self.assertEqual(self.request(base,'/api/cron.php',headers={'Authorization':'Bearer invalid'})[0],401)
