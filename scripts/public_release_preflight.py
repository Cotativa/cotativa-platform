#!/usr/bin/env python3
"""Cotativa public release: auditable, pinned, fail-closed manifest preflight.

Default --mode audit is read-only and intentionally succeeds while publication
is blocked; --mode write/verify fail until all media and rights are approved.
No HTTP, SMTP, database, deployment, or private repository access.
"""
import argparse
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MANIFEST = ROOT / "deploy" / "release.json"
SHA40 = re.compile(r"^[0-9a-f]{40}$")
VERSION = re.compile(r"^\d+\.\d+\.\d+$")
PATH = re.compile(r"^[A-Za-z0-9._/-]+$")
FILE_EXT = {"php", "js", "css", "json", "svg", "webp", "png", "jpg", "jpeg", "ico", "txt", "xml"}
MODEL_EXT = {"gltf", "glb", "bin"}
BINARY_EXT = {".png", ".webp", ".glb", ".bin"}
EXCLUDED_HERO = "excluded_from_public_release"
EXCLUSION_POLICY = {
    "reason": "redistribution_rights_not_verified",
    "scope": "omit_from_public_git_and_release",
    "fallback": "service-hero-orbit",
    "retain_installed_host_files": True,
}

PREFIX = ("admin/", "app/", "cron/", "includes/", "templates/",
          "assets/", "diagnostico-site/", "webhooks/")
ROOT_FILES = {"index.php", "robots.txt", "sitemap.php", "pagamento.php",
              "recibo.php", "diagnostico-site.php", "site-intelligence-api.php"}
BLOCK_PREFIX = ("config/", "storage/", ".git/", ".github/", "vendor/", "node_modules/")
BLOCK_NAME = {"secrets.php", "database.php", ".env", ".htaccess"}
ESSENTIAL = {"index.php", "admin/index.php", "admin/api/deploy.php", "admin/app/deploy_center.php",
             "admin/app/deploy_public_archive.php", "admin/app/deploy_host_audit.php", "admin/app/core.php",
             "app/bootstrap.php", "app/contact_mail_config.php", "cron/worker.php", "recibo.php"}


def git(*args: str) -> bytes:
    p = subprocess.run(["git", *args], cwd=ROOT, check=False, capture_output=True)
    if p.returncode:
        raise RuntimeError("Git operation failed: " + " ".join(args[:2]))
    return p.stdout


def path_allowed(name: str) -> bool:
    if (not PATH.fullmatch(name) or name.startswith("/")
            or ".." in name.split("/") or "" in name.split("/")):
        return False
    if name.startswith(BLOCK_PREFIX) or name in BLOCK_NAME or any(
        name.endswith("/" + blocked) for blocked in BLOCK_NAME
    ):
        return False
    if name not in ROOT_FILES and not name.startswith(PREFIX):
        return False
    ext = name.rsplit(".", 1)[-1].lower()
    return ext in FILE_EXT or (
        name.startswith("admin/assets/dot-office/models/") and ext in MODEL_EXT
    )


def tree(ref: str) -> dict:
    result = {}
    for row in git("ls-tree", "-r", "-z", ref).split(b"\0"):
        if not row:
            continue
        metadata, raw_path = row.split(b"\t", 1)
        mode, kind, sha = metadata.decode("ascii").split(" ")
        path = raw_path.decode("utf-8")
        if kind != "blob":
            continue
        result[path] = (mode, sha)
    return result


def blob(sha: str) -> bytes:
    if not SHA40.fullmatch(sha):
        raise ValueError("Invalid Git blob SHA")
    return git("cat-file", "blob", sha)


