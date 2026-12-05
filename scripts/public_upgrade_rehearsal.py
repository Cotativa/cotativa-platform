#!/usr/bin/env python3
"""Offline rehearsal of an *existing-installation* upgrade without private heroes.

Never creates deploy/release.json or grants media rights. A hero may be omitted
only while it is absent, recorded as pending, and protected by the tested local
fallback. All other release blockers remain fatal for this rehearsal.
"""
import argparse
import json
import subprocess
import sys
from pathlib import Path

import public_release_preflight as strict

ALLOWED_OPTIONAL_PREFIX = "assets/img/heroes/"
REQUIRED_FALLBACK = (
    "templates/service.php",
    "app/service_hero_assets.php",
    "app/runtime.php",
    "admin/app/deploy_runtime_preflight.php",
    "admin/app/deploy_host_audit.php",
    "app/contact_mail_config.php",
    "app/helpers.php",
)
# Root index.php has not been included in either source tree. An upgrade of
# an existing installation may preserve its host-owned router, but a full
# source release cannot claim completeness without a tracked root controller.
HOST_ONLY_REQUIRED = ("config/app.php", "config/database.php",
                      "storage/install.lock")

def audit_upgrade() -> tuple[dict, list[str]]:
    sha = strict.git("rev-parse", "--verify", "HEAD^{commit}").decode().strip()
    tree = strict.tree(sha)
    eligible, errors, strict_status = strict.analyze(sha)
    inventory_sha = tree["migration/media-inventory.json"][1]
    inventory = json.loads(strict.blob(inventory_sha))
    omitted = set()
    blockers = []
    for entry in inventory["assets"]:
        path = entry.get("path", "")
        status = entry.get("publication_status")
        if status != "pending_rights_review":
            continue
        if (entry.get("kind") != "site_hero"
                or not isinstance(path, str)
                or not path.startswith(ALLOWED_OPTIONAL_PREFIX)
                or not strict.path_allowed(path)
                or path in tree):
            blockers.append("Unapproved media cannot be offered as an optional omission: " + str(path))
        else:
            omitted.add(path)
    removable = {"PENDING_RIGHTS: " + p for p in omitted} | {
        "MISSING_MEDIA: " + p for p in omitted
    }
    # Waive only the missing root controller during an EXISTING-HOST upgrade
    # when the installed version is required by the local runtime preflight.
    router_path = "index.php"
    host_router_required = router_path not in eligible
    preflight_path = "admin/app/deploy_runtime_preflight.php"
    if host_router_required and preflight_path in tree:
        preflight_bytes = strict.blob(tree[preflight_path][1])
        if (b"'index.php'" in preflight_bytes
                and b"adm_deploy_public_upgrade_readiness(" in preflight_bytes
                and "app/contact_mail_config.php" in eligible):
            removable.add("MISSING_RUNTIME_FILE: index.php")
        else:
            blockers.append("Host-only index.php is not protected by the runtime preflight or mail adapter")
    blockers.extend(x for x in errors if x not in removable)
    if not omitted and strict_status["rights_pending"]>0:
        blockers.append("Unresolved media rights not recognized as optional omissions")

    for path in REQUIRED_FALLBACK:
        if path not in eligible:
            blockers.append("Missing tested public-upgrade fallback/dependency: " + path)
    if "templates/service.php" in tree and "app/service_hero_assets.php" in tree:
        template = strict.blob(tree["templates/service.php"][1])
        helper = strict.blob(tree["app/service_hero_assets.php"][1])
        if not (b"cotativa_service_hero_asset(" in template
                and b"service-hero-orbit" in template
                and b"preg_match" in helper):
            blockers.append("Safe local hero fallback was removed or changed")
    if "app/contact_mail_config.php" in tree:
        mail_adapter = strict.blob(tree["app/contact_mail_config.php"][1])
        if (b"function cot_contact_mail_config(" not in mail_adapter
                or b"config/mail.php" not in mail_adapter
                or b"site-default" not in mail_adapter):
            blockers.append("Public contact mail adapter fallback is missing")
    if "app/helpers.php" in tree:
        contact_source = strict.blob(tree["app/helpers.php"][1])
        if b"function send_contact_email(" in contact_source and (
                b"cot_contact_mail_config(" not in contact_source
                or b"contact_mail_config.php" not in contact_source):
            blockers.append("Contact helper bypasses the public mail adapter")
    # A public source may not contain or accidentally ship local runtime files.
    for path in (
        "config/app.php", "config/database.php", "config/secrets.php",
        "config/mail.php", "storage/install.lock", "data/services.php",
    ):
        if path in tree:
            blockers.append("Private runtime file unexpectedly included: " + path)
    status = {
        "source_ref": sha,
        "upgrade_only_candidate": len(blockers)==0,
        "production_release_ready": False,
        "mode": "offline-dry-run",
        "installable_files": len(eligible),
        "optional_omitted_heroes": len(omitted),
        "other_blockers": len(blockers),
        "requires_configured_host": True,
        "host_verified": False,
        "missing_source_root_index": host_router_required,
        "public_contact_mail_adapter": "app/contact_mail_config.php" in eligible,
        "host_only_required_paths": sorted(list(HOST_ONLY_REQUIRED)
                                           + (["index.php"] if host_router_required else [])),
        "requires_host_rollback_test": True,
    }
    return status, blockers


def main() -> int:
    cli = argparse.ArgumentParser()
    cli.add_argument("--assert", dest="assert_ready", action="store_true",
                     help="Fail if the local dry-run has unexpected blockers")
    args = cli.parse_args()
    try:
        result, blockers = audit_upgrade()
        print("PUBLIC_UPGRADE_REHEARSAL " + json.dumps(result, sort_keys=True))
        for item in blockers[:12]:
            print("UPGRADE_REHEARSAL_BLOCKER " + item)
        if len(blockers)>12:
            print("UPGRADE_REHEARSAL_BLOCKER ... " + str(len(blockers)-12)+" additional")
        if args.assert_ready and blockers:
            return 1
        return 0
    except (RuntimeError, KeyError, ValueError, OSError, subprocess.CalledProcessError) as exc:
        print("PUBLIC_UPGRADE_REHEARSAL_FAILED " + str(exc), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
