"""Authoritative Google Books API metadata researcher using httpx + tenacity."""

from __future__ import annotations

import os
import re
from datetime import datetime, timezone
from difflib import SequenceMatcher
from typing import Any, Callable

import httpx
from tenacity import retry, retry_if_exception_type, stop_after_attempt, wait_exponential

from .models import CandidateBook, VerifiedMetadata

GOOGLE_BOOKS_ENDPOINT = "https://www.googleapis.com/books/v1/volumes"
HTTP_TIMEOUT = httpx.Timeout(connect=10.0, read=20.0, write=10.0, pool=10.0)


class RetryableGoogleBooksError(Exception):
    pass


def _extract_isbn(identifiers: list[dict[str, Any]], kind: str) -> str | None:
    for entry in identifiers:
        if not isinstance(entry, dict):
            continue
        if str(entry.get("type", "")).upper() == kind:
            val = re.sub(r"[^0-9Xx]", "", str(entry.get("identifier", ""))).upper()
            if (kind == "ISBN_13" and len(val) == 13) or (kind == "ISBN_10" and len(val) == 10):
                return val
    return None


def _extract_year(published_date: str | None) -> int | None:
    if not published_date:
        return None
    m = re.search(r"(1[5-9]\d{2}|20\d{2})", published_date)
    return int(m.group(1)) if m else None


def normalize_volume(raw: dict[str, Any], confidence: float, matched_by: str) -> VerifiedMetadata | None:
    info = raw.get("volumeInfo")
    if not isinstance(info, dict):
        return None
    title = str(info.get("title") or "").strip()
    vol_id = str(raw.get("id") or "").strip()
    if not title or not vol_id:
        return None

    identifiers = info.get("industryIdentifiers") or []
    isbn13 = _extract_isbn(identifiers, "ISBN_13")
    isbn10 = _extract_isbn(identifiers, "ISBN_10")
    pub_date = str(info.get("publishedDate") or "").strip() or None

    image_links: list[str] = []
    raw_links = info.get("imageLinks") or {}
    if isinstance(raw_links, dict):
        for key in ("extraLarge", "large", "medium", "small", "thumbnail", "smallThumbnail"):
            u = str(raw_links.get(key) or "").strip()
            if u:
                https_u = u.replace("http://", "https://")
                if https_u not in image_links:
                    image_links.append(https_u)

    sale = raw.get("saleInfo") or {}
    price_obj = sale.get("retailPrice") or sale.get("listPrice") or {}
    ref_amount = float(price_obj["amount"]) if isinstance(price_obj.get("amount"), (int, float)) else None
    ref_currency = str(price_obj.get("currencyCode") or "").upper() or None

    desc = re.sub(r"<[^>]+>", "", str(info.get("description") or "")).strip() or None
    authors = [str(a).strip() for a in (info.get("authors") or []) if str(a).strip()]
    publisher = str(info.get("publisher") or "").strip() or None
    pub_year = _extract_year(pub_date)

    missing: list[str] = []
    if not authors:
        missing.append("tác giả")
    if not publisher:
        missing.append("nhà xuất bản")
    if pub_year is None:
        missing.append("năm xuất bản")
    if not isbn13 and not isbn10:
        missing.append("ISBN")
    if not desc:
        missing.append("mô tả")
    if not image_links:
        missing.append("ảnh bìa Google Books")

    return VerifiedMetadata(
        google_volume_id=vol_id,
        title=title,
        subtitle=str(info.get("subtitle") or "").strip() or None,
        authors=authors,
        publisher=publisher,
        publication_year=pub_year,
        publication_date=pub_date,
        language=str(info.get("language") or "vi").strip().lower() or "vi",
        isbn=isbn13,
        isbn_10=isbn10,
        page_count=int(info["pageCount"]) if isinstance(info.get("pageCount"), int) and info["pageCount"] > 0 else None,
        categories=[str(c).strip() for c in (info.get("categories") or []) if str(c).strip()],
        description=desc,
        google_image_links=image_links,
        reference_price_amount=ref_amount,
        reference_price_currency=ref_currency,
        match_confidence=round(confidence, 3),
        matched_by=matched_by,
        missing_fields=missing,
        retrieved_at=datetime.now(timezone.utc).isoformat(),
    )


