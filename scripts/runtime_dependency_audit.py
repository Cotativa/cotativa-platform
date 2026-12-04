#!/usr/bin/env python3
"""Source-only audit of direct PHP require/include paths in the pinned Git tree.

The regex intentionally covers *literal* __DIR__ expressions only. Dynamic
includes, Composer autoload and data loaded via other APIs are NOT validated by
this audit and still require hosting acceptance testing. No DB, HTTP or SMTP.
"""
import argparse
import json
import posixpath
import re
import sys
from collections import Counter
from pathlib import PurePosixPath

import public_release_preflight as strict

# These are intentionally host-owned, never copied into the public repository.
HOST_ONLY = {
    "config/app.php",
    "config/database.php",
    "config/secrets.php",
    # config/mail.php is optional. A new unconditional require would regress
    # the public adapter and must be treated as an unclassified dependency.
    "data/services.php",
    "data/articles.php",
    "data/cases.php",
}
LITERAL = re.compile(
    r"\b(?:require|include)(?:_once)?\s*"
    r"(?:\(\s*)?__DIR__\s*\.\s*([\"'])(/[^\"'\r\n]+)\1\s*\)?\s*;",
    re.IGNORECASE
)


def extract_direct_requires(path: str, source: str) -> set[str]:
    references = set()
    for match in LITERAL.finditer(source):
        suffix = match.group(2)
        p = posixpath.normpath(
            posixpath.join(posixpath.dirname(path), suffix.lstrip("/"))
        )
        if p == ".." or p.startswith("../") or p.startswith("/"):
            raise ValueError("Direct PHP include escapes repo root")
        references.add(p)
    return references


def audit_tree(files: dict[str, tuple[str, str]], read_blob) -> tuple[dict, list[str]]:
    errors: list[str] = []
    source_paths = set(files)
    installable = {
        p for p, (mode, _sha) in files.items()
        if strict.path_allowed(p) and mode in ("100644", "100755")
    }
    requirements: set[tuple[str, str]] = set()
    for path, (_mode, sha) in sorted(files.items()):
        if not path.endswith(".php") or path not in installable:
            continue
        contents = read_blob(sha).decode("utf-8", errors="replace")
        for referenced in extract_direct_requires(path, contents):
            requirements.add((path, referenced))
    classes = Counter()
    host_only = set()
    for origin, target in sorted(requirements):
        if target in HOST_ONLY:
            host_only.add(target)
            classes["host_only"] += 1
        elif target in installable:
            classes["present_in_release"] += 1
        elif target in source_paths:
            classes["not_in_deploy_allowlist"] += 1
            errors.append("UNDEPLOYABLE_DEPENDENCY " + origin + " -> " + target)
        else:
            classes["missing_unclassified"] += 1
            errors.append("MISSING_DEPENDENCY " + origin + " -> " + target)
    if "index.php" not in installable:
        classes["missing_source_root_index"] += 1
        host_only.add("index.php")
    else:
        classes["root_index_in_source"] += 1

    status = {
        "read_only": True,
        "static_literal_require_edges": len(requirements),
        "classified": dict(sorted(classes.items())),
        "host_only_dependencies": sorted(host_only),
        "blockers": len(errors),
        "root_index_tracked": "index.php" in installable,
        "dynamic_includes_not_verified": True,
        "host_readiness_verified": False,
    }
    return status, errors


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--assert", dest="assert_valid", action="store_true")
    args = parser.parse_args()
    try:
        commit = strict.git("rev-parse", "--verify", "HEAD^{commit}").decode().strip()
        report, errors = audit_tree(strict.tree(commit), strict.blob)
        report["source_ref"] = commit
        print("PUBLIC_RUNTIME_DEPENDENCIES " + json.dumps(report, sort_keys=True))
        for problem in errors[:15]:
            print("RUNTIME_DEPENDENCY_BLOCKER " + problem)
        if len(errors)>15:
            print("RUNTIME_DEPENDENCY_BLOCKER ... " + str(len(errors)-15)+" additional")
        if args.assert_valid and errors:
            return 1
        return 0
    except (OSError, RuntimeError, ValueError) as err:
        print("PUBLIC_RUNTIME_DEPENDENCY_FAILED " + str(err), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
