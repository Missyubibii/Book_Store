"""Persistent checkpoint storage and Laravel local CLI integration boundary."""

from __future__ import annotations

import json
import subprocess
from pathlib import Path
from typing import Any


class CheckpointStore:
    def __init__(self, path: Path) -> None:
        self.path = path

    def load(self) -> dict[str, Any] | None:
        if not self.path.exists():
            return None
        try:
            data = json.loads(self.path.read_text(encoding="utf-8"))
            return data if isinstance(data, dict) else None
        except Exception:
            return None

    def save(self, data: dict[str, Any]) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self.path.write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding="utf-8")


class LaravelBoundary:
    """Minimal local Artisan CLI boundary — Python NEVER writes to SQLite directly."""

    def __init__(self, project_root: Path, php_bin: str = "php") -> None:
        self.project_root = project_root
        self.php_bin = php_bin

    def plan_candidates(self, count: int, language: str, subject: str | None = None) -> dict[str, Any]:
        cmd = [
            self.php_bin,
            "artisan",
            "bookstore:books:plan-candidates",
            f"--count={count}",
            f"--language={language}",
        ]
        if subject:
            cmd.append(f"--subject={subject}")

        proc = subprocess.run(
            cmd,
            cwd=str(self.project_root),
            capture_output=True,
            text=True,
            encoding="utf-8",
            check=False,
        )
        if proc.returncode != 0:
            raise RuntimeError(proc.stderr.strip() or proc.stdout.strip() or "Lỗi gọi bookstore:books:plan-candidates")
        return json.loads(proc.stdout.strip())

    def commit_manifest(self, manifest_path: Path) -> dict[str, Any]:
        cmd = [
            self.php_bin,
            "artisan",
            "bookstore:books:commit-manifest",
            str(manifest_path),
        ]
        proc = subprocess.run(
            cmd,
            cwd=str(self.project_root),
            capture_output=True,
            text=True,
            encoding="utf-8",
            check=False,
        )
        if proc.returncode != 0:
            raise RuntimeError(proc.stderr.strip() or proc.stdout.strip() or "Lỗi ghi manifest qua Laravel")
        return json.loads(proc.stdout.strip())

    def run_bulk_publish(self, batch_id: str, book_ids: list[int] | None = None, auto_yes: bool = False) -> int:
        cmd = [self.php_bin, "artisan", "bookstore:books:bulk-publish"]
        if book_ids:
            cmd.append("--books=" + ",".join(str(i) for i in book_ids))
        else:
            cmd.append(f"--batch={batch_id}")
        if auto_yes:
            cmd.append("--yes")

        proc = subprocess.run(cmd, cwd=str(self.project_root), check=False)
        return proc.returncode
