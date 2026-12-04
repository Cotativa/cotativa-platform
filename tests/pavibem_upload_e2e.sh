#!/usr/bin/env bash
set -euo pipefail
tmp=$(mktemp -d)
export PAVIBEM_TEST_STORAGE="$tmp"
php -S 127.0.0.1:18493 tests/pavibem_upload_http.php >"$tmp/server.log" 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true; rm -rf "$tmp"' EXIT
sleep 1
python3 - <<'PY'
import os
from pathlib import Path
root=Path(os.environ["PAVIBEM_TEST_STORAGE"])
data=b'%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n'+b'R'*1_250_000+b'\n%%EOF\n'
(root/'original.pdf').write_bytes(data)
(root/'part0').write_bytes(data[:1048576])
(root/'part1').write_bytes(data[1048576:])
(root/'size').write_text(str(len(data)))
PY
size=$(cat "$tmp/size")
token=0123456789abcdef0123456789abcdef
upload_part() {
  local index="$1"
  local upload_token="$2"
  curl --fail-with-body -sS -X POST http://127.0.0.1:18493/ \
    -F action=upload_chunk \
    -F project_id=1 \
    -F month=2026-10 \
    -F "upload_id=$upload_token" \
    -F "chunk_index=$index" \
    -F chunk_total=2 \
    -F "file_size=$size" \
    -F file_name=original.pdf \
    -F "chunk=@$tmp/part$index"
}
upload_part 0 "$token" >"$tmp/first.json"
upload_part 0 "$token" >"$tmp/retry.json"
upload_part 1 "$token" >"$tmp/final.json"
upload_part 1 "$token" >"$tmp/final-retry.json"
duplicate=fedcba9876543210fedcba9876543210
upload_part 0 "$duplicate" >"$tmp/duplicate-first.json"
upload_part 1 "$duplicate" >"$tmp/duplicate-last.json"
python3 - <<'PY'
import hashlib,json,os,sqlite3
from pathlib import Path
root=Path(os.environ["PAVIBEM_TEST_STORAGE"])
def result(name):
    payload=json.loads((root/name).read_text())
    assert payload['ok'],payload
    return payload['result']
assert result('first.json')['status']=='chunk'
assert result('retry.json')['status']=='chunk'
first=result('final.json')
assert first['status']=='uploaded' and first['uploaded']==1,first
assert result('final-retry.json')==first
assert result('duplicate-last.json')['duplicates']==1
db=sqlite3.connect(root/'test.sqlite')
rows=db.execute("SELECT storage_path,file_sha256 FROM pavibem_imports").fetchall()
assert len(rows)==1,rows
stored=root/rows[0][0]
assert stored.is_file()
original=(root/'original.pdf').read_bytes()
assert stored.read_bytes()==original
assert hashlib.sha256(original).hexdigest()==rows[0][1]
print('Pavibem HTTP upload: complete file, retry and duplicate OK')
PY
