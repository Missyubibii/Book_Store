"""Interactive Rich CLI for Book_Store Python-First Bulk Book Importer."""

from __future__ import annotations

import argparse
import asyncio
import hashlib
import os
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import httpx
from rich.console import Console
from rich.prompt import Confirm, IntPrompt, Prompt
from rich.table import Table

from .db_reader import ReadOnlyCatalogIndex
from .google_books import verify_candidate_metadata
from .image_search import inspect_provider_availability, research_five_images
from .laravel_bridge import CheckpointStore, LaravelBoundary
from .models import BookResearchOutcome, CandidateBook, ImportManifest, VerifiedImage

REQUIRED_IMAGES = 5


def load_dotenv_into_environ(project_root: Path) -> None:
    """Load non-empty keys from .env if not already present in os.environ (never modifies .env)."""
    env_file = project_root / ".env"
    if not env_file.exists():
        return
    for raw_line in env_file.read_text(encoding="utf-8", errors="ignore").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        k = k.strip()
        v = v.strip().strip('"').strip("'")
        if k and k not in os.environ and v != "":
            os.environ[k] = v


def detect_project_root() -> Path:
    here = Path(__file__).resolve()
    for parent in here.parents:
        if (parent / "artisan").exists() and (parent / "composer.json").exists():
            return parent
    return Path.cwd()


async def run_research_pipeline(
    checkpoint: dict[str, Any],
    store: CheckpointStore,
    db_index: ReadOnlyCatalogIndex,
    staging_root: Path,
    console: Console,
    depth: str = "standard",
) -> dict[str, Any]:
    target = int(checkpoint["target_count"])
    batch_id = str(checkpoint["batch_id"])
    ready_count = sum(1 for c in checkpoint["candidates"] if c.get("status") in ("ready", "imported"))

    async with httpx.AsyncClient() as client:
        for idx, cand_dict in enumerate(checkpoint["candidates"]):
            if ready_count >= target:
                break
            if cand_dict.get("status") in ("ready", "imported", "skipped_duplicate", "metadata_failed", "image_incomplete"):
                continue

            cand = CandidateBook(**cand_dict)
            console.print(f"\n[bold cyan][CUỐN {ready_count + 1:02d}/{target:02d}][/bold cyan] Đang nghiên cứu: [bold]{cand.title}[/bold] (Ứng viên #{idx + 1})")

            # 1. Read-only SQLite duplicate check
            dup = db_index.find_duplicate_reason(title=cand.title, isbn=cand.isbn)
            if dup:
                cand_dict["status"] = "skipped_duplicate"
                cand_dict["rejection_reason"] = dup
                checkpoint["skipped_duplicates"].append({"title": cand.title, "reason": dup})
                console.print(f"[yellow][DATABASE][/yellow] Bỏ qua do trùng CSDL: {dup} — thay thế ứng viên.")
                store.save(checkpoint)
                continue

            # 2. Authoritative Google Books metadata verification
            meta, err = await verify_candidate_metadata(client, cand, log=lambda m: console.print(m))
            if err or meta is None:
                cand_dict["status"] = "metadata_failed"
                cand_dict["rejection_reason"] = err or "Không xác minh được Google Books"
                console.print(f"[red][GOOGLE BOOKS][/red] {cand_dict['rejection_reason']} — thay thế ứng viên.")
                store.save(checkpoint)
                continue

            vol_dup = db_index.find_duplicate_reason(
                title=meta.title,
                isbn=meta.isbn,
                isbn_10=meta.isbn_10,
                google_volume_id=meta.google_volume_id,
            )
            if vol_dup:
                cand_dict["status"] = "skipped_duplicate"
                cand_dict["rejection_reason"] = vol_dup
                checkpoint["skipped_duplicates"].append({"title": meta.title, "reason": vol_dup})
                console.print(f"[yellow][DATABASE][/yellow] Volume Google Books đã tồn tại: {vol_dup} — thay thế ứng viên.")
                store.save(checkpoint)
                continue

            console.print(f"[green][GOOGLE BOOKS][/green] Đã xác minh Volume {meta.google_volume_id} (tin cậy {meta.match_confidence}).")
            cand_dict["title"] = meta.title
            cand_dict["authors"] = meta.authors
            cand_dict["isbn"] = meta.isbn or meta.isbn_10
            cand_dict["metadata"] = meta.model_dump()
            store.save(checkpoint)

            # 3. Multi-source Python 5-image research (NO 60/90s total cutoff!)
            prev_research = cand_dict.get("research") or {}
            staging_dir = staging_root / batch_id / cand.candidate_id
            img_res = await research_five_images(
                client=client,
                meta=meta,
                staging_dir=staging_dir,
                target_images=REQUIRED_IMAGES,
                depth=depth,
                attempted_queries=prev_research.get("attempted_queries") or [],
                existing_accepted=prev_research.get("accepted") or [],
                log=lambda m: console.print(m),
            )
            cand_dict["research"] = img_res

            if img_res["status"] == "COMPLETE" and len(img_res["accepted"]) >= REQUIRED_IMAGES:
                cand_dict["status"] = "ready"
                ready_count += 1
                console.print(f"[bold green][HOÀN TẤT][/bold green] Metadata hợp lệ, {len(img_res['accepted'])}/{REQUIRED_IMAGES} ảnh (Tổng sẵn sàng: {ready_count}/{target}).")
            else:
                cand_dict["status"] = "image_incomplete"
                cand_dict["rejection_reason"] = f"IMAGE_INCOMPLETE ({len(img_res['accepted'])}/{REQUIRED_IMAGES} ảnh)"
                checkpoint["incomplete_books"].append({"title": meta.title, "reason": cand_dict["rejection_reason"]})
                console.print(f"[yellow][IMAGE_INCOMPLETE][/yellow] Chỉ xác minh được {len(img_res['accepted'])}/{REQUIRED_IMAGES} ảnh — giữ checkpoint & thay thế ứng viên.")

            store.save(checkpoint)

    return checkpoint


