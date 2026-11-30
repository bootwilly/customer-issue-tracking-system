import hashlib
import json
import socketserver
import sys
import tempfile
import threading
import unittest
from datetime import datetime, timedelta, timezone
from email import policy
from email.parser import BytesParser
from pathlib import Path
from uuid import uuid4

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "app/Services/Backup"))
import offsite


class Mailbox(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 isolated\r\n")
        while line := self.rfile.readline():
            if line.upper().startswith(b"DATA"):
                self.wfile.write(b"354 message\r\n")
                body = []
                while (line := self.rfile.readline()) != b".\r\n":
                    body.append(line)
                self.server.messages.append(b"".join(body))
            if line.upper().startswith(b"QUIT"):
                self.wfile.write(b"221 bye\r\n")
                return
            self.wfile.write(b"250 OK\r\n")


class RecoveryTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.t = datetime(2026, 11, 26, 2, tzinfo=timezone(timedelta(hours=8)))
        self.smtp = socketserver.TCPServer(("127.0.0.1", 0), Mailbox)
        self.smtp.messages = []
        threading.Thread(target=self.smtp.serve_forever, daemon=True).start()
        self.addCleanup(self.smtp.server_close)
        self.addCleanup(self.smtp.shutdown)
        self.cfg = {"state": str(self.root / "events.json"), "key_ids": ["known"],
                    "smtp": {"host": "127.0.0.1", "port": self.smtp.server_address[1], "starttls": False,
                             "from": "monitor@example.invalid", "to": "ops@example.invalid"},
                    "destinations": {}}
        for name in ("nas", "s3"):
            (self.root / name).mkdir()
            self.cfg["destinations"][name] = {"directory": str(self.root / name), "offsite": True}

    def point(self, name, at, kind="full", base=None):
        uid = str(uuid4())
        obj = (uid if not base else str(uuid4())) + ".zip.age"
        data = uid.encode()
        r = dict(id=uid, object=obj, bytes=len(data), sha256=hashlib.sha256(data).hexdigest(),
                 type=kind, base_id=base, data_at=at.isoformat(), key_id="known")
        p = self.root / name / obj
        p.write_bytes(data)
        p.with_suffix(".age.verified.json").write_text(json.dumps(r))
        return uid, p

    def test_boundaries_reminders_and_recovery_over_independent_smtp(self):
        del self.cfg["destinations"]["s3"]
        self.point("nas", self.t)
        for hours, sec, status, count in [(16,0,"warning",2),(24,0,"warning",2),(24,1,"breach",4),
                                           (30,1,"breach",6),(36,1,"breach",8)]:
            r = offsite.monitor(self.cfg, self.t + timedelta(hours=hours, seconds=sec))
            self.assertEqual(status, r["site"]["level"])
            self.assertEqual(count, len(self.smtp.messages))
            message = BytesParser(policy=policy.default).parsebytes(self.smtp.messages[-1])
            self.assertIn(self.t.isoformat(), message.get_content())
            self.assertEqual("ops@example.invalid", str(message["To"]))
        self.point("nas", self.t + timedelta(hours=37))
        offsite.monitor(self.cfg, self.t + timedelta(hours=37, seconds=1))
        offsite.monitor(self.cfg, self.t + timedelta(hours=42, seconds=1))
        self.assertEqual(10, len(self.smtp.messages))

    def test_only_complete_offsite_dependencies_count(self):
        self.point("s3", self.t - timedelta(hours=30))
        base, path = self.point("nas", self.t - timedelta(hours=12), "base")
        self.point("nas", self.t - timedelta(hours=6), "differential", base)
        r = offsite.monitor(self.cfg, self.t)
        self.assertEqual("ok", r["site"]["level"])
        self.assertEqual("breach", r["destination/s3"]["level"])
        self.cfg["destinations"]["nas"]["offsite"] = False
        self.assertEqual("breach", offsite.monitor(self.cfg, self.t)["site"]["level"])
        self.cfg["destinations"]["nas"]["offsite"] = True
        path.write_bytes(b"bad")
        self.assertTrue(offsite.monitor(self.cfg, self.t)["destination/nas"]["damaged"])
        self.assertEqual("breach", offsite.monitor(self.cfg, self.t)["site"]["level"])
        self.cfg["key_ids"] = []
        self.assertIsNone(offsite.monitor(self.cfg, self.t)["site"]["data_at"])

    def test_failed_mail_retries_and_original_group_receives_reminder(self):
        del self.cfg["destinations"]["s3"]
        def unavailable(config, body):
            raise OSError("isolated SMTP outage")
        with self.assertRaises(OSError):
            offsite.monitor(self.cfg, self.t, unavailable)
        sent = []
        def sink(config, body):
            sent.append((config["to"], body))
        offsite.monitor(self.cfg, self.t + timedelta(minutes=5), sink)
        self.assertEqual(2,len(sent))
        self.cfg["smtp"]["to"] = "replacement@example.invalid"
        offsite.monitor(self.cfg, self.t + timedelta(hours=6), sink)
        self.assertEqual(2,len(sent))
        offsite.monitor(self.cfg, self.t + timedelta(hours=6, minutes=5), sink)
        self.assertEqual(["ops@example.invalid"]*4,[address for address, _ in sent])

    def test_bad_receipt_and_missing_new_base_fall_back_to_legacy_full(self):
        uid, p = self.point("nas",self.t - timedelta(hours=7))
        receipt = p.with_suffix(".age.verified.json")
        saved = json.loads(receipt.read_bytes())
        for field in ["type","object","base_id"]:
            del saved[field]
        receipt.write_text(json.dumps(saved))
        self.point("nas",self.t - timedelta(minutes=1),"differential",str(uuid4()))
        (p.parent/(str(uuid4())+".zip.age.verified.json")).write_text('[]')
        result = offsite.monitor(self.cfg,self.t)
        self.assertEqual(saved["data_at"],result["site"]["data_at"])
        self.assertTrue(result["destination/nas"]["damaged"])
