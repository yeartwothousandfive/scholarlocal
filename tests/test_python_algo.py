"""Automated unit & integration tests for ScholarLocal Python algorithms."""

import importlib.util
import os
import subprocess
import sys
import unittest

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def _load_module(name: str, rel_path: str):
    path = os.path.join(REPO_ROOT, rel_path)
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Unable to load module {rel_path}")
    mod = importlib.util.module_from_spec(spec)
    sys.modules[name] = mod
    spec.loader.exec_module(mod)
    return mod


tfidf_mod = _load_module("scholarlocal_tfidf", os.path.join("algo", "TF-IDF.py"))
ocr_mod = _load_module("scholarlocal_pdf_ocr", os.path.join("algo", "pdf_ocr_extract.py"))


class TestTfIdfPython(unittest.TestCase):
    def setUp(self):
        self.studies = [
            tfidf_mod.Study(
                id="1",
                title="Barangay Health Awareness Web System",
                abstract="A web platform that shares health advisories for residents.",
                authors="Dela Cruz, Juan",
                program="DIT",
                keywords=["health", "web", "barangay"],
            ),
            tfidf_mod.Study(
                id="2",
                title="Inventory Management for a Small Store",
                abstract="Tracks stock, sales, and suppliers using a relational database.",
                authors="Santos, Maria",
                program="DIT",
                keywords=["inventory", "sales"],
                extracted_text="This chapter cites the prior barangay health work by Dela Cruz, Juan.",
            ),
            tfidf_mod.Study(
                id="3",
                title="Mobile Health Monitoring App",
                abstract="An Android app that records daily health metrics of patients.",
                authors="Reyes, Angela",
                program="DIT",
                keywords=["health", "mobile", "android"],
            ),
        ]

    def test_tokenize_and_normalize(self):
        self.assertEqual(tfidf_mod.normalize_token("studies"), "study")
        self.assertEqual(tfidf_mod.normalize_token("monitoring"), "monitor")
        self.assertEqual(tfidf_mod.normalize_token("process"), "process")

        tokens = tfidf_mod.tokenize("The Café Health Monitoring", include_bigrams=True)
        self.assertIn("cafe", tokens)
        self.assertIn("health", tokens)
        self.assertIn("cafe_health", tokens)
        self.assertNotIn("the", tokens)

    def test_rank_studies_and_edge_cases(self):
        ranked = tfidf_mod.rank_studies(self.studies, "Dela Cruz")
        self.assertEqual(len(ranked), 2)
        self.assertEqual(ranked[0][0], "1")
        self.assertGreater(ranked[0][1], ranked[1][1])

        self.assertEqual(tfidf_mod.rank_studies(self.studies, "   "), [])
        self.assertEqual(tfidf_mod.rank_studies([], "health"), [])

    def test_related_study_index(self):
        related = tfidf_mod.build_related_study_index(self.studies, limit=2)
        self.assertIn("1", related)
        ids = [sid for sid, _ in related["1"]]
        self.assertNotIn("1", ids)
        self.assertLessEqual(len(ids), 2)

    def test_cli_non_interactive_query(self):
        script = os.path.join(REPO_ROOT, "algo", "TF-IDF.py")
        proc = subprocess.run(
            [sys.executable, script, "--query", "Dela Cruz"],
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        self.assertEqual(proc.returncode, 0, msg=proc.stderr)
        self.assertIn("Barangay Health Awareness Web System", proc.stdout)


class TestPdfMetadataParser(unittest.TestCase):
    def test_split_authors_preserves_surname_first_pairs(self):
        raw = "Baldomero, Kier Justine D., Carlos, Sebastian Paul S., Infante, Psalms D."
        authors = ocr_mod.split_authors_string(raw)
        self.assertEqual(
            authors,
            [
                "Baldomero, Kier Justine D.",
                "Carlos, Sebastian Paul S.",
                "Infante, Psalms D.",
            ],
        )

    def test_rejects_toc_and_data_dictionary_noise(self):
        toc_block = (
            "TABLE OF CONTENTS\n"
            "Chapter 1 Introduction .................... 1\n"
            "Chapter 2 Review of Related Literature .... 12\n"
            "Chapter 3 Methodology ..................... 25\n"
        )
        self.assertTrue(ocr_mod._is_frontmatter_or_toc_noise(toc_block))

        schema_block = (
            "Field Data Type Key Description\n"
            "study_id INT PRIMARY KEY NOT NULL\n"
            "title VARCHAR(255) NOT NULL\n"
            "uploaded_by INT FOREIGN KEY\n"
        )
        self.assertTrue(ocr_mod._is_data_dictionary_or_table_noise(schema_block))

    def test_parse_academic_metadata_extracts_clean_fields(self):
        sample_text = (
            "POLYTECHNIC UNIVERSITY OF THE PHILIPPINES\n"
            "INSTITUTE OF TECHNOLOGY\n\n"
            "ScholarLocal: Intelligent Campus Research Repository\n\n"
            "Presented by:\n"
            "JUAN M. DELA CRUZ\n"
            "MARIA L. SANTOS\n\n"
            "Diploma in Information Technology (DIT)\n"
            "2026\n\n"
            "TABLE OF CONTENTS\n"
            "Chapter 1 Introduction ............ 1\n"
            "Chapter 2 Methodology ............. 10\n\n"
            "ABSTRACT\n"
            "This study develops a centralized web-based research repository for approved undergraduate "
            "capstone projects at the PUP Institute of Technology. The system combines full-document "
            "TF-IDF vectorization, cosine similarity ranking, and role-based access control to improve "
            "academic discoverability and protect institutional manuscripts.\n\n"
            "Keywords: TF-IDF, Cosine Similarity, Research Repository, RBAC\n"
        )
        meta = ocr_mod.parse_academic_metadata(sample_text)
        self.assertEqual(meta["program"], "DIT")
        self.assertEqual(meta["year"], 2026)
        self.assertIn("ScholarLocal", meta["title"])
        self.assertGreaterEqual(len(meta["authors_list"]), 2)
        self.assertEqual(meta["abstract_source"], "abstract")
        self.assertIn("centralized web-based research repository", meta["abstract"])
        self.assertIn("TF-IDF", meta["keywords"])

    def test_process_pdf_missing_file(self):
        res = ocr_mod.process_pdf(os.path.join(REPO_ROOT, "uploads", "studies", "nonexistent.pdf"))
        self.assertFalse(res.get("ok", True))


if __name__ == "__main__":
    unittest.main()
