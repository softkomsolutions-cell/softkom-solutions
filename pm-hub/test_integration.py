import unittest
import sqlite3
import json
import hmac
import hashlib
from integration import initialize, ingest

class IntegrationTests(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        initialize(self.db)
        self.secret = "test-secret-" * 4
    def send(self, event, signature=None, timestamp="1000"):
        body = json.dumps(event).encode()
        sig = hmac.new(self.secret.encode(), timestamp.encode()+b"."+body, hashlib.sha256).hexdigest()
        return ingest(self.db, body, timestamp, signature or sig, self.secret, now=1000)
    def test_duplicate(self):
        e = dict(type="proposal.accepted", event_id="1", project_id="p1", title="Example")
        self.assertEqual(self.send(e)["status"], "accepted")
        self.assertEqual(self.send(e)["status"], "duplicate")
        self.send(dict(e, event_id="2"))
        self.assertEqual(self.db.execute("SELECT count(*) FROM pm_projects").fetchone()[0], 1)
    def test_invalid_signature(self):
        with self.assertRaises(PermissionError):
            self.send({}, signature="invalid")
    def test_expired(self):
        with self.assertRaises(ValueError):
            self.send({}, timestamp="1")
if __name__ == "__main__":
    unittest.main()
