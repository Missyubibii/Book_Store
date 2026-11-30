"""Unit tests for the Book_Store Python-first bulk book importer."""

from __future__ import annotations

import io
import sqlite3
import tempfile
import unittest
from pathlib import Path

from PIL import Image, ImageDraw

from book_importer.db_reader import ReadOnlyCatalogIndex
from book_importer.google_books import normalize_volume, score_match
from book_importer.hashing import (
    find_duplicate_match,
    inspect_image_bytes,
    is_safe_public_url,
)
from book_importer.image_search import assess_relevance, build_queries
from book_importer.laravel_bridge import CheckpointStore
from book_importer.models import CandidateBook, ImportManifest, VerifiedMetadata


def _make_distinct_image_bytes(pattern: int, size: tuple[int, int] = (320, 480), fmt: str = "PNG") -> bytes:
    """Generate structurally distinct geometric images for perceptual hash testing."""
    w, h = size
    img = Image.new("RGB", (w, h), (242, 244, 248))
    draw = ImageDraw.Draw(img)

    if pattern == 0:
        draw.rectangle([0, 0, w // 2, h], fill=(18, 52, 86))
        draw.ellipse([w // 3, h // 4, w - 20, h - 80], fill=(220, 90, 45))
    elif pattern == 1:
        draw.rectangle([0, 0, w, h // 2], fill=(20, 110, 80))
        for y in range(h // 2, h, 24):
            draw.rectangle([20, y, w - 20, y + 10], fill=(40, 40, 50))
    elif pattern == 2:
        draw.polygon([(0, 0), (w, 0), (0, h)], fill=(120, 30, 60))
        draw.rectangle([w // 2, h // 2, w - 10, h - 10], fill=(240, 190, 40))
    elif pattern == 3:
        for i in range(0, w, 40):
            draw.rectangle([i, 0, i + 20, h], fill=(30, 70, 140))
        draw.ellipse([60, 120, w - 60, h - 120], fill=(250, 250, 250))
    elif pattern == 4:
        draw.rectangle([0, 0, w, h], fill=(25, 25, 35))
        draw.polygon([(w // 2, 30), (w - 30, h - 40), (30, h - 40)], fill=(235, 210, 120))
    else:
        draw.rectangle([0, 0, w, h // 3], fill=(90, 40, 130))
        draw.rectangle([0, h // 3, w // 2, h], fill=(40, 150, 160))

    buf = io.BytesIO()
    img.save(buf, format=fmt)
    return buf.getvalue()


class BookImporterTestSuite(unittest.TestCase):
    def test_ssrf_guard_blocks_localhost_and_private_ips(self) -> None:
        self.assertFalse(is_safe_public_url("http://127.0.0.1/secret.jpg")[0])
        self.assertFalse(is_safe_public_url("http://localhost:8000/a.png")[0])
        self.assertFalse(is_safe_public_url("http://192.168.1.5/img.jpg")[0])
        self.assertFalse(is_safe_public_url("file:///etc/passwd")[0])
        self.assertTrue(is_safe_public_url("https://books.google.com/books/content?id=abc")[0])

    def test_five_distinct_images_accepted_and_duplicates_rejected(self) -> None:
        accepted: list[dict] = []

        # 1. Accept 5 structurally distinct images
        for i in range(5):
            raw = _make_distinct_image_bytes(i, size=(300, 440), fmt="PNG")
            info = inspect_image_bytes(raw, role="cover" if i == 0 else "gallery")
            self.assertTrue(info["ok"], f"Pattern {i} failed: {info['reason']}")
            dup_reason = find_duplicate_match(info, accepted)
            self.assertIsNone(dup_reason, f"Pattern {i} falsely marked duplicate: {dup_reason}")
            accepted.append(info)

        self.assertEqual(len(accepted), 5)

        # 2. Exact SHA-256 duplicate rejected
        raw0 = _make_distinct_image_bytes(0, size=(300, 440), fmt="PNG")
        info0 = inspect_image_bytes(raw0, role="gallery")
        self.assertTrue(info0["ok"])
        self.assertIn("SHA-256", find_duplicate_match(info0, accepted) or "")

        # 3. Resized JPEG re-encode of pattern 0 rejected by perceptual hash (dHash / aHash / crop-dHash)
        with Image.open(io.BytesIO(raw0)) as im0:
            buf_resized = io.BytesIO()
            im0.resize((210, 308), Image.Resampling.LANCZOS).save(buf_resized, format="JPEG", quality=82)
            resized_jpg = buf_resized.getvalue()
        info_resized = inspect_image_bytes(resized_jpg, role="gallery")
        self.assertTrue(info_resized["ok"])
        self.assertNotEqual(info_resized["sha256"], accepted[0]["sha256"])
        self.assertIsNotNone(find_duplicate_match(info_resized, accepted))

        # 4. Tiny placeholder image rejected
        buf_tiny = io.BytesIO()
        Image.new("RGB", (80, 100), (10, 20, 30)).save(buf_tiny, format="PNG")
        tiny_info = inspect_image_bytes(buf_tiny.getvalue(), role="cover")
        self.assertFalse(tiny_info["ok"])

    def test_read_only_sqlite_duplicate_detection_never_writes(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            db_path = Path(tmp) / "test_books.sqlite"
            conn = sqlite3.connect(db_path)
            conn.executescript(
                """
                CREATE TABLE books (
                    id INTEGER PRIMARY KEY,
                    title TEXT,
                    slug TEXT,
                    source_provider TEXT,
                    source_identifier TEXT
                );
                CREATE TABLE book_editions (
                    id INTEGER PRIMARY KEY,
                    book_id INTEGER,
                    isbn TEXT,
                    isbn_10 TEXT
                );
                INSERT INTO books (title, slug, source_provider, source_identifier)
                VALUES ('Clean Code', 'clean-code', 'google_books', 'VOL_CLEAN_123');
                INSERT INTO book_editions (book_id, isbn, isbn_10)
                VALUES (1, '9780132350884', '0132350882');
                """
            )
            conn.commit()
            conn.close()

            index = ReadOnlyCatalogIndex(db_path)
            self.assertIsNotNone(index.find_duplicate_reason(google_volume_id="VOL_CLEAN_123"))
            self.assertIsNotNone(index.find_duplicate_reason(isbn="978-0-13-235088-4"))
            self.assertIsNotNone(index.find_duplicate_reason(isbn_10="0132350882"))
            self.assertIsNotNone(index.find_duplicate_reason(title="Clean Code"))
            self.assertIsNone(index.find_duplicate_reason(title="The Hobbit", isbn="9780547928227"))

    def test_google_books_scoring_and_normalization(self) -> None:
        cand = CandidateBook(
            candidate_id="py_test1",
            title="The Hobbit",
            authors=["J.R.R. Tolkien"],
            isbn="9780547928227",
            language="en",
        )
        raw_item = {
            "id": "GB_HOBBIT",
            "volumeInfo": {
                "title": "The Hobbit",
                "subtitle": "Or There and Back Again",
                "authors": ["J.R.R. Tolkien"],
                "publisher": "Mariner Books",
                "publishedDate": "2012-09-18",
                "language": "en",
                "pageCount": 300,
                "categories": ["Fiction"],
                "description": "<p>Bilbo Baggins embarks on an unexpected journey.</p>",
                "industryIdentifiers": [
                    {"type": "ISBN_13", "identifier": "9780547928227"},
                    {"type": "ISBN_10", "identifier": "054792822X"},
                ],
                "imageLinks": {
                    "thumbnail": "http://books.google.com/books/content?id=GB_HOBBIT&printsec=frontcover&img=1&zoom=1"
                },
            },
            "saleInfo": {
                "retailPrice": {"amount": 215000, "currencyCode": "VND"},
            },
        }
        score = score_match(cand, raw_item)
        self.assertGreaterEqual(score, 0.9)

        meta = normalize_volume(raw_item, score, "isbn")
        assert meta is not None
        self.assertEqual(meta.google_volume_id, "GB_HOBBIT")
        self.assertEqual(meta.publication_year, 2012)
        self.assertEqual(meta.isbn, "9780547928227")
        self.assertEqual(meta.reference_price_currency, "VND")
        self.assertNotIn("<p>", meta.description or "")
        self.assertEqual(meta.missing_fields, [])

    def test_edition_relevance_and_query_builder(self) -> None:
        meta = VerifiedMetadata(
            google_volume_id="GB_1",
            title="The Hobbit",
            authors=["J.R.R. Tolkien"],
            publisher="Mariner Books",
            isbn="9780547928227",
            language="en",
        )
        queries = build_queries(meta, depth="standard")
        self.assertGreaterEqual(len(queries), 4)
        self.assertTrue(assess_relevance("The Hobbit J.R.R. Tolkien back cover", "https://example.org/hobbit.jpg", meta, "wikimedia_commons")[0])
        self.assertFalse(assess_relevance("Cooking Recipes for Beginners", "https://example.org/cook.jpg", meta, "wikimedia_commons")[0])
        self.assertFalse(assess_relevance("The Hobbit study guide summary", "https://example.org/sg.jpg", meta, "wikimedia_commons")[0])

    def test_checkpoint_store_and_manifest_serialization(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            cp_path = Path(tmp) / "checkpoint.json"
            store = CheckpointStore(cp_path)
            payload = {"batch_id": "pybulk_test", "target_count": 2, "candidates": []}
            store.save(payload)
            loaded = store.load()
            self.assertEqual(loaded, payload)

            manifest = ImportManifest(
                batch_id="pybulk_test",
                created_at="2026-11-27T00:00:00Z",
                target_count=1,
                language="en",
            )
            self.assertIn("pybulk_test", manifest.model_dump_json())


if __name__ == "__main__":
    unittest.main()
