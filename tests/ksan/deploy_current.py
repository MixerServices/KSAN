"""Static deployment contract and native nginx syntax; NOT a server installation test."""
from pathlib import Path
import configparser, tempfile, subprocess, shutil, json
r=Path(__file__).resolve().parents[2];d=r/'deploy/ksan/production';checks=[]
def ck(v,n):checks.append({'name':n,'passed':bool(v)})
s=configparser.RawConfigParser();s.read(d/'supervisor.conf')
f=configparser.RawConfigParser();f.read(d/'php-fpm.conf')
e=dict(x.split('=',1) for x in (d/'env.example').read_text().splitlines() if x and not x.startswith('#') and '=' in x)
ck(s['program:ksan-parser']['numprocs']=='5','five parser workers');ck('ksan_parser --queue=ksan-parser' in s['program:ksan-parser']['command'],'selected connection and queue match')
for section in s.sections():
 ck(s[section]['user']=='ksan','shared OS user: '+section);ck('HOME="/home/ksan"' in s[section]['environment'],'explicit HOME: '+section)
 ck(s[section]['autostart']=='true' and s[section]['autorestart']=='true','start/restart enabled: '+section)
 ck(int(s[section]['stopwaitsecs'])>(3600 if section=='program:ksan-admin' else int(e['KSAN_PARSER_QUEUE_RETRY_AFTER'])),'shutdown budget: '+section)
ck('%(process_num)02d' in s['program:ksan-parser']['stdout_logfile'],'separate rotating parser logs')
ck('ksan:media:work --daemon --max-jobs=0' in s['program:ksan-media']['command'],'separate persistent media service')
ck(e['KSAN_PARSER_QUEUE_CONNECTION']=='ksan_parser','env matches transport');ck(int(e['KSAN_PARSER_QUEUE_RETRY_AFTER'])>41400,'retry_after larger than worker timeout')
ck(e['KSAN_PARSER_NO_SANDBOX']=='false','browser sandbox not disabled');ck(e['APP_DEBUG']=='false' and e['KSAN_ADMIN_HTTPS_ONLY']=='true','production and HTTPS admin defaults')
ck('APP_KEY' not in e,'example never replaces application key')
ck(f['ksan']['user']=='ksan' and f['ksan']['group']=='ksan','FPM uses same private-file owner')
ck(f['ksan']['listen']=='/run/php/ksan.sock' and f['ksan']['listen.owner']=='www-data','FPM socket matches nginx and its OS user')
n=(d/'nginx.conf').read_text();ck('root /srv/ksan/public;' in n,'public-only document root');ck('fastcgi_buffering off;' in n and 'fastcgi_next_upstream off;' in n,'streaming with no blind upstream retry');ck('unix:/run/php/ksan.sock' in n,'matching FPM socket')
c=(d/'cron').read_text();ck('* * * * * ksan cd /srv/ksan && /usr/bin/php8.3 artisan schedule:run' in c,'one scheduler per minute with explicit user')
ck('KSAN_PARSER_HEADLESS=true' in (d/'env.example').read_text(),'no graphical desktop required for background services')
nginx=shutil.which('nginx');native='SKIP: nginx missing'
if nginx:
 with tempfile.TemporaryDirectory(prefix='ksan-v37-nginx-') as t:
  t=Path(t);(t/'site.conf').write_text(n.replace('/var/log/nginx/ksan-access.log',str(t/'access.log')).replace('/var/log/nginx/ksan-error.log',str(t/'error.log')))
  for name in ('client_body','proxy','fastcgi','uwsgi','scgi'): (t/name).mkdir()
  (t/'nginx.conf').write_text(f'pid {t}/nginx.pid;\nerror_log {t}/main-error.log;\nevents {{}}\nhttp {{ client_body_temp_path {t}/client_body; proxy_temp_path {t}/proxy; fastcgi_temp_path {t}/fastcgi; uwsgi_temp_path {t}/uwsgi; scgi_temp_path {t}/scgi; include {t}/site.conf; }}\n')
  q=subprocess.run([nginx,'-t','-c',str(t/'nginx.conf')],capture_output=True,text=True);native=q.stdout+q.stderr;ck(q.returncode==0,'native nginx -t, only log destinations adapted')
ck('ksan:admin:work --daemon' in s['program:ksan-admin']['command'],'independent administrative daemon');ck('KSAN_ADMIN_INITIAL_PASSWORD' not in e,'obsolete root bootstrap variable absent')
report={'checks':len(checks),'failed':sum(not x['passed'] for x in checks),'tests':checks,'nginx':native,'scope':'static INI/env/cron contracts and nginx syntax; no PHP-FPM/Supervisor/systemd/HTTPS deployment'}
print(json.dumps(report,ensure_ascii=False,indent=2));raise SystemExit(bool(report['failed']))
