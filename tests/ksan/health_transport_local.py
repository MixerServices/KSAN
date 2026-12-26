"""Loopback HTTP, TLS and SOCKS5 fixtures. This stub never forwards a connection."""
from pathlib import Path
import json, os, socketserver, ssl, subprocess, tempfile, threading

ROOT = Path(__file__).resolve().parents[2]


class Local(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


class Fixture(socketserver.BaseRequestHandler):
    def handle(self):
        conn = self.request
        conn.settimeout(4)
        via = self.server.via

        def read(n):
            data = b''
            while len(data) < n:
                part = conn.recv(n - len(data))
                if not part:
                    raise EOFError
                data += part
            return data

        try:
            tls = self.server.tls
            if via:
                assert read(1) == b'\x05'
                read(read(1)[0])
                conn.sendall(b'\x05\x00')
                assert read(3) == b'\x05\x01\x00'
                atyp = read(1)[0]
                read(read(1)[0] if atyp == 3 else {1: 4, 4: 16}[atyp])
                port = int.from_bytes(read(2), 'big')
                assert port in ports
                tls = port == ports[1]
                conn.sendall(b'\x05\x00\x00\x01\x7f\x00\x00\x01\x00\x00')
            if tls:
                conn = context.wrap_socket(conn, server_side=True)
            data = b''
            while b'\r\n\r\n' not in data and len(data) < 8192:
                data += read(1)
            path = data.split(b' ')[1].decode()
            seen.append((via, path))
            assert b'authorization:' not in data.lower() and b'cookie:' not in data.lower()
            code = {'/proxy': 200 if via else 503, '/direct': 503 if via else 200,
                    '/none': 503, '/guard': 403, '/cross': 302, '/redirect': 302}.get(path, 200)
            location = {'/cross': 'https://localhost:%d/' % ports[1], '/redirect': '/ok'}.get(path)
            hdr = 'Location: ' + location + '\r\n' if location else ''
            conn.sendall(f'HTTP/1.1 {code} Fixture\r\n{hdr}Content-Length: 2\r\nConnection: close\r\n\r\nok'.encode())
        except (ssl.SSLError, ConnectionError, EOFError):
            pass
        finally:
            conn.close()


with tempfile.TemporaryDirectory() as folder:
    key, cert = (str(Path(folder) / name) for name in ('key.pem', 'cert.pem'))
    subprocess.run(['openssl', 'req', '-new', '-x509', '-newkey', 'rsa:2048', '-nodes',
                    '-keyout', key, '-out', cert, '-days', '1', '-subj', '/CN=localhost'],
                   check=True, stderr=subprocess.PIPE)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    seen, ports, servers = [], [], []
    for via, tls in [(False, False), (False, True), (True, False)]:
        server = Local(('127.0.0.1', 0), Fixture)
        server.via, server.tls = via, tls
        servers.append(server)
        ports.append(server.server_address[1])
        threading.Thread(target=server.serve_forever, daemon=True).start()
    php = r"""
require 'tests/ksan/bootstrap.php';
use App\Ksan\Parser\{ConcurrentLinkProbe,DomainProbe,Proxy};
[$http,$tls,$sock]=array_map('intval',array_slice($argv,1));
$urls=[];
foreach(['proxy','direct','both','guard','none','redirect'] as $name)$urls[$name]="http://127.0.0.1:$http/$name";
$urls['tls']="https://127.0.0.1:$tls/ok";
$urls['host']="https://localhost:$tls/ok";
$urls['cross']="https://127.0.0.1:$tls/cross";
$cfg=['link_proxy_first'=>$sock,'link_proxy_last'=>$sock,'link_timeout'=>3,'link_connect_timeout'=>2];
$rows=[];
(new ConcurrentLinkProbe)->both($urls,$cfg,static function($key,$r)use(&$rows){
    if(isset($rows[$key]))throw new LogicException('duplicate completion');
    $rows[$key]=$r;
});
$probe=new DomainProbe;
$proxy=Proxy::parse("socks5h://127.0.0.1:$sock");
$rows['fixed']=$probe->both($urls['proxy'],$proxy,2,3);
$rows['single_ip']=$probe($urls['tls'],Proxy::parse(null,true),2,3);
$rows['single_name']=$probe($urls['host'],$proxy,2,3);
echo json_encode($rows,JSON_THROW_ON_ERROR);
"""
    try:
        # Simulate inherited proxy settings and verify both explicit routes override them.
        env = dict(os.environ, http_proxy='http://127.0.0.1:1', https_proxy='http://127.0.0.1:1',
                   NO_PROXY='*', no_proxy='*')
        rows = json.loads(subprocess.check_output(['php', '-r', php, *map(str, ports)], cwd=ROOT, env=env, timeout=25))
        for name, pair in {'proxy': (503, 200), 'direct': (200, 503), 'both': (200, 200),
                           'fixed': (503, 200), 'tls': (200, 200), 'redirect': (200, 200),
                           'guard': (403, 403), 'none': (503, 503)}.items():
            row = rows[name]
            details = json.loads(row['routes_json'])
            assert tuple(details[k]['http_code'] for k in ('direct', 'proxy')) == pair, (name, row)
            assert row['status'] == {'guard': 'protected', 'none': 'offline'}.get(name, 'available'), (name, row)
        assert rows['host']['status'] == 'offline'
        assert all(r['reason'] == 'tls' for r in json.loads(rows['host']['routes_json']).values())
        assert rows['cross']['reason'] == 'foreign_redirect'
        assert rows['single_ip']['status'] == 'available'
        assert rows['single_name']['reason'] == 'tls'
        assert (True, '/proxy') in seen and (False, '/proxy') in seen
        print('LOCAL HTTP/TLS/SOCKS5 PASS', len(rows), 'cases')
    finally:
        for server in servers:
            server.shutdown()
            server.server_close()