def excluded_hero_valid(entry: dict, name: str, files: dict) -> bool:
    """Do not publish disputed images; require specific service fallback."""
    if (entry.get("kind") != "site_hero"
            or not re.fullmatch(r"assets/img/heroes/[a-z0-9-]+[.]webp", name)
            or entry.get("exclusion_policy") != EXCLUSION_POLICY
            or name in files):
        return False
    required = ("templates/service.php", "app/service_hero_assets.php")
    if any(path not in files for path in required):
        return False
    template = blob(files[required[0]][1])
    helper = blob(files[required[1]][1])
    return (b"service-hero-orbit" in template
            and b"cotativa_service_hero_asset(" in template
            and b"function cotativa_service_hero_asset(" in helper
            and b"!is_file(" in helper)


def analyze(ref: str) -> tuple[dict, list[str], dict]:
    files = tree(ref)
    inventory_path = "migration/media-inventory.json"
    if inventory_path not in files:
        raise RuntimeError("Media inventory is missing from pinned commit")
    inventory = json.loads(blob(files[inventory_path][1]))
    assets = inventory.get("assets", [])
    errors = []
    media = {}
    if inventory.get("schema") != 1 or not isinstance(assets, list) or not assets:
        errors.append("Media inventory must be nonempty schema 1")
        assets = []

    for entry in assets:
        p = entry.get("path", "")
        if not isinstance(p, str) or p in media or not path_allowed(p):
            errors.append("Invalid or duplicate media inventory path")
            continue
        media[p] = entry
        status = entry.get("publication_status")
        if status == EXCLUDED_HERO:
            if not excluded_hero_valid(entry, p, files):
                errors.append("UNSAFE_EXCLUDED_MEDIA: " + p)
            continue
        if status == "pending_rights_review":
            errors.append("PENDING_RIGHTS: " + p)
        recorded = files.get(p)
        if recorded is None:
            errors.append("MISSING_MEDIA: " + p)
            continue
        if recorded[0] not in ("100644", "100755"):
            errors.append("Nonregular media: " + p)
        if recorded[1] != entry.get("git_blob_sha1"):
            errors.append("Media blob hash mismatch: " + p)
        if len(blob(recorded[1])) != entry.get("size_bytes"):
            errors.append("Media byte size mismatch: " + p)
        if status == "migrated_brand" and entry.get("kind") != "cotativa_brand":
            errors.append("Brand-only exemption used for other media: " + p)
        elif status == "reviewed_and_approved":
            evidence = entry.get("rights_evidence")
            needed = ("source", "license_or_authorization", "reviewed_by", "reviewed_at")
            if (not isinstance(evidence, dict)
                    or any(not isinstance(evidence.get(k), str)
                           or len(evidence[k].strip()) < 3 for k in needed)):
                errors.append("Missing rights review evidence: " + p)
        elif status == "pending_rights_review":
            pass  # Already recorded, including when the file is missing.
        elif status != "migrated_brand":
            errors.append("Unrecognized media approval status: " + p)

    eligible = {}
    for p, (mode, sha) in sorted(files.items()):
        if not path_allowed(p):
            continue
        if mode not in ("100644", "100755"):
            errors.append("Nonregular installable Git entry: " + p)
            continue
        if Path(p).suffix.lower() in BINARY_EXT and p not in media:
            errors.append("Unreviewed binary absent from inventory: " + p)
        eligible[p] = sha

    for p in sorted(ESSENTIAL - eligible.keys()):
        errors.append("MISSING_RUNTIME_FILE: " + p)

    summary = {
        "source_ref": ref,
        "installable_files": len(eligible),
        "inventory_items": len(media),
        "missing_media": sum(x.startswith("MISSING_MEDIA:") for x in errors),
        "rights_pending": sum(x.startswith("PENDING_RIGHTS:") for x in errors),
        "excluded_unlicensed_media": sum(
            e.get("publication_status") == EXCLUDED_HERO for e in media.values()
        ),
        "host_homologated": False,
        "blocker_count": len(errors),
        "ready": len(errors) == 0,
    }
    return eligible, errors, summary