def build_manifest(checkpoint: dict[str, Any]) -> ImportManifest:
    ready_outcomes: list[BookResearchOutcome] = []
    for c in checkpoint.get("candidates", []):
        if c.get("status") != "ready" or not c.get("metadata"):
            continue
        res = c.get("research") or {}
        ready_outcomes.append(
            BookResearchOutcome(
                candidate_id=c["candidate_id"],
                status="COMPLETE",
                metadata=c["metadata"],
                images=[VerifiedImage(**img) for img in (res.get("accepted") or [])[:REQUIRED_IMAGES]],
                rejected_count=len(res.get("rejected") or []),
                rejected_sample=(res.get("rejected") or [])[:15],
                attempted_queries=res.get("attempted_queries") or [],
                providers_used=res.get("providers_used") or [],
                elapsed_seconds=float(res.get("elapsed_seconds") or 0.0),
            )
        )

    return ImportManifest(
        batch_id=str(checkpoint["batch_id"]),
        created_at=datetime.now(timezone.utc).isoformat(),
        target_count=int(checkpoint["target_count"]),
        language=str(checkpoint["language"]),
        subject=checkpoint.get("subject"),
        books=ready_outcomes,
        skipped_duplicates=checkpoint.get("skipped_duplicates") or [],
        incomplete_books=checkpoint.get("incomplete_books") or [],
    )


