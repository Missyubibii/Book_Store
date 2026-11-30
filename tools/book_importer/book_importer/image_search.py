"""Async multi-source image researcher in Python (NO arbitrary 60s/90s total research cutoff)."""

from __future__ import annotations

import asyncio
import os
import re
import time
import unicodedata
from pathlib import Path
from typing import Any, Callable
from urllib.parse import quote

import httpx

from .hashing import find_duplicate_match, inspect_image_bytes, is_safe_public_url
from .models import VerifiedImage, VerifiedMetadata

USER_AGENT = "BookStorePythonImporter/1.0 (https://bookstore.local; academic-project@bookstore.local)"
HTTP_TIMEOUT = httpx.Timeout(connect=10.0, read=20.0, write=10.0, pool=10.0)


def _norm(text: str) -> str:
    nfkd = unicodedata.normalize("NFKD", text or "")
    s = "".join(ch for ch in nfkd if not unicodedata.combining(ch))
    s = s.replace("đ", "d").replace("Đ", "d").lower()
    return re.sub(r"[^a-z0-9\s]", " ", s)


def _tokens(text: str) -> set[str]:
    return {t for t in _norm(text).split() if len(t) >= 2}


def format_elapsed(seconds: float) -> str:
    total = max(0, int(seconds))
    m, s = divmod(total, 60)
    return f"{m:02d}:{s:02d}"


def assess_relevance(cand_title: str, cand_url: str, meta: VerifiedMetadata, provider: str) -> tuple[bool, float, str | None]:
    if provider in ("google_books", "open_library", "internet_archive"):
        return True, 0.95, None

    hay = f"{cand_title} {cand_url}"
    hay_norm = _norm(hay)
    hay_toks = _tokens(hay)

    for bad in ("vector", "clipart", "shutterstock", "istockphoto", "dreamstime", "wallpaper", "avatar", "logo"):
        if bad in hay_norm:
            return False, 0.0, f"Ảnh minh họa chung ({bad})"

    for isbn in (meta.isbn, meta.isbn_10):
        if isbn and re.sub(r"[^0-9Xx]", "", isbn).lower() in hay_norm:
            return True, 0.96, None

    title_norm = _norm(meta.title)
    for bad in ("study guide", "summary of", "workbook", "coloring book", "movie poster", "soundtrack"):
        if bad in hay_norm and bad not in title_norm:
            return False, 0.1, f"Ảnh thuộc ấn bản khác ({bad})"

    t_toks = _tokens(meta.title)
    a_toks: set[str] = set()
    for a in meta.authors:
        a_toks |= _tokens(a)

    if not t_toks:
        return False, 0.0, "Thiếu tiêu đề để đối chiếu"

    t_ov = len(t_toks & hay_toks) / max(1, len(t_toks))
    a_ov = len(a_toks & hay_toks) / max(1, len(a_toks)) if a_toks else 0.0
    score = round(min(1.0, t_ov * 0.72 + a_ov * 0.28), 3)

    if t_ov >= 0.45 or (t_ov >= 0.30 and a_ov >= 0.35):
        return True, score, None
    return False, score, "Ảnh khác ấn bản hoặc không đủ độ tương đồng tiêu đề/tác giả"


def build_queries(meta: VerifiedMetadata, depth: str = "standard") -> list[dict[str, str]]:
    title = meta.title.strip()
    author = meta.authors[0] if meta.authors else ""
    publisher = meta.publisher or ""
    isbn = meta.isbn or meta.isbn_10 or ""
    lang = meta.language.lower()

    raw: list[dict[str, str]] = []
    if isbn:
        raw.append({"query": f"{isbn} book cover", "role_hint": "cover"})
        raw.append({"query": f"{title} {isbn} back cover", "role_hint": "back_cover"})
    if title and author and publisher:
        raw.append({"query": f"{title} {author} {publisher}", "role_hint": "gallery"})
    elif title and author:
        raw.append({"query": f"{title} {author} book", "role_hint": "gallery"})

    if lang == "vi":
        raw.append({"query": f"{title} bìa sau sách", "role_hint": "back_cover"})
        raw.append({"query": f"{title} gáy sách", "role_hint": "spine"})
        raw.append({"query": f"{title} {publisher} sách giấy chụp thật".strip(), "role_hint": "physical"})
        raw.append({"query": f"{title} trang đọc thử sách", "role_hint": "interior"})
    else:
        raw.append({"query": f"{title} {author} back cover".strip(), "role_hint": "back_cover"})
        raw.append({"query": f"{title} spine book edition", "role_hint": "spine"})
        raw.append({"query": f"{title} {publisher} physical book photo".strip(), "role_hint": "physical"})
        raw.append({"query": f"{title} inside sample pages book", "role_hint": "interior"})

    if depth == "deep":
        raw.append({"query": f"{title} {author} hardcover paperback".strip(), "role_hint": "physical"})

    seen: set[str] = set()
    out: list[dict[str, str]] = []
    for item in raw:
        q = re.sub(r"\s+", " ", item["query"]).strip()
        if q and q.lower() not in seen:
            seen.add(q.lower())
            out.append({"query": q, "role_hint": item["role_hint"]})
    return out


