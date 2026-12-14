"""Private PM Hub integration receiver. Standard library; no external dependencies.
Call ingest() only from an HTTPS POST handler; configure a private secret.
"""
import hashlib
import hmac
import json
import sqlite3
import time

def initialize(db):
    db.executescript("""
    CREATE TABLE IF NOT EXISTS pm_projects (
      id INTEGER PRIMARY KEY, external_id TEXT UNIQUE NOT NULL,
      title TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'To do'
    );
    CREATE TABLE IF NOT EXISTS pm_events (
      event_id TEXT PRIMARY KEY, external_id TEXT NOT NULL,
      event_type TEXT NOT NULL, received_at INTEGER NOT NULL
    );
    """)

def ingest(db, body, timestamp, signature, secret, now=None):
    if not secret or len(secret) < 32:
        raise ValueError("Integration secret not configured")
    now = int(time.time()) if now is None else now
    if len(body) > 65536 or abs(now - int(timestamp)) > 300:
        raise ValueError("Invalid request size or timestamp")
    expected = hmac.new(secret.encode(), timestamp.encode() + b"." + body,
                        hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, signature):
        raise PermissionError("Invalid signature")
    event = json.loads(body)
    if event.get("type") != "proposal.accepted":
        raise ValueError("Unsupported event")
    event_id, external_id, title = (event[k] for k in ("event_id", "project_id", "title"))
    if not all(isinstance(v, str) and 0 < len(v) <= 250 for v in (event_id, external_id, title)):
        raise ValueError("Invalid event fields")
    with db:
        inserted = db.execute("INSERT OR IGNORE INTO pm_events VALUES (?,?,?,?)",
                              (event_id, external_id, event["type"], now))
        if not inserted.rowcount:
            return {"status": "duplicate"}
        db.execute("INSERT OR IGNORE INTO pm_projects (external_id,title) VALUES (?,?)",
                   (external_id,title))
    return {"status": "accepted"}