def render_manifest_preview(console: Console, manifest: ImportManifest) -> None:
    table = Table(title=f"BẢN XEM TRƯỚC MANIFEST NHẬP SÁCH ({len(manifest.books)}/{manifest.target_count} cuốn đạt chuẩn)")
    table.add_column("Tiêu đề (Google Books)")
    table.add_column("Tác giả")
    table.add_column("NXB")
    table.add_column("ISBN")
    table.add_column("Metadata")
    table.add_column("Ảnh hợp lệ")

    for outcome in manifest.books:
        m = outcome.metadata
        if m is None:
            continue
        table.add_row(
            m.title,
            ", ".join(m.authors) or "—",
            m.publisher or "—",
            m.isbn or m.isbn_10 or "—",
            "Đầy đủ" if not m.missing_fields else ("Thiếu: " + ", ".join(m.missing_fields)),
            f"1 bìa + {max(0, len(outcome.images) - 1)} ảnh phụ ({len(outcome.images)}/5)",
        )

    console.print(table)
    console.print(f"• Bỏ qua do trùng CSDL: {len(manifest.skipped_duplicates)}")
    console.print(f"• Chưa đủ 5 ảnh (IMAGE_INCOMPLETE): {len(manifest.incomplete_books)}")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Book_Store Python-First Bulk Book Importer")
    parser.add_argument("--resume", action="store_true", help="Tiếp tục từ checkpoint gần nhất")
    parser.add_argument("--dry-run", action="store_true", help="Chỉ nghiên cứu và xuất manifest xem trước, không ghi CSDL")
    parser.add_argument("--count", type=int, default=None, help="Số lượng sách mới cần nhập")
    parser.add_argument("--language", choices=["all", "vi", "en"], default=None, help="Ngôn ngữ ưu tiên")
    parser.add_argument("--subject", type=str, default=None, help="Chủ đề / thể loại tùy chọn")
    parser.add_argument("--title", type=str, default=None, help="Nghiên cứu trực tiếp 1 tiêu đề cụ thể (phục vụ kiểm thử chấp nhận)")
    parser.add_argument("--author", type=str, default=None, help="Tác giả đi kèm --title")
    parser.add_argument("--yes", action="store_true", help="Tự động xác nhận kế hoạch nghiên cứu")
    args = parser.parse_args(argv)

    console = Console()
    project_root = detect_project_root()
    load_dotenv_into_environ(project_root)

    # Check local dev gate
    if os.environ.get("APP_ENV", "").lower() != "local" or os.environ.get("BOOKSTORE_DEV_TOOLS_ENABLED", "").lower() not in ("true", "1", "yes"):
        console.print("[bold red]Công cụ nhập sách Python chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.[/bold red]")
        return 1

    console.rule("[bold green]BOOK_STORE — NHẬP SÁCH HÀNG LOẠT (PYTHON & AI)[/bold green]")

    prov_table = Table(title="Nguồn dữ liệu & hình ảnh khả dụng")
    prov_table.add_column("Nguồn")
    prov_table.add_column("Trạng thái")
    prov_table.add_column("Ghi chú")
    for k, (avail, note) in inspect_provider_availability().items():
        prov_table.add_row(k, "[green]Khả dụng[/green]" if avail else "[yellow]Chưa cấu hình[/yellow]", note)
    console.print(prov_table)

    db_path = project_root / "database" / "database.sqlite"
    db_index = ReadOnlyCatalogIndex(db_path)
    checkpoint_path = project_root / "storage" / "app" / "catalog_imports" / "python_importer_checkpoint.json"
    staging_root = project_root / "storage" / "app" / "catalog_imports" / "staging"
    store = CheckpointStore(checkpoint_path)
    laravel = LaravelBoundary(project_root)

    checkpoint: dict[str, Any] | None = store.load() if args.resume else None
    if checkpoint is not None:
        console.print(f"[green]Đã nạp checkpoint đợt nhập:[/green] {checkpoint.get('batch_id')}")

    if checkpoint is None:
        if args.title:
            target_count = 1
            language = args.language or "en"
            subject = args.subject
            raw_candidates = [{
                "title": args.title,
                "authors": [args.author] if args.author else [],
                "language": language,
                "search_query": f"{args.title} {args.author or ''}".strip(),
            }]
        else:
            target_count = args.count if args.count is not None else IntPrompt.ask("Số lượng sách MỚI cần nhập", default=5)
            language = args.language if args.language is not None else Prompt.ask("Ngôn ngữ ưu tiên", choices=["all", "vi", "en"], default="all")
            subject = args.subject if args.subject is not None else (Prompt.ask("Chủ đề hoặc thể loại (tùy chọn, bỏ trống để đa dạng)", default="").strip() or None)

            console.print("[cyan][AI][/cyan] Đang yêu cầu Gemini (qua GeminiModelRouter) lập danh sách ứng viên...")
            plan_payload = laravel.plan_candidates(count=max(target_count * 2 + 4, 10), language=language, subject=subject)
            raw_candidates = plan_payload.get("candidates") or []
            console.print(f"[green][AI][/green] Đã lập danh sách {len(raw_candidates)} ứng viên.")

        accepted_plan: list[dict[str, Any]] = []
        skipped_dups: list[dict[str, str]] = []
        for rc in raw_candidates:
            title = str(rc.get("title") or "").strip()
            if not title:
                continue
            dup = db_index.find_duplicate_reason(title=title, isbn=rc.get("isbn"))
            if dup:
                skipped_dups.append({"title": title, "reason": dup})
                continue
            cid = "py_" + hashlib.sha256(title.lower().encode("utf-8")).hexdigest()[:10]
            accepted_plan.append({
                "candidate_id": cid,
                "title": title,
                "authors": rc.get("authors") or [],
                "isbn": rc.get("isbn"),
                "language": str(rc.get("language") or (language if language != "all" else "vi")),
                "search_query": str(rc.get("search_query") or title),
                "status": "planned",
            })

        if skipped_dups:
            console.print(f"[yellow][DATABASE][/yellow] Phát hiện {len(skipped_dups)} sách đã tồn tại và đã loại khỏi danh sách nghiên cứu.")

        plan_table = Table(title=f"Kế hoạch nghiên cứu ({len(accepted_plan)} ứng viên mới cho mục tiêu {target_count} cuốn)")
        plan_table.add_column("#")
        plan_table.add_column("Tiêu đề")
        plan_table.add_column("Tác giả")
        plan_table.add_column("Ngôn ngữ")
        for i, c in enumerate(accepted_plan, 1):
            plan_table.add_row(str(i), c["title"], ", ".join(c["authors"]) or "—", c["language"])
        console.print(plan_table)

        if not args.yes and not Confirm.ask("Xác nhận bắt đầu nghiên cứu Google Books & 5 hình ảnh?", default=True):
            console.print("[yellow]Đã hủy trước khi nghiên cứu.[/yellow]")
            return 0

        batch_id = "pybulk_" + datetime.now().strftime("%Y%m%d_%H%M%S")
        checkpoint = {
            "batch_id": batch_id,
            "target_count": target_count,
            "language": language,
            "subject": subject,
            "candidates": accepted_plan,
            "skipped_duplicates": skipped_dups,
            "incomplete_books": [],
        }
        store.save(checkpoint)

    try:
        asyncio.run(run_research_pipeline(checkpoint, store, db_index, staging_root, console))
    except KeyboardInterrupt:
        store.save(checkpoint)
        console.print("\n[yellow]Đã tạm dừng theo yêu cầu (Ctrl+C). Toàn bộ tiến độ đã lưu vào checkpoint — chạy lại với --resume để tiếp tục.[/yellow]")
        return 130

    manifest = build_manifest(checkpoint)
    manifest_path = project_root / "storage" / "app" / "catalog_imports" / f"manifest_{manifest.batch_id}.json"
    manifest_path.parent.mkdir(parents=True, exist_ok=True)
    manifest_path.write_text(manifest.model_dump_json(indent=2), encoding="utf-8")

    render_manifest_preview(console, manifest)
    console.print(f"[cyan]Manifest đã lưu tại:[/cyan] {manifest_path}")

    if args.dry_run:
        console.print("[bold green][DRY-RUN][/bold green] Hoàn tất xem trước — không ghi dữ liệu vào CSDL thật.")
        return 0

    if not manifest.books:
        console.print("[yellow]Chưa có cuốn sách nào đạt đủ chuẩn (Google Books + 5 ảnh riêng biệt) để ghi vào CSDL.[/yellow]")
        return 0

    if not Confirm.ask(f"Xác nhận tạo bản sao lưu SQLite và ghi {len(manifest.books)} sách mới (trạng thái Bản nháp, tồn kho = 0) qua Laravel?", default=False):
        console.print("[yellow]Đã hủy ghi CSDL. Manifest và checkpoint vẫn được giữ nguyên.[/yellow]")
        return 0

    commit_res = laravel.commit_manifest(manifest_path)
    console.print(f"[bold green]Đã nhập thành công {commit_res.get('imported_count', 0)} sách mới vào CSDL (bản sao lưu: {commit_res.get('backup_path') or 'N/A'}).[/bold green]")

    imported_ids: list[int] = commit_res.get("imported_book_ids") or []
    if imported_ids:
        pub_choice = Prompt.ask(
            "Hành động phát hành cho đợt sách vừa nhập (1 = Giữ Bản nháp, 2 = Phát hành tất cả sách đủ điều kiện, 3 = Chọn sách phát hành)",
            choices=["1", "2", "3"],
            default="1",
        )
        if pub_choice == "2":
            if Confirm.ask(f"Xác nhận phát hành các sách đủ điều kiện trong đợt {manifest.batch_id}?", default=False):
                laravel.run_bulk_publish(batch_id=manifest.batch_id, book_ids=imported_ids, auto_yes=True)
        elif pub_choice == "3":
            laravel.run_bulk_publish(batch_id=manifest.batch_id, book_ids=imported_ids, auto_yes=False)

    return 0


if __name__ == "__main__":
    sys.exit(main())
