"""Regression checks for additive project storage."""
import sqlite3
import unittest
from storage import migrate

class StorageTests(unittest.TestCase):
    def setUp(self):
        self.db = sqlite3.connect(":memory:")
        self.addCleanup(self.db.close)
        migrate(self.db)
    def test_persistence_and_cascade(self):
        self.db.execute("INSERT INTO pm_projects(external_id,title) VALUES ('p1','Project')")
        self.db.execute("INSERT INTO pm_project_details(project_id,owner,revenue_cents,cost_cents) VALUES (1,'Owner',10000,3000)")
        self.db.execute("INSERT INTO pm_tasks(project_id,title) VALUES (1,'Task')")
        self.db.commit()
        migrate(self.db)
        self.assertEqual(self.db.execute("SELECT revenue_cents-cost_cents FROM pm_project_details").fetchone()[0],7000)
        self.db.execute("DELETE FROM pm_projects WHERE id=1")
        self.assertEqual(self.db.execute("SELECT count(*) FROM pm_tasks").fetchone()[0],0)
    def test_orphan_rejected(self):
        with self.assertRaises(sqlite3.IntegrityError):
            self.db.execute("INSERT INTO pm_tasks(project_id,title) VALUES (99,'Task')")
