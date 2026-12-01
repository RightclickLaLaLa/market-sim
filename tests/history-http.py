"""Public history boundary, compatibility and privacy over real HTTP."""
from pathlib import Path
import json
import os
import re
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

root=Path(__file__).resolve().parents[1]
php=str(Path(sys.argv[1]).resolve())
env=dict(os.environ, MARKET_DB_CONFIG=str(root/'storage/db.test.php'))
with socket.socket() as sock:
    sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
base=f'http://127.0.0.1:{port}'
server=subprocess.Popen([php,'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
checks=0


def request(params):
    url=base+'/game-api.php?'+urllib.parse.urlencode(params)
    try:
        response=urllib.request.urlopen(url,timeout=10)
    except urllib.error.HTTPError as error:
        response=error
    return response.status,json.loads(response.read()),response.headers


def check(condition,label):
    global checks
    assert condition,label
    checks+=1


try:
    for attempt in range(40):
        try:
            status,data,headers=request({'resource':'history','symbol':'NOVA','range':'all','interval':'auto'})
            break
        except OSError:
            time.sleep(.1)
    check(status==200,'anonymous history200')
    check(len(data['points'])<=1200 and len(data['gaps'])<=1200,'bounded output')
    check(data['available']['from'] is not None and data['points'],'real stored history')
    check('Set-Cookie' not in headers,'history bypasses session creation')
    check(not any(key in data for key in ['user','portfolio','membership','orders','instructions']),'history contains no private snapshot')
    common={'resource':'history','symbol':'NOVA','from':data['available']['from'],'to':data['available']['to']}
    status,explicit,_=request(dict(common,interval='auto'))
    check(status==200 and explicit['requested']['from']==common['from'],'explicit timestamp range')
    status,fine,_=request(dict(common,interval='5'))
    if status==422:
        check(fine['code']=='interval_too_fine' and isinstance(fine['suggested_interval'],int),'manual cap suggestion')
    else:
        check(status==200 and len(fine['points'])<=1200,'short fixture fits explicit5s')
    for extra in [{'symbol[]':'NOVA','symbol':None},{'from':'2026-12-01T00:00:00'}, {'interval':'1'}, {'range':'all'}]:
        query=dict(common,**extra)
        query={key:value for key,value in query.items() if value is not None}
        status,error,_=request(query)
        check(status==422 and error['code']=='invalid_history','invalid history shape rejected')
    status,error,_=request({'resource':'history','symbol':'ZZZZZZZ','range':'all'})
    check(status==404 and error['code']=='unknown_symbol','unknown stock404')
    status,lite,_=request({'view':'lite'})
    check(status==200 and lite['portfolio'] is None and lite['instructions']==[],'lite private state absent for guest')
    check(all('history' not in company for company in lite['companies']) and len(lite['events'])<=20,'lite omits series and bounds events')
    status,full,_=request({})
    check(status==200 and all('history' in company for company in full['companies']),'legacy snapshot compatibility')
    print(f'PASS: {checks} public history HTTP, privacy and compatibility assertions')
finally:
    server.terminate();server.wait(timeout=5)
