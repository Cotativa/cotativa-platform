#!/usr/bin/env python3
"""Offline policy regression: no third-party hero is ever shipped without rights.

Creates a synthetic Git tree under /tmp. Never calls HostGator or remote APIs.
"""
import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

SOURCE = Path(__file__).resolve().parent
ESSENTIAL = (
    "index.php", "admin/index.php", "admin/api/deploy.php",
    "admin/app/deploy_center.php", "admin/app/deploy_public_archive.php",
    "admin/app/deploy_host_audit.php", "admin/app/core.php",
    "app/bootstrap.php", "app/contact_mail_config.php", "cron/worker.php",
    "recibo.php",
)
EXCLUSION = {
    "reason": "redistribution_rights_not_verified",
    "scope": "omit_from_public_git_and_release",
    "fallback": "service-hero-orbit",
    "retain_installed_host_files": True,
}


def run(root: Path, command: list[str], ok: bool = True) -> str:
    proc = subprocess.run(command, cwd=root, text=True, capture_output=True)
    assert (proc.returncode == 0) == ok, (
        f"{command[:3]} exit={proc.returncode} stdout={proc.stdout[-600:]} stderr={proc.stderr[-600:]}"
    )
    return proc.stdout + proc.stderr


def write(root: Path, name: str, content: bytes) -> None:
    target = root / name
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_bytes(content)


def git_blob(data: bytes) -> str:
    return hashlib.sha1(b"blob " + str(len(data)).encode() + b"\0" + data).hexdigest()


def save_inventory(root: Path, entries: list[dict]) -> None:
    write(root, "migration/media-inventory.json",
          (json.dumps({"schema": 1, "assets": entries}, indent=2) + "\n").encode())


def commit(root: Path, note: str) -> None:
    run(root, ["git", "add", "-A"])
    run(root, ["git", "-c", "user.email=fixture@example.invalid",
               "-c", "user.name=Policy fixture", "commit", "-qm", note])


with tempfile.TemporaryDirectory(prefix="cotativa-excluded-hero-") as temp:
    root = Path(temp)
    run(root, ["git", "init", "-q"])
    for name in ("public_release_preflight.py", "migration_assets_guard.py"):
        target = root / "scripts" / name
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(SOURCE / name, target)

    for name in ESSENTIAL:
        write(root, name, b"<?php // synthetic dummy \n")
    # In a clean public release, only the service orbit (no WebP) is needed.
    write(root, "templates/service.php",
          b'<?php cotativa_service_hero_asset($img, $root); ?> service-hero-orbit')
    write(root, "app/service_hero_assets.php",
          b"<?php function cotativa_service_hero_asset() { if(!is_file('x')) return null; }")
    brand_data = b"synthetic Cotativa brand PNG fixture"
    write(root, "assets/img/brand.png", brand_data)
    brand = {
        "path": "assets/img/brand.png", "kind": "cotativa_brand",
        "git_blob_sha1": git_blob(brand_data), "size_bytes": len(brand_data),
        "publication_status": "migrated_brand",
    }
    excluded_data = b"synthetic image not licensed for redistribution"
    hero_path = "assets/img/heroes/google-ads-hero.webp"
    hero = {
        "path": hero_path, "kind": "site_hero",
        "git_blob_sha1": git_blob(excluded_data),
        "size_bytes": len(excluded_data),
        "publication_status": "excluded_from_public_release",
        "exclusion_policy": EXCLUSION,
    }
    save_inventory(root, [brand, hero])
    commit(root, "original synthetic exclusion")

    preflight = [sys.executable, "scripts/public_release_preflight.py"]
    guard = [sys.executable, "scripts/migration_assets_guard.py"]
    report = run(root, preflight + ["--mode", "audit"])
    assert '"ready": true' in report
    assert '"excluded_unlicensed_media": 1' in report
    assert '"host_homologated": false' in report
    run(root, guard + ["--release-check"])
    run(root, preflight + ["--mode", "write", "--version", "4.30.0",
                           "--min-version", "4.29.93"])
    manifest = json.loads((root / "deploy/release.json").read_text())
    assert hero_path not in [entry["path"] for entry in manifest["files"]]
    assert "assets/img/brand.png" in [entry["path"] for entry in manifest["files"]]
    run(root, preflight + ["--mode", "verify"])
    # Restore original manifest-free tree before testing attacks.
    (root / "deploy/release.json").unlink()
    (root / "deploy").rmdir()
    assert not run(root, ["git", "status", "--porcelain"]).strip()
    baseline = run(root, ["git", "rev-parse", "HEAD"]).strip()

    variants = [
        ("unreviewed is still pending", {**hero, "publication_status": "pending_rights_review"}, False),
        ("forged rights exclusion policy", {**hero, "exclusion_policy": {**EXCLUSION,
           "reason": "assumed_licensed"}}, False),
        ("wrong asset kind", {**hero, "kind": "cotativa_brand"}, False),
        ("wrong location", {**hero, "path": "assets/img/not-a-service-hero.webp"}, False),
        ("allowed omission, accidentally tracked file", hero, True),
    ]
    for desc, changed, add_media in variants:
        save_inventory(root, [brand, changed])
        if add_media:
            write(root, hero_path, excluded_data)
        commit(root, "attack fixture: " + desc)
        report = run(root, preflight + ["--mode", "audit"])
        assert '"ready": false' in report, desc
        run(root, guard + ["--release-check"], ok=False)
        run(root, ["git", "reset", "--hard", baseline])

print("PUBLIC_EXCLUDED_HERO_POLICY_SYNTHETIC_OK safe=1 rejected=5")
