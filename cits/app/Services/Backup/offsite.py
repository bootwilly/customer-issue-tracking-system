"""Standalone CITS offsite monitor and restore-set reader. Python 3.9+, no Laravel."""

import argparse
import hashlib
import json
import os
import re
import shutil
import smtplib
import ssl
import subprocess
import tempfile
import zipfile
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from email.message import EmailMessage
from pathlib import Path
from uuid import UUID


def instant(value):
    if not isinstance(value, str):
        raise ValueError("Timestamp must be text")
    t = datetime.fromisoformat(value.replace("Z", "+00:00"))
    if not t.tzinfo:
        raise ValueError("Timestamp requires timezone")
    return t.astimezone(timezone.utc)


def valid_id(value):
    try:
        return isinstance(value, str) and str(UUID(value)) == value
    except ValueError:
        return False


class Destination:
    def __init__(self, config):
        self.config = config

    def command(self, *args):
        return subprocess.run([self.config.get("rclone", "rclone"), "--config",
                               self.config["config"], *args], check=True,
                              stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                              timeout=self.config.get("timeout", 3600)).stdout

    def names(self):
        if "directory" in self.config:
            return [p.name for p in Path(self.config["directory"]).iterdir() if p.is_file()]
        return self.command("lsf", "--files-only", "--max-depth", "1", self.config["remote"]).decode().splitlines()

    def read(self, name, target):
        if "directory" in self.config:
            root = Path(self.config["directory"]).resolve(strict=True)
            source = (root / name).resolve(strict=True)
            if source.parent != root:
                raise ValueError("Object outside configured directory")
            shutil.copyfile(source, target)
        else:
            self.command("copyto", "--ignore-times", self.config["remote"].rstrip("/") + "/" + name, str(target))

    def catalog(self, work, now, keys):
        rows, damaged = {}, 0
        for name in self.names():
            if not re.fullmatch(r"[a-f0-9-]{36}\.zip\.age\.verified\.json", name):
                continue
            try:
                path = work / "receipt"
                self.read(name, path)
                if path.stat().st_size > 65536:
                    raise ValueError()
                r = json.loads(path.read_bytes())
                if not isinstance(r, dict):
                    raise ValueError("Invalid receipt")
                # Early full-only releases named the ciphertext after the run and had no lineage fields.
                if "type" not in r and "object" not in r and not r.get("base_id") and r["id"] == name[:36]:
                    r.update(type="full", object=r["id"] + ".zip.age", base_id=None)
                if (not valid_id(r["id"]) or not valid_id(name[:36]) or r["object"] + ".verified.json" != name
                    or not re.fullmatch("[a-f0-9]{64}", r["sha256"]) or r["key_id"] not in keys
                    or type(r["bytes"]) is not int or r["bytes"] <= 0 or instant(r["data_at"]) > now
                    or r["type"] not in ("base", "full", "differential")
                    or (r["type"] == "differential" and not valid_id(r["base_id"]))
                    or (r["type"] != "differential" and r.get("base_id") is not None)):
                    raise ValueError()
                rows[r["id"]] = r
            except (ValueError, KeyError, TypeError, OSError, subprocess.SubprocessError):
                damaged += 1
        return rows, damaged

    def payload(self, part, path):
        self.read(part["object"], path)
        sha = hashlib.sha256()
        with path.open("rb") as file:
            for block in iter(lambda: file.read(1024 * 1024), b""):
                sha.update(block)
        if path.stat().st_size != part["bytes"] or sha.hexdigest() != part["sha256"]:
            raise ValueError("Ciphertext verification failed")

    def find(self, work, now, keys, wanted=None, bundle=None, listing=None):
        rows, damaged = self.catalog(work, now, keys)
        checked = set()
        for r in sorted(rows.values(), key=lambda x: instant(x["data_at"]), reverse=True):
            if wanted and wanted != r["id"]:
                continue
            parts = [r]
            if r["type"] == "differential":
                base = rows.get(r["base_id"])
                if not base or base["type"] != "base" or instant(base["data_at"]) > instant(r["data_at"]):
                    damaged += 1
                    continue
                parts.insert(0, base)
            try:
                for part in parts:
                    if bundle or part["id"] not in checked:
                        path = work / (part["id"] if bundle else "verify")
                        self.payload(part, path)
                        checked.add(part["id"])
            except (ValueError, OSError, subprocess.SubprocessError):
                damaged += 1
                continue
            if bundle:
                meta = {"format": 1, "id": r["id"], "base_id": r.get("base_id"), "data_at": r["data_at"], "parts": []}
                with bundle.open("xb") as output:
                    try:
                        with zipfile.ZipFile(output, "w", allowZip64=True) as archive:
                            for part in parts:
                                name = part["id"] + ".zip.age"
                                archive.write(work / part["id"], name)
                                meta["parts"].append({**part, "name": name})
                            archive.writestr("restore-set.json", json.dumps(meta))
                            archive.write(Path(__file__).with_name("restore.py"), "restore.py")
                    except BaseException:
                        output.close()
                        bundle.unlink()
                        raise
            if listing is None:
                return r, damaged
            listing.append(r)
        return None, damaged


