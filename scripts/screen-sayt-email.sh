#!/bin/bash
# Run nightly from a root-owned copy. Raw addresses stay with the Sayt user.
set -euo pipefail
exec 9>/run/lock/sayt-marketing-screen.lock
flock -n 9 || exit 0
cd /home/websiteca/api.websiteca.com
runuser -u websiteca -- /usr/bin/python3 scripts/screen-emails.py /opt/cpanel/ea-php83/root/usr/bin/php |
    runuser -u ugn -- /usr/bin/python3 -c '
import collections, json, os, re, sys, tempfile

data = json.load(sys.stdin)
path = "/home/ugn/api.alert.az/storage/app/private/sayt-marketing-screen.json"
if data["version"] != 1 or data["scanned"] <= 0 or len(data["flags"]) > data["scanned"] / 4:
    raise ValueError("Unexpected screening volume")
if os.path.isfile(path):
    with open(path) as old:
        if data["scanned"] < json.load(old)["scanned"] * 0.8:
            raise ValueError("Incomplete audience")
for key, reason in data["flags"].items():
    if not re.fullmatch("[a-f0-9]{64}", key) or reason not in (
        "suspect_format", "suspect_typo", "suspect_sample", "suspect_disposable", "suspect_domain", "dns_pending"
    ):
        raise ValueError("Unexpected screening record")
with tempfile.NamedTemporaryFile(dir=os.path.dirname(path), mode="w", delete=False) as f:
    json.dump(data, f)
os.replace(f.name, path)
'
