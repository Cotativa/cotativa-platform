#!/usr/bin/env python3
"""Synthetic regression for the read-only PHP dependency scanner."""
import sys
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parent))
import runtime_dependency_audit as audit

p = "admin/app/demo.php"
code = '''<?php
require __DIR__.'/lib.php';
require_once __DIR__ . '/../../config/app.php';
include __DIR__ . '/missing.php';
'''
refs = audit.extract_direct_requires(p, code)
assert refs == {
    "admin/app/lib.php", "config/app.php", "admin/app/missing.php"
}, refs

fake = {
    "admin/app/demo.php": ("100644", "demo"),
    "admin/app/lib.php": ("100644", "lib"),
    "index.php": ("100644", "front"),
}
contents = {
    "demo": code.encode(),
    "lib": b"<?php /* synthetic */",
    "front": b"<?php /* synthetic root router */",
}
report, errors = audit.audit_tree(fake, lambda sha: contents[sha])
assert len(errors) == 1 and "MISSING_DEPENDENCY" in errors[0], errors
assert report["root_index_tracked"] is True
assert report["host_only_dependencies"] == ["config/app.php"]
assert report["classified"]["present_in_release"] == 1

fake["admin/app/missing.php"] = ("100644", "missing")
contents["missing"] = b"<?php"
report, errors = audit.audit_tree(fake, lambda sha: contents[sha])
assert not errors and report["blockers"] == 0, errors

# Reintroducing an unconditional mail override breaks upgrade portability.
contents["demo"] = (code + "\nrequire __DIR__ . '/../../config/mail.php';\n").encode()
report, errors = audit.audit_tree(fake, lambda sha: contents[sha])
assert any("config/mail.php" in entry for entry in errors), errors
contents["demo"] = code.encode()

del fake["index.php"]
report, errors = audit.audit_tree(fake, lambda sha: contents[sha])
assert not errors and report["root_index_tracked"] is False
assert "index.php" in report["host_only_dependencies"]

bad = "require __DIR__ . '/../../../../etc/password';"
try:
    audit.extract_direct_requires("admin/app/demo.php", bad)
    raise AssertionError("Escaping the repository root must be rejected")
except ValueError:
    pass

print("RUNTIME_DEPENDENCY_AUDIT_SYNTHETIC_OK")
