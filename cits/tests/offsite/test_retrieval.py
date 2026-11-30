import base64
import hashlib
import json
import os
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.request
import zipfile
from datetime import datetime, timezone
from pathlib import Path
from uuid import uuid4


TOOLS = Path(__file__).resolve().parents[2] / "app/Services/Backup"


class IndependentRetrieval(unittest.TestCase):
    def test_readonly_remote_two_escrows_rotated_keys_and_historical_restore(self):
        rclone = os.environ.get("BACKUP_TEST_RCLONE") or shutil.which("rclone")
        age = os.environ.get("BACKUP_TEST_AGE") or shutil.which("age")
        if not age or not rclone:
            self.skipTest("Requires age and rclone")
        keygen = Path(age).with_name("age-keygen"+Path(age).suffix)
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            remote = root/"remote"
            remote.mkdir()
            escrow = [root/"vault",root/"offline"]
            for directory in escrow:
                directory.mkdir()
            ids, keys, digests = [], [], {}
            for idx, kind in enumerate(["base","differential"]):
                key = escrow[0]/str(idx)
                subprocess.run([keygen,"-o",key], check=True, stderr=subprocess.DEVNULL)
                shutil.copy(key,escrow[1]/key.name)
                recipient = subprocess.check_output([keygen,"-y",key]).strip()
                keys.append(hashlib.sha256(recipient).hexdigest())
                uid = str(uuid4())
                ids.append(uid)
                data_at = datetime.now(timezone.utc).isoformat()
                with zipfile.ZipFile(root/"plain","w") as z:
                    for name, value in {"manifest.json":json.dumps({"id":uid}).encode(),
                                        "database.sqlite":bytes([idx]),
                                        **({"shared":b"version"} if not idx else {})}.items():
                        z.writestr(name,value)
                        digests[name]=hashlib.sha256(value).hexdigest()
                    if idx:
                        z.writestr("backup-diff.json",json.dumps({"format":1,"base_id":ids[0],"id":uid,"files":digests,"removed":[]}))
                obj = (str(uuid4()) if idx else uid)+".zip.age"
                dest = remote/obj
                subprocess.run([age,"-r",recipient.decode(),"-o",dest,root/"plain"],check=True)
                (remote/(obj+".verified.json")).write_text(json.dumps(dict(id=uid,type=kind,
                    base_id=ids[0] if idx else None,object=obj,data_at=data_at,bytes=dest.stat().st_size,
                    sha256=hashlib.sha256(dest.read_bytes()).hexdigest(),key_id=keys[-1])))
            password = secrets.token_urlsafe(24)
            authfile = root/"auth"
            authfile.write_text("reader:{SHA}"+base64.b64encode(hashlib.sha1(password.encode()).digest()).decode()+"\n")
            with socket.socket() as probe:
                probe.bind(("127.0.0.1",0))
                port = probe.getsockname()[1]
            url = f"http://127.0.0.1:{port}"
            server = subprocess.Popen([rclone,"serve","webdav",remote,"--addr",f"127.0.0.1:{port}",
                                       "--htpasswd",authfile,"--read-only"],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            try:
                header = {"Authorization":"Basic "+base64.b64encode(("reader:"+password).encode()).decode()}
                for _ in range(100):
                    try:
                        with urllib.request.urlopen(urllib.request.Request(url,headers=header),timeout=2):
                            break
                    except OSError:
                        time.sleep(.1)
                with self.assertRaises(urllib.error.HTTPError) as error:
                    urllib.request.urlopen(urllib.request.Request(url+"/write-test",data=b"x",method="PUT",headers=header))
                error.exception.close()
                self.assertFalse((remote/"write-test").exists())
                obscured = subprocess.check_output([rclone,"obscure","-"],input=password.encode()).decode().strip()
                for directory in escrow:
                    cfg = directory/"remote.conf"
                    cfg.write_text(f"[lab]\ntype=webdav\nurl={url}\nuser=reader\npass={obscured}\n")
                    policy = directory/"policy.json"
                    policy.write_text(json.dumps({"key_ids":keys,"destinations":{"lab":{
                        "offsite":True,"config":str(cfg),"remote":"lab:","rclone":rclone}}}))
                    bundle = directory/"bundle.zip"
                    raw = directory/"part.age"
                    subprocess.run([sys.executable,TOOLS/"offsite.py","raw",policy,"--destination","lab",
                                    "--id",ids[1],"--output",raw],check=True)
                    self.assertEqual(dest.read_bytes(),raw.read_bytes())
                    subprocess.run([sys.executable,TOOLS/"offsite.py","fetch",policy,"--destination","lab",
                                    "--id",ids[1],"--output",bundle],check=True)
                    subprocess.run([sys.executable,TOOLS/"restore.py",bundle,"--age",age,
                                    "--identity",directory/"0","--identity",directory/"1","--output",directory/"restored.zip"],check=True)
                    with zipfile.ZipFile(directory/"restored.zip") as z:
                        self.assertEqual(b"version",z.read("shared"))
                        self.assertEqual(bytes([1]),z.read("database.sqlite"))
            finally:
                server.terminate()
                server.wait(timeout=15)
