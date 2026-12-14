"""Run with the Open Notebook Python environment and an exported build path."""

import sys
import unittest
from pathlib import Path

from surrealdb import Surreal


class PromptUpgradeTest(unittest.TestCase):
    def setUp(self):
        self.db = Surreal("mem://")
        self.addCleanup(self.db.close)
        self.db.use("test", "prompts")
        self.migrate("5")
        self.migrate("30")

    def migrate(self, version):
        # AsyncMigration.from_file trims individual lines before joining them.
        path = migrations / f"{version}.surrealql"
        lines = path.read_text(encoding="utf-8").splitlines()
        sql = " ".join(line.strip() for line in lines if line.strip() and not line.strip().startswith("--"))
        for result in self.db.query_raw(sql)["result"]:
            self.assertEqual(result["status"], "OK", result)

    def profiles(self):
        rows = self.db.query("SELECT name, prompt, apply_default, title, quiz_profile FROM transformation")
        return {row["name"]: row for row in rows}

    def test_existing_course_and_rollback(self):
        original = self.profiles()
        self.assertEqual(len(original), 6)
        self.migrate("31")
        upgraded = self.profiles()
        for name, row in upgraded.items():
            self.assertIn("Write for a student", row["prompt"])
            self.assertEqual(row, {**original[name], "prompt": row["prompt"]})
        self.migrate("31")
        self.assertEqual(upgraded, self.profiles())
        self.migrate("31_down")
        self.assertEqual(original, self.profiles())

    def test_preserve_admin_edits_and_quiz(self):
        self.db.query("UPDATE transformation SET prompt = 'Custom' WHERE name = 'Dense Summary'")
        self.db.query("UPDATE transformation SET quiz_profile = { count: 5 } WHERE name = 'Key Insights'")
        before = self.profiles()
        self.migrate("31")
        after = self.profiles()
        for name in ("Dense Summary", "Key Insights"):
            self.assertEqual(before[name], after[name])
        self.db.query("UPDATE transformation SET prompt = 'New edit' WHERE name = 'Reflections'")
        self.migrate("31_down")
        self.assertEqual(self.profiles()["Reflections"]["prompt"], "New edit")


if __name__ == "__main__":
    migrations = Path(sys.argv.pop(1)) / "open_notebook/database/migrations"
    unittest.main()
