#!/usr/bin/env python3
"""Offline end-to-end upgrade rehearsal classification with synthetic Git trees."""
import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
STRICT = HERE / "public_release_preflight.py"
UPGRADE = HERE / "public_upgrade_rehearsal.py"
REQUIRED = (
    "admin/index.php", "admin/api/deploy.php", "admin/app/deploy_center.php",
    "admin/app/deploy_public_archive.php", "admin/app/core.php",
    "app/bootstrap.php", "cron/worker.php", "recibo.php",
    "app/runtime.php", "admin/app/deploy_runtime_preflight.php",
    "app/service_hero_assets.php", "templates/service.php",
)


def run(root: Path, command: list[str], expected: int = 0) -> str:
    proc = subprocess.run(command, cwd=root, text=True, capture_output=True)
    if proc.returncode != expected:
        raise AssertionError(
            f"Expected exit {expected}, actual {proc.returncode}; "
            f"command={command[:3]}; stdout={proc.stdout[-500:]}; stderr={proc.stderr[-500:]}")
    return proc.stdout + proc.stderr


def put(root: Path, file: str, contents: bytes) -> None:
    p = root / file
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_bytes(contents)


def git(root: Path, *args: str) -> str:
    return run(root, ["git", *args])


def commit(root: Path, message: str) -> None:
    git(root, "add", "-A")
    git(root, "-c", "user.email=qa@example.invalid", "-c", "user.name=QA fixture",
        "commit", "-qm", message)


def asset(root: Path, path: str, kind: str, status: str) -> dict:
    contents=(root / path).read_bytes() if (root / path).exists() else b"pending fixture"
    sha=hashlib.sha1(b"blob "+str(len(contents)).encode()+b"\0"+contents).hexdigest()
    return {"path":path, "kind":kind, "git_blob_sha1":sha,
            "size_bytes":len(contents), "publication_status":status}


with tempfile.TemporaryDirectory(prefix="cotativa_upgrade_rehearsal_") as d:
    root = Path(d)
    git(root,"init","-q")
    for script in (STRICT,UPGRADE):
        (root/"scripts").mkdir(exist_ok=True)
        shutil.copyfile(script,root/"scripts"/script.name)
    for path in REQUIRED:
        put(root,path,b"<?php /* synthetic fixture */\n")
    put(root,"templates/service.php",
        b"<?php cotativa_service_hero_asset('hero.webp',__DIR__); ?> service-hero-orbit")
    put(root,"app/service_hero_assets.php",b"<?php preg_match('/x/','y');")
    put(root,"assets/img/logo.png",b"synthetic-approved-brand")
    brand=asset(root,"assets/img/logo.png","cotativa_brand","migrated_brand")
    hero="assets/img/heroes/google-ads-hero.webp"
    deferred=asset(root,hero,"site_hero","pending_rights_review")
    items=[brand,deferred]

    def sync_manifest() -> None:
        put(root,"migration/media-inventory.json",
            (json.dumps({"schema":1,"assets":items})+"\n").encode())

    def audit(exit_code: int) -> str:
        return run(root,[sys.executable,"scripts/public_upgrade_rehearsal.py","--assert"],
                   expected=exit_code)

    sync_manifest()
    commit(root,"synthetic missing hero")
    okay=audit(0)
    assert '"upgrade_only_candidate": true' in okay,okay
    assert '"optional_omitted_heroes": 1' in okay,okay
    assert '"production_release_ready": false' in okay,okay
    strict_output=run(root,[sys.executable,"scripts/public_release_preflight.py",
                            "--mode","audit"])
    assert '"ready": false' in strict_output,strict_output

    # Unreviewed media must not be sneaked into a public checkout.
    put(root,hero,b"unapproved synthetic hero")
    commit(root,"synthetic rights violation")
    assert "Unapproved media" in audit(1)
    (root/hero).unlink()
    commit(root,"remove unauthorized synthetic file")
    assert '"upgrade_only_candidate": true' in audit(0)

    # The waiver must never extend to unrelated media (3D models, icons, etc).
    extra=asset(root,"admin/assets/dot-office/models/character.bin",
                "dot_office_model","pending_rights_review")
    items.append(extra)
    sync_manifest()
    commit(root,"synthetic unlicensed model")
    assert "Unapproved media" in audit(1)

    items.pop()
    sync_manifest()
    put(root,"config/secrets.php",b"FAKE_SECRET_FIXTURE")
    commit(root,"synthetic leaked config")
    assert "Private runtime file" in audit(1)

    (root/"config/secrets.php").unlink()
    commit(root,"restore clean public tree")
    assert '"upgrade_only_candidate": true' in audit(0)

print("PUBLIC_UPGRADE_REHEARSAL_SYNTHETIC_OK")
