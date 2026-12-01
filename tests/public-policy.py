"""Public read access, registration endowment once, and no player recharge/admin privilege."""
import http.cookiejar,json,os,re,socket,subprocess,sys,time,urllib.error,urllib.request,uuid
from pathlib import Path
root=Path(__file__).resolve().parents[1];php=str(Path(sys.argv[1]).resolve());env=dict(os.environ,MARKET_DB_CONFIG=str(root/'storage/db.test.php'))
subprocess.run([php,str(root/'tests/reset-clock.php')],env=env,check=True,capture_output=True)
with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
base=f'http://127.0.0.1:{port}'
server=subprocess.Popen([php,'-S',f'127.0.0.1:{port}','-t',str(root/'public')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
try:
 client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
 for _ in range(30):
  try:html=client.open(base,timeout=1).read().decode();break
  except OSError:time.sleep(.1)
 token=re.search(r'name="csrf-token" content="([a-f0-9]+)"',html).group(1)
 def request(body=None,suffix=''):
  req=urllib.request.Request(base+'/game-api.php'+suffix,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','X-CSRF-Token':token})
  try:r=client.open(req,timeout=5)
  except urllib.error.HTTPError as e:r=e
  return r.status,json.loads(r.read())
 status,guest=request();assert status==200,'Guests must be able to view public market'
 assert len(guest['companies'])==10 and guest['user'] is None and guest['membership'] is None
 assert guest['portfolio'] is None and guest['orders']==[] and guest['funding_history']==[]
 assert request(suffix='?resource=api_keys')[0]==401
 assert request(suffix='?resource=admin')[0]==401
 assert request({'action':'order'})[0]==401
 username='policy_'+uuid.uuid4().hex[:10]
 status,user=request({'action':'register','username':username,'name':username,'password':'test-password','role':'admin'})
 assert status==200,user
 assert user['user']['role']=='player','Registration cannot choose admin role'
 account=request()[1];assert account['membership']['cash_cents']==10000000,'New account gets exactly100k'
 for _ in range(3):assert request({'action':'join'})[0]==200
 assert request()[1]['membership']['cash_cents']==10000000,'Join cannot refill cash'
 assert request({'action':'admin_grant','username':username,'amount_cents':10000000,'reason':'偽造發放','idempotency_key':str(uuid.uuid4())})[0]==403
 for action in ['deposit','topup','reset_cash','claim','recharge']:
  assert request({'action':action,'amount_cents':10000000})[0]>=400
 assert request()[1]['membership']['cash_cents']==10000000,'No public recharge action'
 assert request(suffix='?resource=admin')[0]==403
 request({'action':'logout'});assert request()[1]['user'] is None
 print('PASS: public read/private write, registration100k once, player recharge/admin escalation blocked')
finally:server.terminate();server.wait(timeout=5)
