"""Isolated PMTA 4.5 retry experiment. No external network or recipient.

Run explicitly with paths to locally reviewed PMTA binary and license. The
temporary Docker network is internal; all SMTP sockets bind to container
loopback. Private assets, spool, synthetic key, and mock database are removed
when the process exits.
"""

import argparse
import json
import os
import shutil
import subprocess
import tempfile
import textwrap
import uuid
from pathlib import Path


CONTAINER_HARNESS = r"""
import hashlib
import csv
import json
import smtplib
import socket
import socketserver
import sqlite3
import subprocess
import threading
import time
import os
from pathlib import Path

root = Path('/fixture')
Path('/var/log/pmta').mkdir(parents=True, exist_ok=True)
ip = socket.gethostbyname(socket.gethostname())
bounce_after = os.environ.get('BOUNCE_AFTER', '2m')
retry_after = os.environ.get('RETRY_AFTER', '5s')
(root / 'etcpmta' / 'config').write_text(f'''
name-server 127.0.0.1
host-name pmta.example.test
smtp-listener 127.0.0.1:2526
run-as-root yes
log-file /fixture/pmta.log
<source 127.0.0.1>
    always-allow-relaying yes
    process-x-virtual-mta yes
    add-received-header no
</source>
<spool /fixture/spool>
    deliver-only no
</spool>
<acct-file /fixture/acct.csv>
    records d,b
    record-fields d timeLogged,vmta,envId,dsnStatus,dsnDiag,rcpt
    record-fields b timeLogged,vmta,envId,dsnStatus,dsnDiag,rcpt
</acct-file>
domain-key cs,example.test,/fixture/key.pem
<virtual-mta cs-mock>
    smtp-source-ip {ip}
    host-name example.test
    <domain *>
        smtp-hosts 127.0.0.1:2527
        use-starttls no
        require-starttls no
        dkim-sign yes
        retry-after {retry_after}
        backoff-retry-after 5s
        bounce-after {bounce_after}
        max-smtp-out 1
    </domain>
</virtual-mta>
''')

db = root / 'bridge.sqlite'
with sqlite3.connect(db) as connection:
    connection.execute('CREATE TABLE attempts (attempt_id TEXT PRIMARY KEY, stable_hash TEXT, observed_code INTEGER, final_hop_calls INTEGER)')
    connection.execute('CREATE TABLE receiver_events (id INTEGER PRIMARY KEY, kind TEXT, recipient TEXT, attempt_id TEXT, raw_hash TEXT, stable_hash TEXT, body_hash TEXT, stable_headers TEXT, reply_code INTEGER)')


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b'220 controlled-bridge ESMTP\r\n')
        while True:
            line = self.rfile.readline()
            if not line:
                return
            command = line.strip().upper()
            if command.startswith((b'EHLO', b'HELO')):
                self.wfile.write(b'250 controlled-bridge\r\n')
            elif command.startswith((b'MAIL FROM:', b'RCPT TO:')):
                if command.startswith(b'RCPT TO:'):
                    self.recipient = line.strip().decode(errors='replace')
                self.wfile.write(b'250 2.1.0 OK\r\n')
            elif command == b'DATA':
                self.wfile.write(b'354 End with dot\r\n')
                rows = []
                while True:
                    row = self.rfile.readline()
                    if not row or row == b'.\r\n':
                        break
                    rows.append(row)
                raw = b''.join(rows)
                raw_digest = hashlib.sha256(raw).hexdigest()
                header, separator, body = raw.partition(b'\r\n\r\n')
                token = next((row.split(b':', 1)[1].strip().decode() for row in header.split(b'\r\n')
                              if row.lower().startswith(b'x-alphalink-cs-attempt:')), None)
                stable_header_names = (b'from:', b'to:', b'subject:', b'message-id:', b'x-alphalink-cs-attempt:')
                stable_headers = b'\r\n'.join(row for row in header.split(b'\r\n') if row.lower().startswith(stable_header_names))
                stable_digest = hashlib.sha256(stable_headers + separator + body).hexdigest()
                with sqlite3.connect(db) as connection:
                    kind = 'test' if token else 'dsn'
                    prior = connection.execute('SELECT stable_hash, observed_code FROM attempts WHERE attempt_id=?', (token,)).fetchone() if token else None
                    if token is None:
                        reply = 250
                    elif prior is None:
                        # The controlled final hop accepted once; deliberately return 451 to
                        # simulate loss of its final acknowledgement to PMTA.
                        connection.execute('INSERT INTO attempts VALUES (?,?,?,1)', (token, stable_digest, 250))
                        reply = 451
                    elif prior[0] == stable_digest:
                        reply = prior[1]
                    else:
                        reply = 550
                    connection.execute('INSERT INTO receiver_events (kind,recipient,attempt_id,raw_hash,stable_hash,body_hash,stable_headers,reply_code) VALUES (?,?,?,?,?,?,?,?)',
                                       (kind, getattr(self, 'recipient', ''), token, raw_digest, stable_digest, hashlib.sha256(body).hexdigest(), stable_headers.decode(errors='replace'), reply))
                enhanced = '2.0.0' if reply == 250 else ('4.4.2' if reply == 451 else '5.7.1')
                self.wfile.write(f'{reply} {enhanced} controlled bridge reply\r\n'.encode())
            elif command == b'QUIT':
                self.wfile.write(b'221 Bye\r\n')
                return
            else:
                self.wfile.write(b'250 OK\r\n')


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True


server = Server(('127.0.0.1', 2527), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
with (root / 'pmta.stdout').open('wb') as log:
    pmta = subprocess.Popen(['/fixture/pmtad', '--debug'], stdout=log, stderr=subprocess.STDOUT)
    try:
        ready = False
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', 2526), timeout=0.2):
                    ready = True
                    break
            except OSError:
                time.sleep(0.2)
        if not ready:
            print(json.dumps({'startup': 'failed', 'pmta_exit': pmta.poll()}), flush=True)
            raise SystemExit(2)

        message = ('From: synthetic@example.test\r\nTo: controlled@example.test\r\n'
                   'Subject: isolated bridge retry\r\nX-Virtual-MTA: cs-mock\r\n'
                   'X-AlphaLink-CS-Attempt: 00000000-0000-4000-8000-000000000001\r\n'
                   'Message-ID: <isolated-bridge-1@example.test>\r\n\r\nSynthetic body.\r\n')
        with smtplib.SMTP('127.0.0.1', 2526, timeout=10) as client:
            client.sendmail('synthetic@example.test', ['controlled@example.test'], message)

        deadline = time.monotonic() + (90 if bounce_after == '15s' else 180)
        while time.monotonic() < deadline:
            with sqlite3.connect(db) as connection:
                count = connection.execute("SELECT COUNT(*) FROM receiver_events WHERE kind='test'").fetchone()[0]
            if count >= 2:
                break
            time.sleep(2)
        time.sleep(5)
        with sqlite3.connect(db) as connection:
            events = connection.execute('SELECT kind,recipient,raw_hash,stable_hash,body_hash,stable_headers,reply_code FROM receiver_events ORDER BY id').fetchall()
            attempts = connection.execute('SELECT final_hop_calls FROM attempts').fetchall()
        test_events = [event for event in events if event[0] == 'test']
        dsn_events = [event for event in events if event[0] == 'dsn']
        accounting_files = list(root.glob('acct*.csv'))
        accounting_rows = []
        for path in accounting_files:
            with path.open(newline='', errors='replace') as stream:
                accounting_rows.extend(row for row in csv.reader(stream) if row)
        print(json.dumps({
            'pmta_test_attempts': len(test_events),
            'pmta_dsn_attempts': len(dsn_events),
            'bridge_test_replies': [event[6] for event in test_events],
            'same_raw_test_bytes': len(set(event[2] for event in test_events)) == 1,
            'same_stable_test_content': len(set(event[3] for event in test_events)) == 1,
            'test_body_hashes': [event[4] for event in test_events],
            'test_stable_headers': [event[5] for event in test_events],
            'dsn_recipients': [event[1] for event in dsn_events],
            'final_hop_calls': attempts[0][0] if attempts else 0,
            'accounting_files': [path.name for path in accounting_files],
            'accounting_record_types': [row[0] for row in accounting_rows],
            'pmta_delivery_rows': sum(1 for row in accounting_rows if row[0] == 'd'),
            'pmta_bounce_rows': sum(1 for row in accounting_rows if row[0] == 'b'),
            'pmta_exit': pmta.poll(),
        }), flush=True)
    finally:
        pmta.terminate()
        try:
            pmta.wait(timeout=5)
        except subprocess.TimeoutExpired:
            pmta.kill()
            pmta.wait()
        server.shutdown()
        subprocess.run(['chown', '-R', os.environ['HOST_UID'] + ':' + os.environ['HOST_GID'], '/fixture'], check=False)
"""


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--pmta-binary', type=Path, required=True)
    parser.add_argument('--license', type=Path, required=True)
    parser.add_argument('--bounce-after', choices=['15s', '2m', '10m'], default='2m')
    parser.add_argument('--retry-after', choices=['5s', '1m'], default='5s')
    args = parser.parse_args()
    network = 'alphalink-a2-retry-' + uuid.uuid4().hex[:12]
    container = network + '-fixture'
    subprocess.run(['docker', 'network', 'create', '--internal', network], check=True, capture_output=True)
    try:
        with tempfile.TemporaryDirectory(prefix='alphalink-a2-retry-', dir='/dev/shm') as work:
            root = Path(work)
            (root / 'etcpmta').mkdir()
            (root / 'spool').mkdir()
            shutil.copy2(args.pmta_binary, root / 'pmtad')
            shutil.copy2(args.license, root / 'etcpmta' / 'license')
            os.chmod(root / 'pmtad', 0o755)
            subprocess.run(['openssl', 'genrsa', '-out', str(root / 'key.pem'), '1024'], check=True, capture_output=True)
            (root / 'harness.py').write_text(textwrap.dedent(CONTAINER_HARNESS))
            command = [
                'docker', 'run', '--rm', '--name', container, '--network', network, '--security-opt', 'no-new-privileges',
                '-v', work + ':/fixture', '-v', str(root / 'etcpmta') + ':/etc/pmta',
                '-e', 'BOUNCE_AFTER=' + args.bounce_after,
                '-e', 'RETRY_AFTER=' + args.retry_after,
                '-e', 'HOST_UID=' + str(os.getuid()), '-e', 'HOST_GID=' + str(os.getgid()),
                'almalinux:9', 'python3', '/fixture/harness.py',
            ]
            completed = subprocess.run(command, text=True, capture_output=True, timeout=230)
            print(completed.stdout.strip()[-1800:])
            if completed.returncode:
                print('isolated_harness_exit', completed.returncode)
            raise SystemExit(completed.returncode)
    finally:
        subprocess.run(['docker', 'rm', '-f', container], check=False, capture_output=True)
        subprocess.run(['docker', 'network', 'rm', network], check=False, capture_output=True)


if __name__ == '__main__':
    main()