def candidate(ref: str, version: str, min_version: str, items: dict) -> dict:
    if not VERSION.fullmatch(version) or not VERSION.fullmatch(min_version):
        raise RuntimeError("Version and minimum version must use X.Y.Z format")
    if tuple(map(int, version.split(".")[:3])) < tuple(map(int, min_version.split(".")[:3])):
        raise RuntimeError("Minimum version is newer than release version")
    data = []
    for path, sha in sorted(items.items()):
        contents = blob(sha)
        data.append({
            "path": path,
            "git_sha": sha,
            "sha256": hashlib.sha256(contents).hexdigest(),
        })
    return {
        "schema": 1,
        "product": "cotativa-admin",
        "version": version,
        "min_version": min_version,
        "source_ref": ref,
        "notes": ["Public source: audited, commit-pinned full release; existing database and runtime secrets excluded."],
        "files": data,
    }


def verify_manifest() -> dict:
    if not MANIFEST.is_file():
        raise RuntimeError("No deploy/release.json has been published")
    saved = json.loads(MANIFEST.read_text(encoding="utf-8"))
    ref = saved.get("source_ref", "")
    if not isinstance(ref, str) or not SHA40.fullmatch(ref):
        raise RuntimeError("Release source must be an immutable full commit SHA")
    actual = git("rev-parse", "--verify", ref + "^{commit}").decode().strip()
    if actual != ref:
        raise RuntimeError("Manifest source does not resolve to pinned commit")
    subprocess.run(["git", "merge-base", "--is-ancestor", ref, "HEAD"],
                   cwd=ROOT, check=True, capture_output=True)
    files, errors, summary = analyze(ref)
    if errors:
        raise RuntimeError("Pinned commit is not releasable: " + errors[0])
    expected = candidate(ref, saved.get("version", ""), saved.get("min_version", ""), files)
    if saved != expected:
        raise RuntimeError("Manifest differs from complete, pinned release specification")
    return summary


def main() -> int:
    p = argparse.ArgumentParser()
    p.add_argument("--mode", choices=("audit", "write", "verify"), default="audit")
    p.add_argument("--version")
    p.add_argument("--min-version")
    args = p.parse_args()

    try:
        if args.mode == "verify":
            status = verify_manifest()
            print("PUBLIC_RELEASE_MANIFEST_VERIFIED " + json.dumps(status, sort_keys=True))
            return 0
        ref = git("rev-parse", "--verify", "HEAD^{commit}").decode().strip()
        files, issues, status = analyze(ref)
        print("PUBLIC_RELEASE_PREFLIGHT " + json.dumps(status, sort_keys=True))
        if args.mode == "audit":
            for issue in issues[:8]:
                print("PREFLIGHT_BLOCKER " + issue)
            if len(issues) > 8:
                print("PREFLIGHT_BLOCKER ... " + str(len(issues) - 8) + " additional")
            return 0  # Informational QA must be usable before assets are approved.
        if issues:
            raise RuntimeError("Release is blocked; unresolved checks: " + str(len(issues)))
        if not args.version or not args.min_version:
            raise RuntimeError("--version and --min-version required for write")
        if git("status", "--porcelain").strip():
            raise RuntimeError("Uncommitted or untracked files; refusing to pin a dirty release")
        if MANIFEST.exists():
            raise RuntimeError("Existing release manifest; do not overwrite")
        output = candidate(ref, args.version, args.min_version, files)
        MANIFEST.parent.mkdir(parents=True, exist_ok=True)
        MANIFEST.write_text(json.dumps(output, indent=2, ensure_ascii=False) + "\n",
                            encoding="utf-8")
        print("PUBLIC_RELEASE_MANIFEST_CREATED commit=" + ref +
              " files=" + str(len(output["files"])))
        return 0
    except (RuntimeError, ValueError, OSError, subprocess.CalledProcessError) as err:
        print("PUBLIC_RELEASE_BLOCKED: " + str(err), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
