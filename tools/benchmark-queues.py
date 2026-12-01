#!/usr/bin/env python3
"""Bounded live-network workflow trial in a NEW database; never resets the catalogue.

Uses identical application code/cache policy for Doctrine and Amp SQL. HTTP caches
outside the database and upstream responses can vary; this is not a controlled
transport microbenchmark. Embedding and Elasticsearch work are not consumed.
"""
import argparse
import datetime
import json
import os
from pathlib import Path
import subprocess
import time
from urllib.parse import urlsplit, urlunsplit

ROOT = Path(__file__).resolve().parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--transport', choices=['doctrine', 'amp'], required=True)
parser.add_argument('--concurrency', type=int, default=8)
parser.add_argument('--limit', type=int, default=8)
parser.add_argument('--vendor', default='symfony')
parser.add_argument('--time-limit', type=int, default=90)
args = parser.parse_args()
if min(args.concurrency, args.limit, args.time_limit) < 1:
    parser.error('concurrency, limit and time-limit must be positive')

# Capture credentials, never echo them or include them in result files.
source = subprocess.check_output(['php', '-r',
    'require "vendor/autoload.php"; (new Symfony\\Component\\Dotenv\\Dotenv())->bootEnv(".env"); echo $_SERVER["DATABASE_URL"];'], cwd=ROOT, text=True)
url = urlsplit(source)
if url.hostname not in ('127.0.0.1', 'localhost'):
    raise SystemExit('This benchmark only creates databases on local PostgreSQL.')
stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d%H%M%S')
database = f'wb_queuebench_{args.transport}_{args.concurrency}_{stamp}'
env = os.environ | {'APP_ENV': 'queuebench', 'APP_DEBUG': '0',
    'DATABASE_URL': urlunsplit(url._replace(path='/'+database)),
    'MESSENGER_TRANSPORT_DSN': ('doctrine://default' if args.transport == 'doctrine' else
        urlunsplit(url._replace(scheme='amp-postgres', path='/'+database, query='max_connections=2')))}
out = ROOT / 'var/benchmark' / database
out.mkdir(parents=True)

def console(*arguments, label, required=True):
    start = time.monotonic()
    with (out / (label+'.log')).open('w') as log:
        result = subprocess.run(['php', 'bin/console', *arguments, '--no-debug', '--no-interaction'],
            cwd=ROOT, env=env, stdout=log, stderr=subprocess.STDOUT)
    seconds = round(time.monotonic()-start, 3)
    print(json.dumps({'phase': label, 'seconds': seconds, 'exit_code': result.returncode}), flush=True)
    if result.returncode and required:
        raise SystemExit(f'{label} failed; inspect {out / (label+".log")}')
    return seconds, result.returncode

def snapshot():
    code = r'''
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$k = new App\Kernel('queuebench', false); $k->boot();
$db = $k->getContainer()->get('doctrine')->getConnection();
$r = ['packages' => $db->fetchOne('SELECT count(*) FROM package'),
 'metadata' => $db->fetchOne('SELECT count(*) FROM package WHERE data IS NOT NULL'),
 'package_states' => $db->fetchAllAssociative('SELECT state, count(*) FROM package GROUP BY state'),
 'file_states' => $db->fetchAllAssociative('SELECT state, count(*) FROM package_file GROUP BY state'),
 'db_stats' => $db->fetchAssociative('SELECT xact_commit, xact_rollback, tup_inserted, tup_updated, tup_deleted, blks_read, blks_hit FROM pg_stat_database WHERE datname = current_database()')];
foreach (['messenger_messages', 'messenger_amp_messages'] as $t) {
 if ($db->fetchOne('SELECT to_regclass(?)', [$t])) {
  $r['queues'][$t] = $db->fetchAllAssociative("SELECT queue_name, count(*) FROM $t GROUP BY queue_name");
 }
}
echo json_encode($r, JSON_THROW_ON_ERROR);
'''
    return json.loads(subprocess.check_output(['php', '-r', code], cwd=ROOT, env=env, text=True))

print(json.dumps({'database': database, 'transport': args.transport, 'concurrency': args.concurrency}), flush=True)
# No --if-not-exists: a collision must fail rather than reuse someone else's data.
console('doctrine:database:create', label='database')
console('doctrine:schema:create', label='schema')
console('messenger:setup-transports', label='transports')
before = snapshot()
seed, _ = console('app:load-data', '--vendor='+args.vendor, '--limit='+str(args.limit), label='seed')
seeded = snapshot()
worker, worker_exit = console('messenger:consume', 'bundle.extract', 'bundle.fetch.docs', 'bundle.load',
    '--concurrency='+str(args.concurrency), '--fetch-size='+str(args.concurrency),
    '--time-limit='+str(args.time_limit), '--stop-when-empty', '--keepalive', '-vv', label='worker', required=False)
after = snapshot()
result = {'database': database, 'transport': args.transport, 'concurrency': args.concurrency,
    'vendor': args.vendor, 'seed_limit': args.limit, 'seed_seconds': seed,
    'worker_seconds': worker, 'worker_exit': worker_exit, 'before': before, 'seeded': seeded, 'after': after,
    'notes': ['Live-network exploratory run; external cache state is uncontrolled.',
        'Embedding and Elasticsearch processing excluded; queued embeddings are expected.',
        'Delayed retries and unfinished subjects must be counted; empty queues are not proof of completion.',
        'Database retained for inspection; no catalogue or broker queue was reset.']}
(out/'result.json').write_text(json.dumps(result, indent=2)+'\n')
print(json.dumps(result, indent=2), flush=True)
