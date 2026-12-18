#!/usr/bin/env python3
"""Find 20 paths for one group of identical files from a saved duplicate scan."""

import argparse
from contextlib import closing
import hashlib
import os
from pathlib import Path
import re
import sqlite3
import subprocess
import sys
import tempfile


LOCATION_COUNT = 20
JOURNAL_RECORD = re.compile(
    rb"([0-9]+)\t([0-9]+:[0-9]+)\t(-?[0-9]+\.[0-9]+:-?[0-9]+\.[0-9]+)\t([0-9a-f]{64})\n?"
)


def saved_records(journal):
    """Read a fixed prefix even if the scanner keeps appending."""
    with journal.open("rb") as stream:
        remaining = os.fstat(stream.fileno()).st_size
        while remaining:
            line = stream.readline(remaining)
            if not line:
                break
            remaining -= len(line)
            match = JOURNAL_RECORD.fullmatch(line)
            if match:
                size, inode, timestamps, digest = match.groups()
                yield inode, int(size), timestamps, digest


def index_checkpoint(db, journal):
    # This database is disposable. The original checkpoint is opened for reading.
    db.execute("PRAGMA journal_mode = OFF")
    db.execute("PRAGMA temp_store = FILE")
    db.execute("""
        CREATE TABLE saved (
            inode BLOB PRIMARY KEY, size INTEGER, timestamps BLOB, digest BLOB
        ) WITHOUT ROWID
    """)
    db.executemany("INSERT OR REPLACE INTO saved VALUES (?, ?, ?, ?)", saved_records(journal))
    db.execute("CREATE INDEX saved_group ON saved(size, digest)")
    db.execute("""
        CREATE TABLE eligible (
            size INTEGER, digest BLOB, PRIMARY KEY (size, digest)
        ) WITHOUT ROWID
    """)
    db.execute("""
        INSERT INTO eligible
        SELECT size, digest FROM saved
        GROUP BY size, digest HAVING COUNT(*) >= ?
    """, (LOCATION_COUNT,))
    db.execute("""
        CREATE TABLE locations (
            size INTEGER, digest BLOB, inode BLOB, path BLOB,
            PRIMARY KEY (size, digest, inode)
        ) WITHOUT ROWID
    """)
    return {size for (size,) in db.execute("SELECT DISTINCT size FROM eligible")}


def nul_records(stream):
    remainder = b""
    while chunk := stream.read1(65536):
        records = (remainder + chunk).split(b"\0")
        remainder = records.pop()
        yield from records
    if remainder:
        raise ValueError("Incomplete record from find.")


def find_locations(db, target, checkpoint, scratch, sizes):
    # Use the same metadata format and filesystem boundary as the original scan.
    command = [
        "find", "-P", os.fspath(target), "-xdev", "-ignore_readdir_race",
        "-type", "d", "(", "-samefile", os.fspath(checkpoint), "-o",
        "-samefile", os.fspath(scratch), "-o", "!", "-readable", "-o",
        "!", "-executable", ")", "-prune", "-o",
        "-type", "f", "-readable", "-printf", r"%s\t%D:%i\t%T@:%C@\t%p\0",
    ]
    with subprocess.Popen(command, stdout=subprocess.PIPE) as walker:
        try:
            for record in nul_records(walker.stdout):
                size_text, inode, timestamps, path = record.split(b"\t", 3)
                size = int(size_text)
                if size not in sizes:
                    continue
                candidate = db.execute("""
                    SELECT saved.digest
                    FROM saved JOIN eligible USING (size, digest)
                    WHERE inode = ? AND size = ? AND timestamps = ?
                """, (inode, size, timestamps)).fetchone()
                if candidate is None:
                    continue

                digest = candidate[0]
                inserted = db.execute(
                    "INSERT OR IGNORE INTO locations VALUES (?, ?, ?, ?)",
                    (size, digest, inode, path),
                )
                if inserted.rowcount == 0:
                    continue  # Another path to an inode already counted.
                paths = db.execute("""
                    SELECT path FROM locations
                    WHERE size = ? AND digest = ? LIMIT ?
                """, (size, digest, LOCATION_COUNT)).fetchall()
                if len(paths) == LOCATION_COUNT:
                    return size, digest.decode("ascii"), [path for (path,) in paths]

            if walker.wait():
                raise RuntimeError("find could not finish walking the directory.")
        finally:
            # Close the walk immediately once a group reaches the requested count.
            if walker.poll() is None:
                walker.terminate()
    return None


def write_report(directory, target, result):
    size, digest, paths = result
    with tempfile.NamedTemporaryFile(
        mode="w", encoding="utf-8", errors="backslashreplace", delete=False,
        dir=directory, prefix=f"{target.name or 'root'}.duplicate-locations.", suffix=".txt",
    ) as report:
        print(f"SHA-256: {digest}", file=report)
        print(f"Bytes per file: {size}", file=report)
        print(f"Locations: {len(paths)}", file=report)
        for path in paths:
            name = os.fsdecode(path)
            print(name if all(character.isprintable() for character in name) else repr(name),
                  file=report)
    return report.name


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path, help="directory used for the duplicate scan")
    args = parser.parse_args()
    try:
        target = args.directory.resolve(strict=True)
        if not target.is_dir():
            raise ValueError(f"Expected a directory: {target}")
        directory = Path(__file__).resolve().parent
        target_hash = hashlib.sha256(os.fsencode(target)).hexdigest()
        checkpoint = directory / f".duplicate-scan-{target_hash}"
        journal = checkpoint / "hashes.tsv"
        if checkpoint.is_symlink() or journal.is_symlink() or not journal.is_file():
            raise ValueError(f"No duplicate checkpoint found at {journal}")

        scratch = directory / ".sort-tmp"
        scratch.mkdir(mode=0o700, exist_ok=True)
        if scratch.is_symlink() or scratch.stat().st_uid != os.geteuid():
            raise ValueError(f"Cannot use scratch directory: {scratch}. Run as the scan user.")
        os.environ["SQLITE_TMPDIR"] = os.fspath(scratch)
        with tempfile.TemporaryDirectory(prefix="duplicate-locations-", dir=scratch) as work:
            with closing(sqlite3.connect(Path(work) / "locations.sqlite3")) as db:
                sizes = index_checkpoint(db, journal)
                result = find_locations(db, target, checkpoint, scratch, sizes) if sizes else None
        if result is None:
            print(f"No group of {LOCATION_COUNT} current files matched the checkpoint.", file=sys.stderr)
            return 1
        print(f"Report saved to {write_report(directory, target, result)}")
        return 0
    except (OSError, ValueError, RuntimeError, sqlite3.Error) as error:
        print(f"Duplicate locations: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