def score_match(candidate: CandidateBook, raw_volume: dict[str, Any]) -> float:
    info = raw_volume.get("volumeInfo") or {}
    identifiers = info.get("industryIdentifiers") or []
    vol_i13 = _extract_isbn(identifiers, "ISBN_13") or ""
    vol_i10 = _extract_isbn(identifiers, "ISBN_10") or ""

    if candidate.isbn:
        c_isbn = re.sub(r"[^0-9Xx]", "", candidate.isbn).upper()
        if c_isbn and c_isbn in (vol_i13, vol_i10):
            return 1.0

    vol_title = str(info.get("title") or "").strip().lower()
    cand_title = candidate.title.strip().lower()
    if not vol_title or not cand_title:
        return 0.0

    title_ratio = SequenceMatcher(None, cand_title, vol_title).ratio()
    vol_authors = [str(a).strip().lower() for a in (info.get("authors") or []) if str(a).strip()]
    cand_authors = [a.strip().lower() for a in candidate.authors if a.strip()]

    author_ratio = 0.5
    if cand_authors and vol_authors:
        author_ratio = max(SequenceMatcher(None, ca, va).ratio() for ca in cand_authors for va in vol_authors)

    return round(title_ratio * 0.72 + author_ratio * 0.28, 3)


@retry(
    retry=retry_if_exception_type((RetryableGoogleBooksError, httpx.TimeoutException, httpx.TransportError)),
    stop=stop_after_attempt(3),
    wait=wait_exponential(multiplier=1.5, min=1.5, max=12.0),
    reraise=True,
)
async def _fetch_json(client: httpx.AsyncClient, url: str, params: dict[str, Any]) -> dict[str, Any]:
    resp = await client.get(url, params=params, timeout=HTTP_TIMEOUT)
    if resp.status_code == 429 or 500 <= resp.status_code <= 504:
        raise RetryableGoogleBooksError(f"Google Books HTTP {resp.status_code}")
    resp.raise_for_status()
    return resp.json()


async def verify_candidate_metadata(
    client: httpx.AsyncClient,
    candidate: CandidateBook,
    log: Callable[[str], None] | None = None,
) -> tuple[VerifiedMetadata | None, str | None]:
    """Query Google Books API using multiple strategies and return the authoritative Volume."""
    api_key = os.environ.get("GOOGLE_BOOKS_API_KEY", "").strip()
    base_params: dict[str, Any] = {"printType": "books", "maxResults": 8}
    if api_key:
        base_params["key"] = api_key

    attempts: list[tuple[str, str, str | None]] = []
    if candidate.isbn:
        clean_isbn = re.sub(r"[^0-9Xx]", "", candidate.isbn)
        attempts.append(("isbn", f"isbn:{clean_isbn}", None))
    if candidate.title and candidate.authors:
        attempts.append(("exact_title_author", f'intitle:"{candidate.title}" inauthor:"{candidate.authors[0]}"', candidate.language))
        attempts.append(("normalized_title_author", f"{candidate.title} {candidate.authors[0]}", candidate.language))
    elif candidate.title:
        attempts.append(("exact_title", f'intitle:"{candidate.title}"', candidate.language))

    best_raw: dict[str, Any] | None = None
    best_score = 0.0
    best_strategy = "title"
    last_error: str | None = None

    for strategy, q, lang in attempts:
        params = dict(base_params)
        params["q"] = q
        if lang in ("vi", "en"):
            params["langRestrict"] = lang

        if log:
            log(f'[GOOGLE BOOKS] Truy vấn ({strategy}): "{q}"')

        try:
            payload = await _fetch_json(client, GOOGLE_BOOKS_ENDPOINT, params)
        except Exception as exc:
            last_error = f"Lỗi truy vấn Google Books ({exc})"
            continue

        for item in payload.get("items") or []:
            if not isinstance(item, dict):
                continue
            sc = score_match(candidate, item)
            if sc > best_score:
                best_score = sc
                best_raw = item
                best_strategy = strategy

        if best_score >= 0.85:
            break

    if best_raw is None or best_score < 0.55:
        return None, last_error or f'Không tìm thấy Volume Google Books khớp đủ tin cậy cho "{candidate.title}".'

    # Retrieve full Volume details
    vol_id = str(best_raw.get("id") or "").strip()
    if vol_id:
        try:
            vol_params = {"key": api_key} if api_key else {}
            full_raw = await _fetch_json(client, f"{GOOGLE_BOOKS_ENDPOINT}/{vol_id}", vol_params)
            if isinstance(full_raw, dict) and isinstance(full_raw.get("volumeInfo"), dict):
                best_raw = full_raw
        except Exception:
            pass

    meta = normalize_volume(best_raw, best_score, best_strategy)
    if meta is None:
        return None, "Volume Google Books thiếu dữ liệu bắt buộc."
    return meta, None
