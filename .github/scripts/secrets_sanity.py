#!/usr/bin/env python3
"""Conservative publication safety guard; flags file paths, never prints secrets."""
from pathlib import Path
import re
import subprocess
import sys

paths = subprocess.check_output(["git", "ls-files", "-z"]).split(b"\0")
blocked_names = {"config/database.php", "config/secrets.php"}
blocked_prefixes = ("storage/logs/", "storage/backups/", "storage/sessions/", "storage/deploy/")
blocked_extensions = (".pem", ".p12", ".pfx", ".sql", ".sqlite", ".dump", ".key")
text_ext = (".php", ".yml", ".yaml", ".json", ".md", ".js", ".mjs", ".cjs", ".ts",
            ".tsx", ".css", ".py", ".txt", ".sh", ".tpl", ".htaccess")
prefixes = [
    re.compile(rb"github_pat_[A-Za-z0-9_]{20,}"),
    re.compile(rb"gh[pousr]_[A-Za-z0-9]{24,}"),
    re.compile(rb"AIza[0-9A-Za-z_-]{25,}"),
    re.compile(rb"sk-(?:proj-)?[A-Za-z0-9_-]{27,}"),
    re.compile(rb"AKIA[0-9A-Z]{16}"),
    re.compile(rb"xox[baprs]-[A-Za-z0-9-]{20,}"),
    re.compile(rb"-----BEGIN\s+(?:RSA\s+|EC\s+|OPENSSH\s+)?PRIVATE\s+KEY-----")
]
problems = []
for item in paths:
    if not item:
        continue
    name = item.decode("utf-8", errors="replace")
    if name == "storage/logs/.htaccess":
        # Explicit deny-all rule is a security control, not an operational log.
        if Path(name).read_bytes() != b"Require all denied\n":
            problems.append((name, "unapproved storage access-control file"))
        continue
    if (name in blocked_names or name == ".env" or name.startswith(".env.")
            or name.startswith(blocked_prefixes) or name.lower().endswith(blocked_extensions)):
        problems.append((name, "forbidden file path"))
        continue
    if name == ".github/scripts/secrets_sanity.py":
        continue  # Literal detector patterns appear in this script.
    if not name.lower().endswith(text_ext):
        continue
    try:
        data = Path(name).read_bytes()
    except OSError:
        problems.append((name, "file cannot be read"))
        continue
    if any(pattern.search(data) for pattern in prefixes):
        problems.append((name, "recognized credential or private key pattern"))
for path, reason in problems:
    print(f"SECURITY_GUARD: {path}: {reason}", file=sys.stderr)
if problems:
    raise SystemExit("Publication security guard failed; resolve before merge")
print("PUBLICATION_SECURITY_GUARD_OK")