def inspect_provider_availability() -> dict[str, tuple[bool, str]]:
    has_cse = bool(os.environ.get("GOOGLE_CSE_API_KEY", "").strip() and os.environ.get("GOOGLE_CSE_CX", "").strip())
    has_brave = bool(os.environ.get("BRAVE_SEARCH_API_KEY", "").strip())
    has_gb = bool(os.environ.get("GOOGLE_BOOKS_API_KEY", "").strip())
    return {
        "google_books": (True, "Khả dụng (có API key)" if has_gb else "Khả dụng công khai"),
        "google_cse": (has_cse, "Khả dụng (GOOGLE_CSE_*)" if has_cse else "Chưa cấu hình GOOGLE_CSE_API_KEY/CX"),
        "brave_images": (has_brave, "Khả dụng (BRAVE_SEARCH_API_KEY)" if has_brave else "Chưa cấu hình BRAVE_SEARCH_API_KEY"),
        "open_library": (True, "Khả dụng công khai (Open Library Covers/Search)"),
        "internet_archive": (True, "Khả dụng công khai (Internet Archive open-access pages)"),
        "wikimedia_commons": (True, "Khả dụng công khai (Wikimedia Commons API)"),
        "apple_books": (True, "Khả dụng công khai (Apple Books / iTunes Search)"),
    }


async def _get_with_retry(
    client: httpx.AsyncClient,
    url: str,
    params: dict[str, Any] | None = None,
    headers: dict[str, str] | None = None,
    max_retries: int = 3,
    log: Callable[[str], None] | None = None,
    provider_label: str = "HTTP",
) -> tuple[httpx.Response | None, str | None]:
    req_headers = {"User-Agent": USER_AGENT}
    if headers:
        req_headers.update(headers)
    backoff = 1.5
    for attempt in range(1, max_retries + 1):
        try:
            resp = await client.get(url, params=params, headers=req_headers, timeout=HTTP_TIMEOUT, follow_redirects=True)
        except httpx.TimeoutException:
            if attempt < max_retries:
                if log:
                    log(f"[{provider_label}] Hết thời gian chờ — thử lại sau {backoff:.1f}s (lần {attempt}/{max_retries}).")
                await asyncio.sleep(backoff)
                backoff = min(12.0, backoff * 2.0)
                continue
            return None, f"{provider_label}: hết thời gian chờ HTTP"
        except httpx.HTTPError as exc:
            return None, f"{provider_label}: lỗi kết nối ({type(exc).__name__})"

        if resp.status_code == 429 or 500 <= resp.status_code <= 504:
            if attempt < max_retries:
                wait = min(15.0, backoff)
                if log:
                    log(f"[{provider_label}] HTTP {resp.status_code} — tạm nghỉ {wait:.1f}s (lần {attempt}/{max_retries}).")
                await asyncio.sleep(wait)
                backoff = min(15.0, backoff * 2.0)
                continue
            return None, f"{provider_label}: HTTP {resp.status_code}"
        if resp.status_code >= 400:
            return None, f"{provider_label}: HTTP {resp.status_code}"
        return resp, None
    return None, f"{provider_label}: thất bại"


