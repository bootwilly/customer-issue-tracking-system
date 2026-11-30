"""Rebuild a CITS restore point in an empty output ZIP. Requires age and Python 3."""

import argparse
import hashlib
import json
import shutil
import subprocess
import tempfile
import zipfile
from contextlib import ExitStack
from copy import copy
from pathlib import Path


def stream(source, target):
    digest = hashlib.sha256()
    while block := source.read(1024 * 1024):
        target.write(block)
        digest.update(block)
    return digest.hexdigest()


def rebuild(bundle, identities, output, age):
    with tempfile.TemporaryDirectory() as temp, ExitStack() as stack:
        outer = stack.enter_context(zipfile.ZipFile(bundle))
        meta = json.loads(outer.read("restore-set.json"))
        base_id = meta["base_id"]
        ids = [base_id, meta["id"]] if base_id else [meta["id"]]
        if meta["format"] != 1 or [p["id"] for p in meta["parts"]] != ids:
            raise ValueError("Invalid restore set or part order")
        archives = []
        for index, part in enumerate(meta["parts"]):
            encrypted = Path(temp) / f"{index}.age"
            plain = Path(temp) / f"{index}.zip"
            with outer.open(part["name"]) as src, encrypted.open("xb") as dst:
                if stream(src, dst) != part["sha256"]:
                    raise ValueError("Ciphertext checksum mismatch")
            args = [age, "-d"]
            for identity in identities:
                args.extend(["-i", identity])
            subprocess.run([*args, "-o", plain, encrypted], check=True)
            archive = stack.enter_context(zipfile.ZipFile(plain))
            if json.loads(archive.read("manifest.json"))["id"] != part["id"]:
                raise ValueError("Archive does not match its restore point")
            archives.append(archive)
        result = plain
        if base_id:
            base, delta = archives
            plan = json.loads(delta.read("backup-diff.json"))
            if (plan["format"], plan["base_id"], plan["id"]) != (1, base_id, meta["id"]):
                raise ValueError("Differential archive references a different Base")
            if set(base.namelist()) - set(plan["files"]) != set(plan["removed"]):
                raise ValueError("Removal list does not match Base")
            delta_names = set(delta.namelist())
            result = Path(temp) / "restored.zip"
            with zipfile.ZipFile(result, "x", allowZip64=True) as restored:
                for name, expected in plan["files"].items():
                    source = delta if name in delta_names else base
                    info = copy(source.getinfo(name))
                    if info.is_dir():
                        restored.writestr(info, b"")
                        continue
                    with source.open(name) as src, restored.open(info, "w", force_zip64=True) as dst:
                        if stream(src, dst) != expected:
                            raise ValueError(f"Restored checksum mismatch: {name}")
        # Open exclusively after all checks; never overwrite an existing restore.
        with output.open("xb") as dst:
            try:
                with result.open("rb") as src:
                    shutil.copyfileobj(src, dst)
            except BaseException:
                dst.close()
                output.unlink()
                raise


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("bundle", type=Path)
    parser.add_argument("--identity", action="append", required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--age", default="age")
    args = parser.parse_args()
    rebuild(args.bundle, args.identity, args.output, args.age)
