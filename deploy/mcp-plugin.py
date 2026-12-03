#!/usr/bin/env python3
"""Build a private OAuth MCP plugin package (or API-key config for compatible clients). Never accepts or packages a key."""
import argparse
import json
from pathlib import Path
import shutil
from urllib.parse import urlsplit
import zipfile

ROOT=Path(__file__).resolve().parents[1]
def build(endpoint,output,auth_type="oauth"):
    u=urlsplit(endpoint)
    if u.scheme!='https' or not u.hostname or u.username or u.password or u.fragment:
        raise ValueError('Use a verified HTTPS MCP endpoint without embedded credentials')
    from urllib.parse import parse_qsl
    if any(k.lower()!='route' or v!='mcp' for k,v in parse_qsl(u.query,keep_blank_values=True)):
        raise ValueError('Only the public route=mcp query parameter is allowed')
    if output.exists():raise ValueError('Output exists; choose a new directory')
    shutil.copytree(ROOT/'mcp/plugin-template',output)
    auth=({'type':'oauth','client':{'mode':'provided','clientId':'flodo-open-chatgpt','tokenEndpointAuthMethod':'none'},'baseScopes':['tasks:read','tasks:write'],'defaultScopes':['tasks:read','tasks:write']} if auth_type=='oauth' else {'type':'api_key','headerScheme':'bearer'})
    mcp={'$schema':'https://agent-plugins.org/schemas/1.0.0/mcp.schema.json','mcpServers':{'flodo-open':{'type':'streamable-http','url':endpoint,'extensions':{'com.openai':{'auth':auth}}}}}
    (output/'mcp.json').write_text(json.dumps(mcp,ensure_ascii=False,indent=2)+'\n')
    manifest=json.loads((output/'plugin.json').read_text())
    assert len(manifest['extensions']['com.openai']['interface']['shortDescription'])<=30
    archive=output.with_suffix('.zip')
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED) as z:
        for path in sorted(output.rglob('*')):
            if path.is_symlink():raise ValueError('Symlinks not allowed')
            if path.is_file():z.write(path,Path(output.name)/path.relative_to(output))
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    return archive
if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--auth',choices=['oauth','api-key'],default='oauth');p.add_argument('--endpoint',required=True);p.add_argument('--output',required=True,type=Path);a=p.parse_args()
    try:print(build(a.endpoint,a.output,a.auth))
    except (ValueError,OSError) as e:p.exit(1,str(e)+'\n')