async def _fetch_open_library(client: httpx.AsyncClient, meta: VerifiedMetadata, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    out: list[dict[str, str]] = []
    isbn = meta.isbn or meta.isbn_10
    if isbn:
        out.append({"url": f"https://covers.openlibrary.org/b/isbn/{quote(isbn)}-L.jpg?default=false", "title": meta.title, "provider": "open_library", "role_hint": "cover"})
    params: dict[str, Any] = {"title": meta.title, "limit": 5, "fields": "title,author_name,cover_i"}
    if meta.authors:
        params["author"] = meta.authors[0]
    resp, _ = await _get_with_retry(client, "https://openlibrary.org/search.json", params=params, log=log, provider_label="OPEN LIBRARY")
    if resp is not None:
        for doc in (resp.json().get("docs") or []):
            if doc.get("cover_i"):
                out.append({"url": f"https://covers.openlibrary.org/b/id/{doc['cover_i']}-L.jpg?default=false", "title": str(doc.get("title") or meta.title), "provider": "open_library", "role_hint": "gallery"})
    return out


async def _fetch_internet_archive(client: httpx.AsyncClient, meta: VerifiedMetadata, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    q = f'title:("{meta.title}") AND mediatype:(texts)'
    if meta.authors:
        q += f' AND creator:("{meta.authors[0]}")'
    resp, _ = await _get_with_retry(
        client,
        "https://archive.org/advancedsearch.php",
        params={"q": q, "fl[]": ["identifier", "title"], "rows": 3, "output": "json"},
        log=log,
        provider_label="INTERNET ARCHIVE",
    )
    out: list[dict[str, str]] = []
    if resp is not None:
        docs = (resp.json().get("response") or {}).get("docs") or []
        for doc in docs[:2]:
            ident = str(doc.get("identifier") or "").strip()
            if not ident:
                continue
            dtitle = str(doc.get("title") or meta.title)
            out.append({"url": f"https://archive.org/services/img/{quote(ident)}", "title": dtitle, "provider": "internet_archive", "role_hint": "cover"})
            for leaf in (1, 3, 5, 7, 9, 11):
                out.append({"url": f"https://archive.org/download/{quote(ident)}/page/leaf{leaf}_medium.jpg", "title": f"{dtitle} trang {leaf}", "provider": "internet_archive", "role_hint": "interior"})
    return out


async def _fetch_apple_books(client: httpx.AsyncClient, meta: VerifiedMetadata, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    term = f"{meta.title} {meta.authors[0] if meta.authors else ''}".strip()
    resp, _ = await _get_with_retry(client, "https://itunes.apple.com/search", params={"term": term, "media": "ebook", "limit": 5}, log=log, provider_label="APPLE BOOKS")
    out: list[dict[str, str]] = []
    if resp is not None:
        for res in (resp.json().get("results") or []):
            art = str(res.get("artworkUrl100") or "").strip()
            if art:
                hi = re.sub(r"/\d+x\d+bb\.(jpg|png|webp)$", r"/600x600bb.\1", art, flags=re.I)
                out.append({"url": hi, "title": f"{res.get('trackName', '')} {res.get('artistName', '')}", "provider": "apple_books", "role_hint": "cover"})
    return out


async def _fetch_google_cse(client: httpx.AsyncClient, query: str, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    key = os.environ.get("GOOGLE_CSE_API_KEY", "").strip()
    cx = os.environ.get("GOOGLE_CSE_CX", "").strip()
    if not key or not cx:
        return []
    resp, _ = await _get_with_retry(
        client,
        "https://www.googleapis.com/customsearch/v1",
        params={"key": key, "cx": cx, "q": query, "searchType": "image", "num": 10, "safe": "active"},
        log=log,
        provider_label="GOOGLE IMAGE SEARCH",
    )
    if resp is None:
        return []
    return [
        {"url": str(it.get("link") or "").strip(), "title": str(it.get("title") or ""), "provider": "google_cse"}
        for it in (resp.json().get("items") or [])
        if str(it.get("link") or "").strip()
    ]


async def _fetch_brave(client: httpx.AsyncClient, query: str, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    key = os.environ.get("BRAVE_SEARCH_API_KEY", "").strip()
    if not key:
        return []
    resp, _ = await _get_with_retry(
        client,
        "https://api.search.brave.com/res/v1/images/search",
        params={"q": query, "count": 20, "safesearch": "strict"},
        headers={"Accept": "application/json", "X-Subscription-Token": key},
        log=log,
        provider_label="BRAVE SEARCH",
    )
    if resp is None:
        return []
    out: list[dict[str, str]] = []
    for entry in (resp.json().get("results") or []):
        url = str((entry.get("properties") or {}).get("url") or (entry.get("thumbnail") or {}).get("src") or "").strip()
        if url:
            out.append({"url": url, "title": str(entry.get("title") or ""), "provider": "brave_images"})
    return out


async def _fetch_wikimedia(client: httpx.AsyncClient, query: str, log: Callable[[str], None] | None) -> list[dict[str, str]]:
    resp, _ = await _get_with_retry(
        client,
        "https://commons.wikimedia.org/w/api.php",
        params={"action": "query", "generator": "search", "gsrsearch": query, "gsrnamespace": 6, "gsrlimit": 8, "prop": "imageinfo", "iiprop": "url|mime|size", "format": "json"},
        log=log,
        provider_label="WIKIMEDIA COMMONS",
    )
    out: list[dict[str, str]] = []
    if resp is not None:
        for page in ((resp.json().get("query") or {}).get("pages") or {}).values():
            infos = page.get("imageinfo") or []
            if infos and infos[0].get("mime") in ("image/jpeg", "image/png", "image/webp") and infos[0].get("url"):
                out.append({"url": str(infos[0]["url"]), "title": str(page.get("title") or ""), "provider": "wikimedia_commons"})
    return out


async def research_five_images(
    client: httpx.AsyncClient,
    meta: VerifiedMetadata,
    staging_dir: Path,
    target_images: int = 5,
    depth: str = "standard",
    attempted_queries: list[str] | None = None,
    existing_accepted: list[dict[str, Any]] | None = None,
    log: Callable[[str], None] | None = None,
    concurrency: int = 4,
) -> dict[str, Any]:
    """Run multi-source async image research until 5 genuine distinct images are verified or sources exhausted."""
    started = time.monotonic()
    attempted = set(attempted_queries or [])
    accepted: list[dict[str, Any]] = list(existing_accepted or [])
    rejected: list[dict[str, str]] = []
    seen_urls: set[str] = {str(a.get("source_url") or "") for a in accepted}
    providers_used: set[str] = {str(a.get("provider") or "") for a in accepted if a.get("provider")}
    sem = asyncio.Semaphore(max(1, concurrency))

    async def process_batch(cands: list[dict[str, str]], provider_label: str) -> None:
        nonlocal accepted
        if not cands or len(accepted) >= target_images:
            return

        unique_cands: list[dict[str, str]] = []
        for c in cands:
            u = str(c.get("url") or "").strip()
            if u and u not in seen_urls:
                seen_urls.add(u)
                unique_cands.append(c)

        if not unique_cands:
            return

        async def download_one(c: dict[str, str]) -> tuple[dict[str, str], bytes | None, str | None, float]:
            u = c["url"]
            prov = c.get("provider", "unknown")
            rel_ok, conf, rel_reason = assess_relevance(c.get("title", ""), u, meta, prov)
            if not rel_ok:
                return c, None, rel_reason or "Ảnh khác ấn bản", conf
            safe, safe_reason = is_safe_public_url(u)
            if not safe:
                return c, None, safe_reason or "URL không an toàn", conf
            async with sem:
                resp, err = await _get_with_retry(client, u, max_retries=2, log=None, provider_label=provider_label)
            if err or resp is None:
                return c, None, err or "Lỗi tải ảnh", conf
            return c, resp.content, None, conf

        downloaded = await asyncio.gather(*(download_one(c) for c in unique_cands))
        added_now = 0
        rej_counts: dict[str, int] = {}

        for c, raw_bytes, dl_err, conf in downloaded:
            if len(accepted) >= target_images:
                break
            prov = c.get("provider", "unknown")
            u = c["url"]
            if dl_err or raw_bytes is None:
                rej_counts[dl_err or "Lỗi tải"] = rej_counts.get(dl_err or "Lỗi tải", 0) + 1
                rejected.append({"url": u, "provider": prov, "reason": dl_err or "Lỗi tải"})
                continue

            role = "cover" if len(accepted) == 0 else str(c.get("role_hint") or "gallery")
            insp = inspect_image_bytes(raw_bytes, role=role)
            if not insp["ok"]:
                reason = str(insp["reason"])
                rej_counts[reason] = rej_counts.get(reason, 0) + 1
                rejected.append({"url": u, "provider": prov, "reason": reason})
                continue

            dup = find_duplicate_match(insp, accepted)
            if dup is not None:
                rej_counts["Ảnh trùng nội dung"] = rej_counts.get("Ảnh trùng nội dung", 0) + 1
                rejected.append({"url": u, "provider": prov, "reason": dup})
                continue

            staging_dir.mkdir(parents=True, exist_ok=True)
            idx = len(accepted) + 1
            dest = staging_dir / f"img_{idx:02d}_{insp['sha256'][:10]}.{insp['extension']}"
            dest.write_bytes(raw_bytes)
            providers_used.add(prov)
            accepted.append(
                VerifiedImage(
                    local_path=str(dest),
                    role="cover" if len(accepted) == 0 else role,
                    provider=prov,
                    source_url=u,
                    confidence=conf,
                    sha256=insp["sha256"],
                    dhash=insp["dhash"],
                    ahash=insp["ahash"],
                    crop_dhash=insp["crop_dhash"],
                    width=insp["width"],
                    height=insp["height"],
                    size_bytes=insp["size_bytes"],
                    mime_type=insp["mime_type"],
                ).model_dump()
            )
            added_now += 1

        if log:
            for r_txt, r_cnt in rej_counts.items():
                log(f"[LOẠI] {r_cnt} ảnh — {r_txt}.")
            if added_now > 0:
                log(f"[ẢNH {len(accepted)}/{target_images}] Đã chấp nhận thêm {added_now} ảnh từ {provider_label}.")
            if len(accepted) < target_images:
                log(f"[THỜI GIAN] {format_elapsed(time.monotonic() - started)} — Tiếp tục nghiên cứu.")

    # 1. Google Books primary cover
    if meta.google_image_links and len(accepted) < target_images:
        gb_cands = [{"url": u, "title": meta.title, "provider": "google_books", "role_hint": "cover"} for u in meta.google_image_links]
        await process_batch(gb_cands, "GOOGLE BOOKS")

    # 2. Direct bibliographic image sources
    direct_steps = [
        ("open_library", "OPEN LIBRARY", _fetch_open_library),
        ("internet_archive", "INTERNET ARCHIVE", _fetch_internet_archive),
        ("apple_books", "APPLE BOOKS", _fetch_apple_books),
    ]
    for pkey, plabel, fn in direct_steps:
        if len(accepted) >= target_images:
            break
        qkey = f"{pkey}|direct"
        if qkey in attempted:
            continue
        attempted.add(qkey)
        if log:
            log(f"[PYTHON] Đang tìm ảnh bổ sung qua {plabel}...")
        cands = await fn(client, meta, log)
        await process_batch(cands, plabel)

    # 3. Query-driven search providers (Google CSE -> Brave -> Wikimedia)
    queries = build_queries(meta, depth=depth)
    query_providers: list[tuple[str, str, Any]] = []
    if os.environ.get("GOOGLE_CSE_API_KEY", "").strip() and os.environ.get("GOOGLE_CSE_CX", "").strip():
        query_providers.append(("google_cse", "GOOGLE IMAGE SEARCH", _fetch_google_cse))
    if os.environ.get("BRAVE_SEARCH_API_KEY", "").strip():
        query_providers.append(("brave_images", "BRAVE SEARCH", _fetch_brave))
    query_providers.append(("wikimedia_commons", "WIKIMEDIA COMMONS", _fetch_wikimedia))

    for pkey, plabel, fn in query_providers:
        if len(accepted) >= target_images:
            break
        for qitem in queries:
            if len(accepted) >= target_images:
                break
            qstr = qitem["query"]
            qkey = f"{pkey}|{qstr}"
            if qkey in attempted:
                continue
            attempted.add(qkey)
            if log:
                log(f'[{plabel}] Đang tìm: "{qstr}"')
            cands = await fn(client, qstr, log)
            for c in cands:
                c.setdefault("role_hint", qitem["role_hint"])
            await process_batch(cands, plabel)

    elapsed = round(time.monotonic() - started, 2)
    return {
        "status": "COMPLETE" if len(accepted) >= target_images else "IMAGE_INCOMPLETE",
        "accepted": accepted,
        "rejected": rejected,
        "attempted_queries": sorted(attempted),
        "providers_used": sorted(providers_used),
        "elapsed_seconds": elapsed,
    }
