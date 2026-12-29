#!/usr/bin/env python3
"""Verify that the Bitrix files in a test manifest are separate copies."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import sys


def load_file_rows(args, ids):
    mysql = ["mysql", "--batch", "--raw", "--skip-column-names", "--skip-force"]
    if args.user:
        mysql.append("--user=" + args.user)
    if args.password:
        mysql.append("-p")
    mysql.append("--database=" + args.database)
    query = (
        "SELECT ID, COALESCE(HEX(SUBDIR), ''), HEX(FILE_NAME), FILE_SIZE, "
        "COALESCE(HANDLER_ID, '') FROM b_file WHERE ID IN ("
        + ",".join(str(file_id) for file_id in ids)
        + ");\n"
    )
    result = subprocess.run(
        mysql, input=query.encode("ascii"), stdout=subprocess.PIPE, check=True
    )
    rows = {}
    for line in result.stdout.splitlines():
        file_id, subdir, name, size, handler = line.decode("ascii").split("\t")
        rows[int(file_id)] = (
            os.fsdecode(bytes.fromhex(subdir)),
            os.fsdecode(bytes.fromhex(name)),
            int(size),
            handler,
        )
    return rows


def inspect_file(upload, db_row, expected_size):
    subdir, name, db_size, handler = db_row
    if handler not in ("", "0") or db_size != expected_size:
        raise ValueError("the database size or storage handler differs from the fixture")
    subdirectory = Path(subdir)
    if (
        subdirectory.is_absolute()
        or ".." in subdirectory.parts
        or Path(name).name != name
        or name in ("", ".", "..")
    ):
        raise ValueError("unsafe upload path")
    path = upload / subdirectory / name
    if path.resolve(strict=True) != path:
        raise ValueError("the upload path contains a symbolic link")

    before = path.stat()
    if not stat.S_ISREG(before.st_mode) or before.st_size != expected_size:
        raise ValueError("the upload is not a regular file of the expected size")
    digest = hashlib.sha256()
    with path.open("rb") as stream:
        for data in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(data)
    after = path.stat()
    metadata = ("st_dev", "st_ino", "st_size", "st_mtime_ns", "st_ctime_ns")
    if any(getattr(before, field) != getattr(after, field) for field in metadata):
        raise ValueError("the file changed during the scan")
    return (after.st_dev, after.st_ino), digest.hexdigest(), after.st_nlink


def verify(args):
    fixture = json.loads(args.manifest.read_text(encoding="utf-8-sig"))
    groups = fixture["groups"]
    controls = fixture["controls"]
    files = [file for group in groups for file in group["files"]] + controls
    ids = [file["file_id"] for file in files]
    if not groups or any(len(group["files"]) < 2 for group in groups):
        raise ValueError("the manifest must have complete duplicate groups")
    if any(type(file_id) is not int or file_id < 1 for file_id in ids) or len(set(ids)) != len(ids):
        raise ValueError("expected separate positive Bitrix file IDs in the manifest")
    upload = args.upload.resolve(strict=True)
    if not upload.is_dir():
        raise ValueError("expected the Bitrix upload directory")
    rows = load_file_rows(args, ids)
    scanned = {}
    for file in files:
        file_id = file["file_id"]
        if file_id not in rows:
            raise ValueError(f"Bitrix file ID {file_id} is missing from b_file")
        try:
            scanned[file_id] = inspect_file(upload, rows[file_id], file["size"])
        except (OSError, ValueError) as error:
            raise ValueError(f"Bitrix file ID {file_id}: {error}") from error

    group_hashes = set()
    extra_copies = 0
    matches_upload = 0
    complete = True
    for group in groups:
        copies = [scanned[file["file_id"]] for file in group["files"]]
        inodes = {inode for inode, _, _ in copies}
        hashes = {digest for _, digest, _ in copies}
        extra_copies += len(inodes) - 1 if len(hashes) == 1 else 0
        matches_upload += sum(digest == group["sha256"] for _, digest, _ in copies)
        complete &= len(inodes) == len(copies) and len(hashes) == 1
        group_hashes.update(hashes)
        print(
            f"{group['label']}  {len(copies)} Bitrix IDs  "
            f"{len(inodes)} distinct files  {len(hashes)} hashes"
        )

    control_hashes = [scanned[file["file_id"]][1] for file in controls]
    control_is_unique = (
        len(set(control_hashes)) == len(control_hashes)
        and not group_hashes.intersection(control_hashes)
    )
    matches_upload += sum(
        digest == file["sha256"] for file, digest in zip(controls, control_hashes)
    )
    hard_linked = sum(links > 1 for _, _, links in scanned.values())
    expected_extra = sum(len(group["files"]) - 1 for group in groups)
    print(f"\nExtra physical copies: {extra_copies} (expected {expected_extra})")
    print(f"Files matching the upload hash: {matches_upload}/{len(files)}")
    print(f"File entries with hard links: {hard_linked}")
    print(f"Unique controls: {'OK' if control_is_unique else 'FAILED'}")
    passed = complete and len(group_hashes) == len(groups) and control_is_unique and not hard_linked
    print("Physical copy check: " + ("PASS" if passed else "FAIL"))
    return 0 if passed else 1


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("upload", type=Path, help="Bitrix upload directory")
    parser.add_argument("manifest", type=Path, help="JSON test fixture manifest")
    parser.add_argument("database", help="Bitrix MySQL database name")
    parser.add_argument("-u", "--user", help="MySQL username")
    parser.add_argument(
        "-p", "--password", action="store_true", help="prompt for the MySQL password"
    )
    args = parser.parse_args()
    try:
        return verify(args)
    except (OSError, ValueError, KeyError, TypeError, subprocess.CalledProcessError) as error:
        print(f"Verification failed: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
