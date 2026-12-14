"""Run with the Open Notebook Python environment and an exported build path."""

import json
import sys
import unittest
from pathlib import Path
from unittest.mock import AsyncMock, patch

from langchain_core.messages import AIMessage
from surrealdb import Surreal


class MindMapTests(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        self.text = (
            "File: درس.pdf\nPage 2:\nقاعده اصلی است.\n\n"
            "Page 7 (partial text):\nاستثنا دارد.\n\n---\n\n"
            "File: audio.mp3\n[00:02:18.000–00:02:33.000] (fa) اصلاح شد."
        )
        self.example = {
            "title": "درس",
            "branches": [
                {"label": "قاعده", "segment": 1, "quote": "قاعده اصلی است.", "children": [
                    {"label": "استثنا", "segment": 2, "quote": "استثنا دارد."}
                ]},
                {"label": "اصلاح", "segment": 3, "quote": "اصلاح شد."}
            ],
        }

    def test_exact_locations_and_order(self):
        output = outline(json.dumps(self.example), segments(self.text))
        self.assertIn("- قاعده 〔1〕\n  - استثنا 〔2〕\n- اصلاح 〔3〕", output)
        self.assertIn("درس.pdf · Page 7 (partial text) · استثنا دارد.", output)
        self.assertIn("audio.mp3 · 00:02:18.000–00:02:33.000 · اصلاح شد.", output)

    def test_number_must_come_from_the_cited_quote(self):
        source = segments("Cost 2\n\nCost 4")
        entry = {"label": "Cost 4", "segment": 1, "quote": "Cost 2"}
        with self.assertRaises(IncompleteGenerationError):
            outline(json.dumps({"title": "Prices", "branches": [entry]}), source)

    def test_reflection_format_and_repeated_questions(self):
        question = dict(question="Why?", hint="Compare", quote="قاعده", segment=1)
        data = {"title": "Topic", "questions": [question]}
        result = render("Reflections", json.dumps(data), segments(self.text))
        self.assertIn("## 〔1〕 Why?\n\n> Compare\n\n〔1〕 درس.pdf · Page 2 · قاعده", result)
        data["questions"].append(question)
        with self.assertRaises(IncompleteGenerationError):
            render("Reflections", json.dumps(data), segments(self.text))

    def test_persian_quote_retains_extracted_spelling(self):
        extracted = "يك الگوي جديد ديده مي شود."
        entry = {"label": "الگو", "segment": 1, "quote": "یک الگوی جدید دیده می‌شود."}
        result = outline(json.dumps({"title": "الگوها", "branches": [entry]}), segments(extracted))
        self.assertIn(extracted, result)
        entry["quote"] = "یک الگوی قدیم دیده می‌شود."
        with self.assertRaises(IncompleteGenerationError):
            outline(json.dumps({"title": "الگوها", "branches": [entry]}), segments(extracted))

    def test_table_rows_cannot_share_a_quote(self):
        source = segments("Page 2:\nعادی | ۲ ساعت\nویژه | ۴ ساعت")
        self.assertEqual([row.text for row in source], ["عادی | ۲ ساعت", "ویژه | ۴ ساعت"])
        self.assertEqual(source[1].location, "Page 2")

    def test_references_must_use_selected_locations(self):
        check_locations(self.text, "صفحهٔ ۲، ص. ۷، الصفحة ٢ [00:02:18.000–00:02:33.000]")
        for invalid in ("Page 3", "صفحهٔ ۴", "الصفحة ٥", "00:02:10.000–00:02:33.000"):
            with self.subTest(invalid=invalid), self.assertRaises(IncompleteGenerationError):
                check_locations(self.text, invalid)

    def test_malformed_or_unverifiable_results(self):
        for changes in ({"segment": 0}, {"segment": 2}, {"segment": 4}, {"quote": "invented"}, {"quote": " "}, {"children": [self.example["branches"][0]]}):
            point = {**self.example["branches"][0], **changes}
            with self.subTest(changes=changes), self.assertRaises(IncompleteGenerationError):
                outline(json.dumps({"title": "درس", "branches": [point]}), segments(self.text))

    async def test_invalid_map_never_saved_as_an_insight(self):
        source = Source(title="lesson", full_text=self.text)
        profile = Transformation(id=MIND_MAP_ID, name="Mind Map", title="Mind Map", description="", prompt="Group ideas", apply_default=False)
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content="invalid")
        with (
            patch("open_notebook.graphs.transformation.provision_langchain_model", return_value=model),
            patch.object(Source, "add_insight", new_callable=AsyncMock) as save,
        ):
            state = {"source": source, "transformation": profile, "default_instructions": ""}
            with self.assertRaises(IncompleteGenerationError):
                await run_transformation(state, {})
            save.assert_not_awaited()
            model.ainvoke.return_value = AIMessage(content=json.dumps(self.example))
            result = await run_transformation(state, {})
            save.assert_awaited_once_with("Mind Map", result["output"])

    def test_card_and_guide_formats(self):
        item = dict(question="کدام مورد؟", explanation="اصلاح شد.", segment=3, quote="اصلاح شد.")
        cards = {"title": "درس", "cards": [dict(item, answer="پاسخ")]}
        guide = {"title": "درس", "goal": "هدف", "sections": [dict(item, concept="مفهوم")]}
        evidence = "> audio.mp3 · 00:02:18.000–00:02:33.000 · اصلاح شد."
        self.assertEqual(render(CARDS, json.dumps(cards), segments(self.text)),
                         "# درس\n\n## 〔1〕 کدام مورد؟\n\n**پاسخ**\n\nاصلاح شد.\n\n" + evidence)
        self.assertEqual(render(GUIDE, json.dumps(guide), segments(self.text)),
                         "# درس\n\n> هدف\n\n## 〔1〕 مفهوم\n\nاصلاح شد.\n\n" + evidence + "\n\n**کدام مورد؟**")

    def test_unverified_card_data(self):
        card = dict(question="چند؟", answer="۲", explanation="دو", segment=1, quote="مقدار 2")
        source = segments("مقدار 2")
        self.assertIn("**۲**", render(CARDS, json.dumps(dict(title="درس", cards=[card])), source))
        invalid = [[], [card, card], [dict(card, segment=True)], [dict(card, answer="۱۵")],
                   [dict(card, quote="مقدار ۲")], [dict(card, segment=2)], [dict(card, question=" ")]]
        for cards in invalid:
            with self.subTest(cards=cards), self.assertRaises(IncompleteGenerationError):
                render(CARDS, json.dumps(dict(title="درس", cards=cards)), source)

    async def test_unverified_guide_never_saved(self):
        profile = Transformation(id=GUIDE, name="Study Guide", title="Study Guide", description="", prompt="Guide", apply_default=False)
        item = dict(concept="استثنا", question="چرا؟", explanation="استثنا دارد.", segment=1, quote="استثنا دارد.")
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps(dict(title="درس", goal="هدف", sections=[item])))
        with (
            patch("open_notebook.graphs.transformation.provision_langchain_model", return_value=model),
            patch.object(Source, "add_insight", new_callable=AsyncMock) as save,
        ):
            state = {"source": Source(title="lesson", full_text=self.text), "transformation": profile, "default_instructions": ""}
            with self.assertRaises(IncompleteGenerationError):
                await run_transformation(state, {})
            save.assert_not_awaited()

    def test_study_upgrade_preserves_edits(self):
        with Surreal("mem://") as db:
            db.use("test", "study")
            for version in ("5", "30", "33", "33"):
                db.query(AsyncMigration.from_file(f"open_notebook/database/migrations/{version}.surrealql").sql)
            for kind in (CARDS, GUIDE):
                self.assertFalse(db.query(f"SELECT * FROM {kind}")[0]["apply_default"])
            db.query(f'UPDATE {GUIDE} SET description = "Edited"')
            db.query(AsyncMigration.from_file("open_notebook/database/migrations/33_down.surrealql").sql)
            self.assertFalse(db.query(f"SELECT * FROM {CARDS}"))
            self.assertEqual(db.query(f"SELECT * FROM {GUIDE}")[0]["description"], "Edited")

    def test_catalog_upgrade(self):
        with Surreal("mem://") as db:
            db.use("test", "maps")
            for version in ("5", "30", "31", "32", "32"):
                migration = AsyncMigration.from_file(f"open_notebook/database/migrations/{version}.surrealql")
                db.query(migration.sql)
            self.assertEqual(len(db.query("SELECT * FROM transformation")), 7)
            self.assertFalse(db.query(f"SELECT * FROM {MIND_MAP_ID}")[0]["apply_default"])
            db.query(AsyncMigration.from_file("open_notebook/database/migrations/32_down.surrealql").sql)
            self.assertEqual(len(db.query("SELECT * FROM transformation")), 6)


if __name__ == "__main__":
    import os

    os.chdir(Path(sys.argv.pop(1)).resolve())
    sys.path.insert(0, os.getcwd())
    from open_notebook.database.async_migrate import AsyncMigration
    from open_notebook.domain.notebook import Source
    from open_notebook.domain.transformation import Transformation
    from open_notebook.exceptions import IncompleteGenerationError
    from open_notebook.graphs.moodle_evidence import check_locations, segments
    from open_notebook.graphs.moodle_mind_map import MIND_MAP_ID, outline
    from open_notebook.graphs.moodle_study import CARDS, GUIDE, render
    from open_notebook.graphs.transformation import run_transformation

    unittest.main()
