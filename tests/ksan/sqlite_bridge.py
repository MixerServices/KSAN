"""Optional test-only adapter when the runner lacks pdo_sqlite. Never used by the website."""
import sys,json,sqlite3,math
path=sys.argv[1]; readonly=len(sys.argv)>2 and sys.argv[2]=='ro'
c=sqlite3.connect('file:'+path+'?mode=ro' if readonly else path,uri=readonly,isolation_level=None)
c.row_factory=sqlite3.Row
def distance(a,b,x,y):
 if any(v is None for v in (a,b,x,y)): return None
 a,b,x,y=map(math.radians,map(float,(a,b,x,y)))
 h=math.sin((x-a)/2)**2+math.cos(a)*math.cos(x)*math.sin((y-b)/2)**2
 return 6371.0088*2*math.asin(math.sqrt(min(1,max(0,h))))
c.create_function('ksan_fold',1,lambda s:' '.join(str(s or '').lower().split()),deterministic=True)
c.create_function('ksan_distance',4,distance,deterministic=True)
web_state={'write':False}
c.create_function('ksan_web_write',0,lambda:int(web_state['write']))
c.execute('PRAGMA foreign_keys=ON');c.execute('PRAGMA busy_timeout=5000')
if readonly:c.execute('PRAGMA query_only=ON')
for line in sys.stdin:
 try:
  m=json.loads(line)
  if m['op']=='web_mode': web_state['write']=bool(m['sql']); out={'rows':[],'count':0,'last':0}
  elif m['op']=='script': c.executescript(m['sql']); out={'rows':[],'count':0,'last':0}
  elif m['op']=='batch':
   statement=''; count=0;last=0
   for char in m['sql']:
    statement+=char
    if char==';' and sqlite3.complete_statement(statement):
     cur=c.execute(statement);count+=max(0,cur.rowcount);last=cur.lastrowid or last;statement=''
   if statement.strip():
    cur=c.execute(statement);count+=max(0,cur.rowcount);last=cur.lastrowid or last
   out={'rows':[],'count':count,'last':last}
  else:
   cur=c.execute(m['sql'],m.get('bind',[]));rows=[dict(x) for x in cur.fetchall()] if cur.description else []
   out={'rows':rows,'count':max(0,cur.rowcount),'last':cur.lastrowid or 0}
  print(json.dumps(out,ensure_ascii=False),flush=True)
 except Exception as e:print(json.dumps({'error':str(e)}),flush=True)
