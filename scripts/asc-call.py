"""App Store Connect API, one call: python scripts/asc-call.py METHOD /v1/path [json-body]. Git Bash: export MSYS_NO_PATHCONV=1 first, or /v1/... is rewritten to a Windows path."""
import json
import sys
import time
import urllib.request

import jwt

D = 'H:/Development/Credentials/Apple Signing/'
env = dict(l.strip().split('=', 1) for l in open(D + 'asc-key.env', encoding='utf-8') if '=' in l and not l.startswith('#'))
key = open(D + f"AuthKey_{env['ASC_KEY_ID']}.p8", encoding='utf-8').read()
token = jwt.encode(
    {'iss': env['ASC_ISSUER_ID'], 'iat': int(time.time()), 'exp': int(time.time()) + 900, 'aud': 'appstoreconnect-v1'},
    key, algorithm='ES256', headers={'kid': env['ASC_KEY_ID'], 'typ': 'JWT'},
)
method, path = sys.argv[1], sys.argv[2]
body = sys.argv[3].encode() if len(sys.argv) > 3 else None
req = urllib.request.Request('https://api.appstoreconnect.apple.com' + path, data=body, method=method,
                             headers={'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json'})
try:
    with urllib.request.urlopen(req) as r:
        print(r.read().decode() or '{}')
except urllib.error.HTTPError as e:
    print('HTTP', e.code, e.read().decode())
