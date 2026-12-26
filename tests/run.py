#!/usr/bin/env python3
"""Run the shipped PHP suite list without touching production databases."""
from pathlib import Path
import json, os, subprocess, sys, time
root=Path(__file__).resolve().parents[1]
out=Path(os.environ.get('KSAN_TEST_OUTPUT','/tmp/ksan-v37-php-tests'));out.mkdir(parents=True,exist_ok=True)
rows=[]
for name in json.loads((root/'tests/ksan/suites.json').read_text()):
    begin=time.monotonic()
    try:
        result=subprocess.run(['php',str(root/'tests/ksan'/f'{name}.php')],cwd=root,capture_output=True,text=True,timeout=180)
        (out/f'{name}.out').write_text(result.stdout);(out/f'{name}.err').write_text(result.stderr)
        code=result.returncode
    except subprocess.TimeoutExpired:
        code=124
    status='passed' if code==0 else ('skipped' if code==77 else 'failed')
    row={'name':name,'status':status,'exit_code':code,'seconds':round(time.monotonic()-begin,2)}
    rows.append(row);print(f'{name}: {status}',flush=True)
    (out/'summary.json').write_text(json.dumps({'suites':rows,'passed':sum(x['status']=='passed'for x in rows),'skipped':sum(x['status']=='skipped'for x in rows),'failed':sum(x['status']=='failed'for x in rows)},ensure_ascii=False,indent=2))
sys.exit(any(x['status']=='failed'for x in rows))
