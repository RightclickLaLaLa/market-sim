"""Mandatory account: no anonymous snapshots/demo, unique canonical username, own-only access."""
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request
import uuid

root=Path(__file__).resolve().parents[1];php=str(Path(sys.argv[1]).resolve())
env=dict(os.environ,MARKET_DB_CONFIG=str(root/'storage/db.test.php'))
with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
base=f'http://127.0.0.1:{port}'
server=subprocess.Popen([php,'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
try:
    def session():
        client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        for _ in range(30):
            try:html=client.open(base,timeout=1).read().decode();break
            except OSError:time.sleep(.1)
        token=re.search(r'name="csrf-token" content="([a-f0-9]+)"',html).group(1)
        def call(payload=None,suffix='',csrf=token):
            req=urllib.request.Request(base+'/game-api.php'+suffix,data=None if payload is None else json.dumps(payload).encode(),headers={'Content-Type':'application/json','X-CSRF-Token':csrf})
            try:r=client.open(req,timeout=5)
            except urllib.error.HTTPError as e:r=e
            return r.status,json.loads(r.read())
        return call,client,html
    call,client,html=session()
    assert call()[0]==200 and call()[1]['user'] is None,'Anonymous public market is readable'
    assert call(suffix='?resource=api_keys')[0]==401
    assert 'data-action="demo"' not in html,'No visitor trial entry'
    assert call({'action':'demo'})[0] in (403,422),'Demo API must be disabled'
    assert call({'action':'join'})[0]==401
    username='access_'+uuid.uuid4().hex[:12]
    register={'action':'register','name':username,'password':'test-password'}
    assert call(register,csrf='wrong')[0]==403
    status,user=call(register);assert status==200,user
    assert user['user']['username']==username
    assert call()[0]==200
    other,_,_=session()
    assert other(dict(register,name=username.upper()))[0]==409,'Case-insensitive uniqueness'
    assert other(dict(register,name=''))[0]==422
    assert other({'action':'login','name':username,'password':'wrong'})[0]==401
    assert call({'action':'logout'})[0]==200
    assert call()[0]==200 and call()[1]['user'] is None
    assert call({'action':'login','name':username.upper(),'password':'test-password'})[0]==200
    assert call()[1]['user']['username']==username
    # The file-based event lab was removed (2026-12-05); its old addresses must stay closed.
    for path in ['/api.php','/event-lab.php']:
        anonymous=urllib.request.build_opener()
        try:r=anonymous.open(base+path,timeout=5)
        except urllib.error.HTTPError as e:r=e
        assert r.status in (401,403,404),f'{path} must not bypass registration'
    legacy_sid='oldguest'+uuid.uuid4().hex
    subprocess.run([php,str(root/'tests/create-old-session.php'),legacy_sid],env=env,check=True,capture_output=True)
    legacy_req=urllib.request.Request(base+'/game-api.php',headers={'Cookie':'PHPSESSID='+legacy_sid})
    try:legacy_response=urllib.request.urlopen(legacy_req,timeout=5)
    except urllib.error.HTTPError as e:legacy_response=e
    assert legacy_response.status==200 and json.loads(legacy_response.read())['user'] is None,'Old demo session cannot authenticate'
    print('PASS: public browsing, private account operations, canonical username uniqueness, login/session, legacy gates')
finally:server.terminate();server.wait(timeout=5)
