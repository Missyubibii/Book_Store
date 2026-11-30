"""Pillow-based image decoding, SSRF protection, and multi-hash perceptual deduplication."""

from __future__ import annotations

import hashlib
import io
import ipaddress
import socket
from typing import Any
from urllib.parse import urlparse

from PIL import Image, ImageOps

ALLOWED_FORMATS = {"JPEG": ("image/jpeg", "jpg"), "PNG": ("image/png", "png"), "WEBP": ("image/webp", "webp")}
MAX_IMAGE_BYTES = 5 * 1024 * 1024
MIN_COVER_DIM = 150
MIN_GALLERY_DIM = 120


def is_safe_public_url(url: str) -> tuple[bool, str | None]:
    parsed = urlparse(url.strip())
    if parsed.scheme not in ("https", "http"):
        return False, "Giao thức URL không hợp lệ"
    host = (parsed.hostname or "").strip().lower()
    if not host or host in ("localhost", "127.0.0.1", "::1"):
        return False, "Chặn địa chỉ cục bộ (SSRF)"
    try:
        ip_obj = ipaddress.ip_address(host)
        if not ip_obj.is_global:
            return False, "Chặn IP nội bộ (SSRF)"
        return True, None
    except ValueError:
        pass
    try:
        for info in socket.getaddrinfo(host, parsed.port or (443 if parsed.scheme == "https" else 80)):
            if not ipaddress.ip_address(info[4][0]).is_global:
                return False, f"Tên miền {host} trỏ tới IP nội bộ (SSRF)"
    except OSError:
        return True, None
    return True, None


def compute_dhash(img: Image.Image, hash_size: int = 8) -> int:
    gray = ImageOps.grayscale(img).resize((hash_size + 1, hash_size), Image.Resampling.LANCZOS)
    pixels = list(gray.getdata())
    bits = 0
    for row in range(hash_size):
        row_start = row * (hash_size + 1)
        for col in range(hash_size):
            bits = (bits << 1) | (1 if pixels[row_start + col] > pixels[row_start + col + 1] else 0)
    return bits


def compute_ahash(img: Image.Image, hash_size: int = 8) -> int:
    gray = ImageOps.grayscale(img).resize((hash_size, hash_size), Image.Resampling.LANCZOS)
    pixels = list(gray.getdata())
    avg = sum(pixels) / max(1, len(pixels))
    bits = 0
    for px in pixels:
        bits = (bits << 1) | (1 if px >= avg else 0)
    return bits


def compute_center_crop_dhash(img: Image.Image, ratio: float = 0.72) -> int:
    w, h = img.size
    cw, ch = max(16, int(w * ratio)), max(16, int(h * ratio))
    left, top = max(0, (w - cw) // 2), max(0, (h - ch) // 2)
    return compute_dhash(img.crop((left, top, left + cw, top + ch)))


def hamming_distance(a: int, b: int) -> int:
    return (a ^ b).bit_count()


def inspect_image_bytes(raw_bytes: bytes, role: str = "gallery") -> dict[str, Any]:
    size_bytes = len(raw_bytes)
    if size_bytes == 0:
        return {"ok": False, "reason": "Tệp ảnh rỗng"}
    if size_bytes > MAX_IMAGE_BYTES:
        return {"ok": False, "reason": f"Kích thước ảnh vượt 5MB ({size_bytes} bytes)"}

    sha256 = hashlib.sha256(raw_bytes).hexdigest()
    try:
        with Image.open(io.BytesIO(raw_bytes)) as img:
            fmt = (img.format or "").upper()
            if fmt not in ALLOWED_FORMATS:
                return {"ok": False, "reason": f"Định dạng ảnh không hỗ trợ ({fmt or 'unknown'})"}
            img.load()
            width, height = img.size
            min_dim = MIN_COVER_DIM if role == "cover" else MIN_GALLERY_DIM
            if width < min_dim or height < min_dim:
                return {"ok": False, "reason": f"Độ phân giải quá nhỏ ({width}x{height}px < {min_dim}px)"}
            aspect = width / max(1, height)
            if aspect < 0.25 or aspect > 4.0:
                return {"ok": False, "reason": f"Tỷ lệ khung hình bất thường ({width}x{height})"}

            rgb = img.convert("RGB")
            mime_type, ext = ALLOWED_FORMATS[fmt]
            return {
                "ok": True,
                "reason": None,
                "sha256": sha256,
                "dhash": f"{compute_dhash(rgb):016x}",
                "ahash": f"{compute_ahash(rgb):016x}",
                "crop_dhash": f"{compute_center_crop_dhash(rgb):016x}",
                "width": width,
                "height": height,
                "size_bytes": size_bytes,
                "mime_type": mime_type,
                "extension": ext,
            }
    except Exception as exc:
        return {"ok": False, "reason": f"Ảnh bị hỏng hoặc không giải mã được ({type(exc).__name__})"}


def find_duplicate_match(
    candidate: dict[str, Any],
    accepted: list[dict[str, Any]],
    dhash_threshold: int = 7,
    ahash_threshold: int = 6,
    crop_threshold: int = 5,
) -> str | None:
    c_sha = candidate["sha256"]
    c_d = int(candidate["dhash"], 16)
    c_a = int(candidate["ahash"], 16)
    c_c = int(candidate["crop_dhash"], 16)

    for ex in accepted:
        if ex["sha256"] == c_sha:
            return "Trùng nội dung SHA-256 chính xác"
        d_dist = hamming_distance(c_d, int(ex["dhash"], 16))
        a_dist = hamming_distance(c_a, int(ex["ahash"], 16))
        c_dist = hamming_distance(c_c, int(ex["crop_dhash"], 16))
        if d_dist <= dhash_threshold and a_dist <= (ahash_threshold + 2):
            return f"Trùng lặp / đổi độ phân giải (dHash={d_dist}, aHash={a_dist})"
        if a_dist <= ahash_threshold and d_dist <= (dhash_threshold + 2):
            return f"Tương đồng cấu trúc cao (aHash={a_dist}, dHash={d_dist})"
        if c_dist <= crop_threshold:
            return f"Trùng lặp dạng cắt viền (crop-dHash={c_dist})"
    return None
