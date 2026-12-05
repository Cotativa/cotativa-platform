#!/usr/bin/env python3
"""Validate public Cotativa media against audited Git blob hashes.

Source QA permits documented, unshipped assets; --release-check fails closed.
No private token, network call, production credential, or deployment is required.
"""
import argparse
import json
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
INVENTORY = ROOT / "migration" / "media-inventory.json"
KINDS = {"cotativa_brand", "site_hero", "dot_office_model"}
EXTENSIONS = {".png", ".webp", ".glb", ".bin"}
PUBLISHABLE = {"migrated_brand", "reviewed_and_approved"}
EXCLUDED_HERO = "excluded_from_public_release"
EXPECTED_STATUS = PUBLISHABLE | {"pending_rights_review", EXCLUDED_HERO}

def excluded_hero_safe(entry: dict, path: str, tracked: set[str]) -> bool:
    """Exclusion is allowed only for absent, unshipped service WebPs.

    This never grants media rights; it is the deliberate decision not to
    publish unreviewed files, with a tested visual fallback for fresh installs.
    """
    proof = entry.get("exclusion_policy")
    template = ROOT / "templates/service.php"
    helper = ROOT / "app/service_hero_assets.php"
    if not (entry.get("kind") == "site_hero"
            and re.fullmatch(r"assets/img/heroes/[a-z0-9-]+[.]webp", path)
            and isinstance(proof, dict)
            and proof == {
                "reason": "redistribution_rights_not_verified",
                "scope": "omit_from_public_git_and_release",
                "fallback": "service-hero-orbit",
                "retain_installed_host_files": True,
            }
            and path not in tracked and not (ROOT / path).exists()
            and not (ROOT / path).is_symlink()
            and template.is_file() and helper.is_file()):
        return False
    src = template.read_bytes()
    helper_src = helper.read_bytes()
    return (b"service-hero-orbit" in src
            and b"cotativa_service_hero_asset(" in src
            and b"function cotativa_service_hero_asset(" in helper_src
            and b"!is_file(" in helper_src)



def tracked_paths():
    output = subprocess.check_output(["git", "ls-files", "-z"], cwd=ROOT)
    return {s.decode("utf-8") for s in output.split(b"\0") if s}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--release-check", action="store_true",
                        help="Require every required asset present and reviewed")
    args = parser.parse_args()
    data = json.loads(INVENTORY.read_text(encoding="utf-8"))
    assets = data.get("assets", [])
    seen = set()
    errors = []
    present = 0
    missing = 0
    tracked = tracked_paths()

    if data.get("schema") != 1 or not assets:
        errors.append("invalid inventory schema or empty asset list")
    for entry in assets:
        path = entry.get("path", "")
        sha = entry.get("git_blob_sha1", "")
        expected_size = entry.get("size_bytes")
        kind = entry.get("kind")
        status = entry.get("publication_status")

        if (not isinstance(path, str) or not path.startswith(("assets/img/", "admin/assets/dot-office/"))
                or "\\" in path or ".." in Path(path).parts or Path(path).is_absolute()
                or Path(path).suffix.lower() not in EXTENSIONS):
            errors.append("unsafe or unrecognized asset inventory path")
            continue
        if path in seen:
            errors.append(f"{path}: duplicate entry")
            continue
        seen.add(path)
        if kind not in KINDS or status not in EXPECTED_STATUS:
            errors.append(f"{path}: invalid classification or review status")
        if status == "migrated_brand" and kind != "cotativa_brand":
            errors.append(f"{path}: brand-only authorization cannot apply to third-party media")
        if status == "reviewed_and_approved":
            proof = entry.get("rights_evidence")
            fields = ("source", "license_or_authorization", "reviewed_by", "reviewed_at")
            if not isinstance(proof, dict) or any(
                not isinstance(proof.get(key), str) or len(proof[key].strip()) < 3
                for key in fields
            ):
                errors.append(f"{path}: published media lacks verifiable rights-review fields")
        if not re.fullmatch(r"[0-9a-f]{40}", sha) or not isinstance(expected_size, int) or expected_size < 0:
            errors.append(f"{path}: invalid blob hash or size")
            continue
        absolute = ROOT / path
        if status == EXCLUDED_HERO:
            missing += 1
            if not excluded_hero_safe(entry, path, tracked):
                errors.append(f"{path}: exclusion must be an absent untracked service WebP with audited fallback")
            continue
        if not absolute.is_file():
            missing += 1
            if status in PUBLISHABLE or args.release_check:
                errors.append(f"{path}: required file is missing")
            continue
        present += 1
        if status == "pending_rights_review":
            errors.append(f"{path}: published before rights review")
        if path not in tracked:
            errors.append(f"{path}: asset exists but is not tracked")
        if absolute.stat().st_size != expected_size:
            errors.append(f"{path}: size differs from audited source")
        actual_sha = subprocess.check_output(
            ["git", "hash-object", "--", path], cwd=ROOT, text=True
        ).strip()
        if actual_sha != sha:
            errors.append(f"{path}: blob hash differs from audited source")

    unexpected = sorted(
        p for p in tracked
        if Path(p).suffix.lower() in EXTENSIONS and p not in seen
    )
    for path in unexpected:
        errors.append(f"{path}: binary file not present in inventory")
    if args.release_check and any(a.get("publication_status") not in PUBLISHABLE | {EXCLUDED_HERO} for a in assets):
        errors.append("release is blocked: rights review is incomplete")

    mode = "RELEASE" if args.release_check else "SOURCE_QA"
    print(f"MEDIA_GATE_{mode}: expected={len(assets)} present={present} "
          f"missing={missing} errors={len(errors)}")
    for error in errors:
        print("MEDIA_GATE_ERROR: " + error, file=sys.stderr)
    if errors:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
