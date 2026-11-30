"""Run a full isolated release capture, offsite retrieval and cold Laravel boot with a local demo database."""
import argparse
import base64
import hashlib
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time
import zipfile
from datetime import datetime, timezone
from pathlib import Path
from uuid import uuid4


def now():
    return datetime.now(timezone.utc)


def inventory(db):
    with sqlite3.connect(db.resolve().as_uri()+"?mode=ro", uri=True) as connection:
        counts = {table: connection.execute("SELECT COUNT(*) FROM "+table).fetchone()[0]
                  for table in ("users","projects","issues","client_tickets","ticket_comments","attachments","packages")}
        versions = connection.execute("SELECT migration,batch FROM migrations ORDER BY migration").fetchall()
        last = connection.execute("SELECT issue_no FROM issues ORDER BY id DESC LIMIT 1").fetchone()
    connection.close()
    return dict(counts=counts,migrations=hashlib.sha256(json.dumps(versions).encode()).hexdigest(),last_issue=last[0] if last else None)


def php(stage, root, work, env):
    result = subprocess.run(["php", Path(__file__).with_suffix(".php"), stage, root, work],
                            env=env, cwd=root, check=True, stdout=subprocess.PIPE)
    try:
        return json.loads(result.stdout)
    except ValueError:
        # Laravel's console handler may render a failure while returning a successful process exit.
        raise RuntimeError(result.stdout.decode(errors="replace")[-1800:]) from None


