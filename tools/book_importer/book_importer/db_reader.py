"""Read-only SQLite duplicate checker.

SECURITY INVARIANT:
- Opens SQLite strictly in URI read-only mode (`mode=ro`).
- Python NEVER executes INSERT, UPDATE, or DELETE against Book_Store's catalog database.
"""

from __future__ import annotations

import re
import sqlite3
import unicodedata
from pathlib import Path


def slugify_vi(text: str) -> str:
    """Create a normalized ASCII slug compatible with Laravel Str::slug(..., '-', 'vi')."""
    nfkd = unicodedata.normalize("NFKD", text or "")
    no_marks = "".join(ch for ch in nfkd if not unicodedata.combining(ch))
    no_marks = no_marks.replace("đ", "d").replace("Đ", "d").lower()
    return re.sub(r"[^a-z0-9]+", "-", no_marks).strip("-")


class ReadOnlyCatalogIndex:
    """In-memory snapshot of existing Book_Store catalog identifiers loaded via read-only SQLite."""

    def __init__(self, db_path: Path) -> None:
        self.db_path = db_path
        self.volume_ids: set[str] = set()
        self.isbns: set[str] = set()
        self.slugs: set[str] = set()
        self.titles_lower: set[str] = set()
        self._load()

    def _load(self) -> None:
        if not self.db_path.exists():
            return

        uri = f"file:{self.db_path.resolve().as_posix()}?mode=ro"
        conn = sqlite3.connect(uri, uri=True)
        try:
            cur = conn.cursor()
            tables = {row[0] for row in cur.execute("SELECT name FROM sqlite_master WHERE type='table'")}

            if "books" in tables:
                cols = {row[1] for row in cur.execute("PRAGMA table_info(books)")}
                if "source_identifier" in cols and "source_provider" in cols:
                    for title, slug, prov, sid in cur.execute(
                        "SELECT title, slug, source_provider, source_identifier FROM books"
                    ):
                        if title:
                            self.titles_lower.add(str(title).strip().lower())
                        if slug:
                            self.slugs.add(str(slug).strip().lower())
                        if prov == "google_books" and sid:
                            self.volume_ids.add(str(sid).strip())
                else:
                    for title, slug in cur.execute("SELECT title, slug FROM books"):
                        if title:
                            self.titles_lower.add(str(title).strip().lower())
                        if slug:
                            self.slugs.add(str(slug).strip().lower())

            if "book_editions" in tables:
                cols = {row[1] for row in cur.execute("PRAGMA table_info(book_editions)")}
                if "isbn_10" in cols:
                    for i13, i10 in cur.execute("SELECT isbn, isbn_10 FROM book_editions"):
                        if i13:
                            self.isbns.add(re.sub(r"[^0-9Xx]", "", str(i13)).upper())
                        if i10:
                            self.isbns.add(re.sub(r"[^0-9Xx]", "", str(i10)).upper())
                else:
                    for (i13,) in cur.execute("SELECT isbn FROM book_editions"):
                        if i13:
                            self.isbns.add(re.sub(r"[^0-9Xx]", "", str(i13)).upper())
        finally:
            conn.close()

    def find_duplicate_reason(
        self,
        title: str | None = None,
        isbn: str | None = None,
        isbn_10: str | None = None,
        google_volume_id: str | None = None,
    ) -> str | None:
        """Return Vietnamese duplicate reason if book already exists in SQLite, else None."""
        if google_volume_id and google_volume_id.strip() in self.volume_ids:
            return f"Trùng Google Volume ID ({google_volume_id.strip()})"

        for raw_isbn in (isbn, isbn_10):
            if raw_isbn:
                cleaned = re.sub(r"[^0-9Xx]", "", raw_isbn).upper()
                if cleaned and cleaned in self.isbns:
                    return f"Trùng mã ISBN ({cleaned})"

        if title:
            clean_title = title.strip()
            if clean_title.lower() in self.titles_lower:
                return "Trùng tiêu đề tác phẩm hiện có trong CSDL"
            slug = slugify_vi(clean_title)
            if slug and slug in self.slugs:
                return f"Trùng slug tác phẩm ({slug})"

        return None
