#!/usr/bin/env python3
"""Which commit is a Larpnet server running?

/build-version.txt only says `version=<hash>`: the first 16 hex chars of
HMAC-SHA256(key = salt, message = first 7 chars of the git sha), see the
Dockerfile. This script recomputes that hash for recent commits of this
repository and prints the one that matches.

The salt (64 hex chars, the BUILD_VERSION_SALT repo secret) comes from
$LARPNET_BUILD_SALT or the file ~/.config/larpnet/build-salt.

    scripts/build-version-check.py                      # larpnet.pl and test.larpnet.pl
    scripts/build-version-check.py https://larpnet.pl   # one server
    scripts/build-version-check.py --hash 56c2c11       # just print the hash of a sha

Run `git fetch` first so the commit that is deployed is known locally.
"""

import hashlib
import hmac
import os
import random
import re
import subprocess
import sys
import urllib.request

DEFAULT_SERVERS = ["https://larpnet.pl", "https://test.larpnet.pl"]
SALT_FILE = os.path.expanduser("~/.config/larpnet/build-salt")
COMMITS = 2000


def load_salt() -> bytes:
    salt = os.environ.get("LARPNET_BUILD_SALT", "").strip()
    if not salt and os.path.exists(SALT_FILE):
        with open(SALT_FILE, encoding="utf-8") as f:
            salt = f.read().strip()
    if not re.fullmatch(r"[0-9a-f]{64}", salt):
        sys.exit(f"Salt missing or malformed: set LARPNET_BUILD_SALT or put 64 lowercase hex chars in {SALT_FILE}")
    return bytes.fromhex(salt)


def version_of(salt: bytes, sha: str) -> str:
    return hmac.new(salt, sha[:7].encode(), hashlib.sha256).hexdigest()[:16]


def deployed_version(server: str) -> str:
    url = f"{server.rstrip('/')}/build-version.txt?x={random.randint(0, 10**9)}"
    request = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (build-version-check)"})
    with urllib.request.urlopen(request, timeout=15) as response:
        text = response.read().decode("utf-8", "replace")
    match = re.search(r"^version=([0-9a-z]+)$", text, re.M)
    if match:
        return match.group(1)
    match = re.search(r"^git_sha=([0-9a-f]+)$", text, re.M)  # images from before the hashing
    if match:
        return "git_sha:" + match.group(1)
    raise ValueError(f"no version in {url}: {text[:80]!r}")


def recent_commits() -> list[tuple[str, str]]:
    out = subprocess.run(
        ["git", "log", "--all", f"-n{COMMITS}", "--format=%H %s"],
        check=True, capture_output=True, text=True,
    ).stdout
    return [tuple(line.split(" ", 1)) if " " in line else (line, "") for line in out.splitlines()]


def main(argv: list[str]) -> int:
    if len(argv) == 2 and argv[0] == "--hash":
        print(version_of(load_salt(), argv[1]))
        return 0

    salt = load_salt()
    commits = recent_commits()
    status = 0
    for server in argv or DEFAULT_SERVERS:
        try:
            version = deployed_version(server)
        except Exception as error:  # noqa: BLE001 -- report and go on with the next server
            print(f"{server}: {error}")
            status = 1
            continue
        if version.startswith("git_sha:"):
            print(f"{server}: unhashed (old image), git sha {version[8:]}")
            continue
        if version.startswith("r"):
            print(f"{server}: version={version} -- built without a salt, names no commit")
            status = 1
            continue
        found = next(((sha, subject) for sha, subject in commits if hmac.compare_digest(version_of(salt, sha), version)), None)
        if found:
            print(f"{server}: {found[0][:7]} {found[1]}")
        else:
            print(f"{server}: version={version} matches none of the last {COMMITS} commits (git fetch? other salt?)")
            status = 1
    return status


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
