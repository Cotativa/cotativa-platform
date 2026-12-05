#!/usr/bin/env python3
"""Offline synthetic release-creation test; no external calls or production data."""
import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

GENERATOR = Path(__file__).with_name("public_release_preflight.py")
ESSENTIAL = ("index.php", "admin/index.php", "admin/api/deploy.php",
             "admin/app/deploy_center.php", "admin/app/deploy_public_archive.php",
             "admin/app/deploy_host_audit.php",
             "admin/app/core.php", "app/bootstrap.php", "app/contact_mail_config.php", "cron/worker.php",
             "recibo.php")


def call(root: Path, args: list[str], expected: int = 0) -> str:
    p = subprocess.run(args, cwd=root, text=True, capture_output=True)
    if p.returncode != expected:
        raise AssertionError(f"Command failed: {args[:3]} status={p.returncode} "
                             f"output={p.stdout[-700:]} error={p.stderr[-700:]}")
    return p.stdout + p.stderr


def git(root: Path, *args: str) -> str:
    return call(root, ["git", *args])


def store(root: Path, name: str, data: bytes) -> None:
    file = root / name
    file.parent.mkdir(parents=True, exist_ok=True)
    file.write_bytes(data)


def commit(root: Path, message: str) -> None:
    git(root, "add", "-A")
    git(root, "-c", "user.email=qa@example.invalid",
        "-c", "user.name=Synthetic QA", "commit", "-qm", message)


def asset(root: Path, path: str, kind: str, status: str, **extra) -> dict:
    data = (root / path).read_bytes() if (root / path).is_file() else b"synthetic"
    sha = hashlib.sha1(b"blob " + str(len(data)).encode() + b"\0" + data).hexdigest()
    return {
        "path": path,
        "kind": kind,
        "git_blob_sha1": sha,
        "size_bytes": len(data),
        "publication_status": status,
        **extra,
    }


with tempfile.TemporaryDirectory(prefix="cotativa_public_release_test_") as directory:
    root = Path(directory)
    git(root, "init", "-q")
    shutil.copyfile(GENERATOR, root / "release_generator_temp.py")
    (root / "scripts").mkdir()
    shutil.move(str(root / "release_generator_temp.py"),
                str(root / "scripts/public_release_preflight.py"))
    for path in ESSENTIAL:
        store(root, path, b"<?php /* synthetic QA */\n")
    store(root, "assets/img/logo.png", b"\x89PNG synthetic logo")
    store(root, "config/secrets.php", b"PRIVATE_TEST_MUST_NOT_LEAVE_SYNTHETIC_REPO")
    store(root, "README.md", b"Offline test fixture.")
    brand = asset(root, "assets/img/logo.png", "cotativa_brand", "migrated_brand")
    hero_path = "assets/img/heroes/hero.webp"
    missing = asset(root, hero_path, "site_hero", "pending_rights_review")
    store(root, "migration/media-inventory.json",
          (json.dumps({"schema": 1, "assets": [brand, missing]}) + "\n").encode())
    commit(root, "synthetic blocked snapshot")
    blocked = call(root, [sys.executable, "scripts/public_release_preflight.py",
                          "--mode", "audit"])
    assert '"ready": false' in blocked and '"missing_media": 1' in blocked, blocked
    call(root, [sys.executable, "scripts/public_release_preflight.py",
                "--mode", "write", "--version", "4.30.0", "--min-version",
                "4.29.93"], expected=1)
    assert not (root / "deploy/release.json").exists(), "Premature release generated"

    store(root, hero_path, b"RIFF synthetic webp")
    hero = asset(root, hero_path, "site_hero", "reviewed_and_approved",
                 rights_evidence={
                     "source": "Original fixture generated for testing",
                     "license_or_authorization": "Synthetic owned test image",
                     "reviewed_by": "Automated QA",
                     "reviewed_at": "2026-12-04",
                 })
    store(root, "migration/media-inventory.json",
          (json.dumps({"schema": 1, "assets": [brand, hero]}) + "\n").encode())
    commit(root, "synthetic approved fixture")
    audit = call(root, [sys.executable, "scripts/public_release_preflight.py",
                        "--mode", "audit"])
    assert '"ready": true' in audit, audit
    call(root, [sys.executable, "scripts/public_release_preflight.py",
                "--mode", "write", "--version", "4.30.0", "--min-version",
                "4.29.93"])
    manifest_path = root / "deploy/release.json"
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    paths = {i["path"] for i in manifest["files"]}
    assert "recibo.php" in paths and "assets/img/heroes/hero.webp" in paths
    assert "config/secrets.php" not in paths and "README.md" not in paths
    assert len(paths) == len(manifest["files"])
    assert len(manifest["source_ref"]) == 40
    call(root, [sys.executable, "scripts/public_release_preflight.py",
                "--mode", "verify"])
    commit(root, "commit synthetic release manifest")
    call(root, [sys.executable, "scripts/public_release_preflight.py",
                "--mode", "verify"])

    bad = json.loads(manifest_path.read_text(encoding="utf-8"))
    bad["files"][0]["git_sha"] = "0" * 40
    manifest_path.write_text(json.dumps(bad), encoding="utf-8")
    call(root, [sys.executable, "scripts/public_release_preflight.py",
                "--mode", "verify"], expected=1)
print("PUBLIC_RELEASE_PREFLIGHT_SYNTHETIC_OK")