def run(args):
    project = Path(__file__).resolve().parents[2]
    with tempfile.TemporaryDirectory(prefix="cits-offsite-drill-") as tmp:
        work = Path(tmp)
        for sub in ["remote","uploads","public-files","tools","runtime/framework/views","runtime/framework/cache",
                    "runtime/framework/sessions","runtime/logs","bootstrap","restore","vault","offline"]:
            (work / sub).mkdir(parents=True, exist_ok=True)
        name = "drill-attachment.bin"
        blob = os.urandom(1024)
        (work / "uploads" / name).write_bytes(blob)
        (work/"uploads/meeting.md").write_text("# Recovery meeting\n\n- Confirm restored issue and attachment.\n",encoding="utf8")
        (work/"uploads/workflow.drawio").write_text('<mxGraphModel><root><mxCell id="0"/><mxCell id="1" parent="0"/>'
            '<mxCell id="2" value="Drill Start" vertex="1" parent="1"><mxGeometry x="20" y="20" width="120" height="40" as="geometry"/>'
            '</mxCell></root></mxGraphModel>',encoding="utf8")
        (work / "public-files" / "image.svg").write_text('<svg xmlns="http://www.w3.org/2000/svg"/>')
        for script in ["offsite.py","restore.py"]:
            shutil.copy(project / "app/Services/Backup" / script, work / "tools")
        age = str(args.age.resolve())
        keygen = args.age.with_name("age-keygen" + args.age.suffix)
        key = work / "vault/identity"
        subprocess.run([keygen, "-o", key], check=True, stderr=subprocess.DEVNULL)
        public = subprocess.check_output([keygen, "-y", key], text=True).strip()
        shutil.copy(key,work / "offline/identity")
        escrow = "base64:" + base64.b64encode(os.urandom(32)).decode()
        (work / "offline/app-key").write_text(escrow)
        fixture = work / "fixture.sqlite"
        with sqlite3.connect(args.db.resolve().as_uri()+"?mode=ro",uri=True) as src, sqlite3.connect(fixture) as dst:
            src.backup(dst)
        src.close()
        dst.close()
        expected = inventory(fixture)
        env = dict(os.environ, APP_ENV="testing", APP_DEBUG="false", APP_KEY=escrow, DRILL_AGE=age,
                   DRILL_DB=str(fixture), DRILL_RECIPIENT=public, MAIL_MAILER="array", QUEUE_CONNECTION="null",
                   CACHE_STORE="array", SESSION_DRIVER="array", APP_URL="http://localhost",
                   VIEW_COMPILED_PATH=str(work/"runtime/framework/views"))
        for kind in ["PACKAGES","SERVICES","CONFIG","ROUTES","EVENTS"]:
            env["APP_"+kind+"_CACHE"] = str(work/"bootstrap"/(kind+".php"))
        if args.db.resolve() == project/"database/database.sqlite":
            env["DRILL_BUNDLED_DEMO"] = "1"
        if args.schema_smoke:
            env["DRILL_SCHEMA_SMOKE"] = "1"
        release = "workspace"
        if env.get("DRILL_BUNDLED_DEMO"):
            # This existing seeded fixture predates the issue recycle-bin migration.
            # Stage its matching release, then capture those files with today's backup engine.
            release = "4f42495"
            tree = work/"source"
            tree.mkdir()
            archive = work/"release.zip"
            paths = ["app","bootstrap","config","database/migrations","database/seeders","resources",
                     "routes","public","artisan","composer.json","composer.lock","package.json","package-lock.json","vite.config.js"]
            subprocess.run(["git","archive","--format=zip","-o",archive,release,"--",*["cits/"+p for p in paths]],
                           cwd=project.parent,check=True)
            with zipfile.ZipFile(archive) as z:
                z.extractall(tree)
            site = tree/"cits"
            for lock in ("composer.lock","package-lock.json"):
                if (site/lock).read_bytes().replace(b"\r\n",b"\n") != (project/lock).read_bytes().replace(b"\r\n",b"\n"):
                    raise RuntimeError("Installed dependencies differ from the fixture release: "+lock)
            shutil.copytree(project/"vendor",site/"vendor")
            modules = site/"node_modules"
            if os.name == "nt":
                subprocess.run(["cmd","/d","/c","mklink","/J",modules,project/"node_modules"],check=True,stdout=subprocess.DEVNULL)
            else:
                modules.symlink_to(project/"node_modules",target_is_directory=True)
            subprocess.run(["node",project/"node_modules/vite/bin/vite.js","build"],cwd=site,check=True,stdout=subprocess.DEVNULL)
            env["DRILL_SOURCE_RELEASE"] = str(site)
        capture = php("capture",project,work,env)
        outage = now()
        start = time.monotonic()
        assigned = now()
        if (work/"source").is_dir():
            (work/"source").rename(work/"unavailable-source")
        fixture.rename(work/"unavailable-source.sqlite")
        (work/"state").rename(work/"unavailable-state")
        if (work/"vault/demo-login").exists():
            shutil.copy(work/"vault/demo-login", work/"offline/demo-login")
        restore_started = now()
        cfg = work / "offsite.json"
        cfg.write_text(json.dumps({"key_ids":[capture["key_id"]],"destinations":{
            "lab":{"offsite":True,"directory":str(work/"remote")}}}))
        # Recovery subprocesses use copied recovery tools, escrow and remote only.
        for which in ["vault","offline"]:
            bundle = work / (which + ".zip")
            subprocess.run([sys.executable,work/"tools/offsite.py","fetch",cfg,"--destination","lab",
                            "--id",capture["id"],"--output",bundle],cwd=work,check=True)
            plain = work / (which + "-site.zip")
            subprocess.run([sys.executable,work/"tools/restore.py",bundle,"--identity",work/which/"identity",
                            "--age",age,"--output",plain],cwd=work,check=True)
            if which == "vault":
                (work/"vault").rename(work/"unavailable-vault")
        def digest(path):
            with path.open("rb") as f:
                return hashlib.file_digest(f,"sha256").hexdigest()
        if digest(work/"vault-site.zip") != digest(plain):
            raise RuntimeError("Two escrow paths recovered different contents")
        root = work / "restore/private"
        with zipfile.ZipFile(plain) as z:
            z.extractall(work/"restore")
        (work/"restore/public").rename(root/"public")
        for sub in ["bootstrap/cache","storage/framework/views","storage/framework/cache","storage/framework/sessions","storage/logs"]:
            (root/sub).mkdir(parents=True,exist_ok=True)
        if (root/"storage/app/private"/name).read_bytes() != blob or not (root/"storage/app/public/image.svg").is_file():
            raise RuntimeError("Persistent file mismatch")
        env["DRILL_DB"] = str(work/"restore/database.sqlite")
        if inventory(Path(env["DRILL_DB"])) != expected:
            raise RuntimeError("Restored migration, table counts or last issue differ")
        env["APP_KEY"] = (work / "offline/app-key").read_text()
        for kind in ["PACKAGES","SERVICES","CONFIG","ROUTES","EVENTS"]:
            env["APP_"+kind+"_CACHE"] = str(root/"bootstrap/cache"/(kind+".php"))
        env["VIEW_COMPILED_PATH"] = str(root/"storage/framework/views")
        checks = php("verify",root,work,env)
        browser = args.browser or os.environ.get("DRILL_BROWSER") or shutil.which("chromium")
        if not browser:
            raise RuntimeError("Set --browser to a local Chromium executable")
        ui = subprocess.run(["node",Path(__file__).with_name("browser.mjs"),root,work,browser],
                            cwd=work,check=True,stdout=subprocess.PIPE,timeout=130)
        checks["browser"] = json.loads(ui.stdout)
        report = dict(release=release, batch=capture["id"], data_at=capture["data_at"], outage=outage.isoformat(),
                      assigned=assigned.isoformat(), restore_started=restore_started.isoformat(), operator="local-drill", completed=now().isoformat(),
                      rto_seconds=round(time.monotonic()-start,2),
                      rpo_seconds=(outage-datetime.fromisoformat(capture["data_at"])).total_seconds(),
                      bytes=plain.stat().st_size, checks=checks)
        print(json.dumps(report))
        if args.report:
            with args.report.open("x") as f:
                json.dump(report,f,indent=2)
        roles_ok = checks.get("admin_page") == 200 if args.schema_smoke else set(checks["roles"]) == {"admin","internal","client"}
        if not roles_ok or max(report["rto_seconds"],report["rpo_seconds"]) > 86400:
            raise RuntimeError("Role or time objective incomplete")


if __name__ == "__main__":
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--db",type=Path,required=True)
    p.add_argument("--age",type=Path,required=True)
    p.add_argument("--report",type=Path)
    p.add_argument("--browser",type=Path)
    p.add_argument("--schema-smoke",action="store_true",help="Verify the recovered current admin UI against a current-schema fixture without business rows")
    run(p.parse_args())
