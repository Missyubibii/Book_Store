"""Pydantic v2 data contracts for Python-first research and Python -> Laravel import manifests."""

from __future__ import annotations

from typing import Literal
from pydantic import BaseModel, Field


class ResearchConfig(BaseModel):
    target_count: int = Field(default=5, ge=1, le=100)
    language: Literal["all", "vi", "en"] = "all"
    subject: str | None = None
    depth: Literal["standard", "deep"] = "standard"


class CandidateBook(BaseModel):
    candidate_id: str
    title: str
    authors: list[str] = Field(default_factory=list)
    isbn: str | None = None
    language: str = "vi"
    search_query: str = ""
    status: Literal[
        "planned",
        "skipped_duplicate",
        "metadata_failed",
        "image_incomplete",
        "ready",
        "imported",
    ] = "planned"
    rejection_reason: str | None = None


class VerifiedMetadata(BaseModel):
    source_provider: Literal["google_books"] = "google_books"
    google_volume_id: str
    title: str
    subtitle: str | None = None
    authors: list[str] = Field(default_factory=list)
    publisher: str | None = None
    publication_year: int | None = None
    publication_date: str | None = None
    language: str = "vi"
    isbn: str | None = None
    isbn_10: str | None = None
    page_count: int | None = None
    categories: list[str] = Field(default_factory=list)
    description: str | None = None
    google_image_links: list[str] = Field(default_factory=list)
    reference_price_amount: float | None = None
    reference_price_currency: str | None = None
    match_confidence: float = 0.0
    matched_by: str = "title"
    missing_fields: list[str] = Field(default_factory=list)
    retrieved_at: str = ""


class VerifiedImage(BaseModel):
    local_path: str
    role: str = "gallery"
    provider: str
    source_url: str
    confidence: float = 0.9
    sha256: str
    dhash: str
    ahash: str
    crop_dhash: str
    width: int
    height: int
    size_bytes: int
    mime_type: str


class BookResearchOutcome(BaseModel):
    candidate_id: str
    status: Literal["COMPLETE", "IMAGE_INCOMPLETE", "METADATA_FAILED", "DUPLICATE"]
    metadata: VerifiedMetadata | None = None
    images: list[VerifiedImage] = Field(default_factory=list)
    rejected_count: int = 0
    rejected_sample: list[dict[str, str]] = Field(default_factory=list)
    attempted_queries: list[str] = Field(default_factory=list)
    providers_used: list[str] = Field(default_factory=list)
    elapsed_seconds: float = 0.0
    reason: str | None = None


class ImportManifest(BaseModel):
    batch_id: str
    created_at: str
    target_count: int
    language: str
    subject: str | None = None
    books: list[BookResearchOutcome] = Field(default_factory=list)
    skipped_duplicates: list[dict[str, str]] = Field(default_factory=list)
    incomplete_books: list[dict[str, str]] = Field(default_factory=list)
