"""Additive project/task schema for PM Hub. No production migration is run here."""
from integration import initialize

def migrate(db):
    initialize(db)
    db.execute("PRAGMA foreign_keys=ON")
    db.executescript("""
    CREATE TABLE IF NOT EXISTS pm_project_details (
      project_id INTEGER PRIMARY KEY REFERENCES pm_projects(id) ON DELETE CASCADE,
      owner TEXT NOT NULL DEFAULT '',
      priority TEXT NOT NULL DEFAULT 'Medium',
      due_date TEXT,
      notes TEXT NOT NULL DEFAULT '',
      revenue_cents INTEGER,
      cost_cents INTEGER
    );
    CREATE TABLE IF NOT EXISTS pm_tasks (
      id INTEGER PRIMARY KEY,
      project_id INTEGER NOT NULL REFERENCES pm_projects(id) ON DELETE CASCADE,
      title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 500),
      completed INTEGER NOT NULL DEFAULT 0 CHECK(completed IN (0,1)),
      due_date TEXT
    );
    CREATE INDEX IF NOT EXISTS pm_tasks_project ON pm_tasks(project_id);
    """)