def level(data, now):
    if not data or now - instant(data) > timedelta(hours=24):
        return "breach"
    return "warning" if now - instant(data) >= timedelta(hours=16) else "ok"


def send(cfg, body):
    m = EmailMessage()
    m["From"], m["To"], m["Subject"] = cfg["from"], cfg["to"], "CITS 異地備份狀態通知"
    m.set_content(body)
    context = ssl.create_default_context()
    with smtplib.SMTP(cfg["host"], cfg["port"], timeout=30) as smtp:
        if cfg.get("starttls", True):
            smtp.starttls(context=context)
        elif cfg["host"] not in ("localhost", "127.0.0.1", "::1"):
            raise ValueError("Remote mail requires TLS")
        if cfg.get("user"):
            smtp.login(cfg["user"], os.environ[cfg["password_env"]])
        smtp.send_message(m)


@contextmanager
def locked(path):
    with path.open("a+b") as f:
        if os.name == "nt":
            import msvcrt
            f.seek(0)
            msvcrt.locking(f.fileno(), msvcrt.LK_NBLCK, 1)
        else:
            import fcntl
            fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def monitor(config, now, deliver=send):
    path = Path(config["state"])
    path.parent.mkdir(parents=True, exist_ok=True)
    with locked(path.with_suffix(".lock")), tempfile.TemporaryDirectory() as tmp:
        state = json.loads(path.read_bytes()) if path.exists() else {}
        results, qualifying = {}, []
        for name, dest in config["destinations"].items():
            try:
                row, damaged = Destination(dest).find(Path(tmp), now, config["key_ids"])
                data = row["data_at"] if row else None
                result = dict(level=level(data, now), data_at=data, damaged=bool(damaged))
                if row and dest["offsite"] is True:
                    qualifying.append(data)
            except (OSError, ValueError, subprocess.SubprocessError):
                result = dict(level="unavailable", data_at=None, damaged=False)
            results["destination/" + name] = result
        best = max(qualifying, key=instant, default=None)
        results["site"] = dict(level=level(best, now), data_at=best, damaged=False)
        for name, result in results.items():
            result["checked_at"] = now.isoformat()
            old = state.get(name, {})
            status = result["level"]
            same_breach = status == "breach" and old.get("level") == "breach"
            due = instant(old["next_reminder"]) if same_breach and old.get("next_reminder") else None
            repeat = due is not None and now >= due
            changed = (status, result["damaged"]) != (old.get("level", "ok"), old.get("damaged", False))
            if changed or repeat:
                mail = dict(config["smtp"])
                if same_breach and old.get("recipient"):
                    mail["to"] = old["recipient"]
                deliver(mail, f"{name} | {status} | 還原點資料時間 {result['data_at'] or '無'} | 缺件 {result['damaged']} | {now.isoformat()}")
                result["sent"] = now.isoformat()
            else:
                result["sent"] = old.get("sent")
            if status == "breach":
                result["recipient"] = old.get("recipient", config["smtp"]["to"]) if same_breach else config["smtp"]["to"]
                if due is None:
                    due = now + timedelta(hours=6)
                while due <= now:
                    due += timedelta(hours=6)
                result["next_reminder"] = due.isoformat()
            state[name] = result
            with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, delete=False) as out:
                json.dump(state, out)
            os.replace(out.name, path)
        return results


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("operation", choices=["check", "list", "fetch", "raw"])
    p.add_argument("config", type=Path)
    p.add_argument("--destination")
    p.add_argument("--id")
    p.add_argument("--output", type=Path)
    a = p.parse_args()
    cfg = json.loads(a.config.read_bytes())
    now = datetime.now(timezone.utc)
    if a.operation == "check":
        results = monitor(cfg, now)
        summary = {name:{key:row[key] for key in ("checked_at","level","data_at","damaged")}
                   for name,row in results.items()}
        body = json.dumps(summary)
        if a.output:
            if a.output.resolve() == Path(cfg["state"]).resolve():
                p.error("Report and private monitor state must use separate paths")
            with tempfile.NamedTemporaryFile(mode="w",dir=a.output.parent,delete=False) as out:
                out.write(body)
            os.replace(out.name,a.output)
        print(body)
        return
    dest = Destination(cfg["destinations"][a.destination])
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        if a.operation == "list":
            rows = []
            _, errors = dest.find(work, now, cfg["key_ids"], listing=rows)
            print(json.dumps({"restore_points": rows, "invalid": errors}))
        else:
            if not a.output or not a.id or not valid_id(a.id):
                p.error("Retrieval requires --id and --output")
            if a.operation == "raw":
                row = dest.catalog(work, now, cfg["key_ids"])[0].get(a.id)
                if not row:
                    raise SystemExit("No verified receipt for this point")
                verified = work/"cipher"
                dest.payload(row, verified)
                with a.output.open("xb") as out:
                    try:
                        with verified.open("rb") as src:
                            shutil.copyfileobj(src, out)
                    except BaseException:
                        out.close()
                        a.output.unlink()
                        raise
            elif not dest.find(work, now, cfg["key_ids"], a.id, a.output)[0]:
                raise SystemExit("No complete verified restore set")


if __name__ == "__main__":
    main()
