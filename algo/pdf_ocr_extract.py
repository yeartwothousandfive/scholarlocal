#!/usr/bin/env python3
"""
ScholarLocal - Automated Full-Document PDF Text Extraction, Tesseract OCR, and Metadata Parser
Supports:
  1. Full-document digital PDFs (ALL pages via pypdf / pdfplumber / pdftotext)
  2. Scanned / image-based PDFs via automatic Tesseract OCR (pypdfium2/pdf2image + OpenCV preprocessing + pytesseract)
  3. Automatic academic metadata extraction (title, authors, year, program, keywords, abstract)
     with graceful fallback flags when manual entry is needed.
"""

import json
import os
import re
import shutil
import subprocess
import sys
from typing import Any, Dict, List, Optional, Tuple


MAX_TEXT_CHARS = max(100000, int(os.environ.get("SCHOLARLOCAL_MAX_TEXT_CHARS", "2000000") or "2000000"))
OCR_MAX_PAGES = max(10, int(os.environ.get("SCHOLARLOCAL_OCR_MAX_PAGES", "60") or "60"))

PROGRAM_KEYWORDS: List[Tuple[str, List[str]]] = [
    ("DCvET", ["civil engineering technology", "dcvet"]),
    ("DCET", ["computer engineering technology", "dcet"]),
    ("DECET", ["electronics engineering technology", "decet"]),
    ("DEET", ["electrical engineering technology", "deet"]),
    ("DMET", ["mechanical engineering technology", "dmet"]),
    ("DOMT", ["office management technology", "domt"]),
    ("DRET", ["railway engineering technology", "dret"]),
    ("DIT", ["diploma in information technology", "information technology", "dit"]),
]


def _clean_whitespace(text: str) -> str:
    text = text.replace("\x00", " ")
    text = re.sub(r"[ \t]+", " ", text)
    text = re.sub(r"\r\n|\r", "\n", text)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def extract_digital_text(pdf_path: str, max_pages: Optional[int] = None) -> Tuple[str, List[str]]:
    """Extract embedded text across ALL pages (or up to max_pages) from a digital PDF."""
    pages: List[str] = []

    try:
        from pypdf import PdfReader  # type: ignore

        reader = PdfReader(pdf_path)
        selected_pages = reader.pages if max_pages is None else reader.pages[:max_pages]
        for page in selected_pages:
            txt = page.extract_text() or ""
            pages.append(txt)
        joined = _clean_whitespace("\n\n".join(pages))
        if len(re.sub(r"[^A-Za-z0-9]", "", joined)) >= 40:
            return joined, pages
    except Exception:
        pass

    try:
        import pdfplumber  # type: ignore

        pages = []
        with pdfplumber.open(pdf_path) as pdf:
            selected_pages = pdf.pages if max_pages is None else pdf.pages[:max_pages]
            for page in selected_pages:
                txt = page.extract_text() or ""
                pages.append(txt)
        joined = _clean_whitespace("\n\n".join(pages))
        if len(re.sub(r"[^A-Za-z0-9]", "", joined)) >= 40:
            return joined, pages
    except Exception:
        pass

    pdftotext_bin = shutil.which("pdftotext")
    if pdftotext_bin:
        try:
            cmd = [pdftotext_bin, "-enc", "UTF-8"]
            if max_pages is not None:
                cmd.extend(["-l", str(max_pages)])
            cmd.extend([pdf_path, "-"])
            proc = subprocess.run(
                cmd,
                capture_output=True,
                text=True,
                timeout=60,
            )
            if proc.returncode == 0 and proc.stdout:
                joined = _clean_whitespace(proc.stdout)
                pages = [p.strip() for p in proc.stdout.split("\x0c") if p.strip()]
                return joined, pages
        except Exception:
            pass

    return "", []


def _preprocess_pil_for_ocr(pil_img: Any) -> Any:
    """Apply grayscale + gentle Otsu thresholding via OpenCV when available."""
    try:
        import cv2  # type: ignore
        import numpy as np  # type: ignore
        from PIL import Image  # type: ignore

        arr = np.array(pil_img.convert("RGB"))
        gray = cv2.cvtColor(arr, cv2.COLOR_RGB2GRAY)
        _, thresh = cv2.threshold(gray, 0, 255, cv2.THRESH_BINARY + cv2.THRESH_OTSU)
        return Image.fromarray(thresh)
    except Exception:
        return pil_img.convert("L")


def extract_ocr_text(pdf_path: str, max_pages: int = OCR_MAX_PAGES) -> Tuple[str, List[str]]:
    """Render PDF pages to images and run Tesseract OCR."""
    pages_text: List[str] = []

    try:
        import pytesseract  # type: ignore

        images = []
        try:
            import pypdfium2 as pdfium  # type: ignore

            pdf = pdfium.PdfDocument(pdf_path)
            n = min(len(pdf), max_pages)
            for i in range(n):
                page = pdf[i]
                bitmap = page.render(scale=2.0)
                images.append(bitmap.to_pil())
        except Exception:
            from pdf2image import convert_from_path  # type: ignore

            images = convert_from_path(pdf_path, dpi=200, first_page=1, last_page=max_pages)

        for img in images:
            processed = _preprocess_pil_for_ocr(img)
            txt = pytesseract.image_to_string(processed, lang="eng", config="--psm 6")
            if txt and txt.strip():
                pages_text.append(txt.strip())

        joined = _clean_whitespace("\n\n".join(pages_text))
        return joined, pages_text
    except Exception:
        return "", []


def parse_academic_metadata(full_text: str, pages: Optional[List[str]] = None) -> Dict[str, Any]:
    """
    Heuristically extract academic metadata (title, authors, year, program, keywords, abstract)
    from PUP ITECH capstone/thesis PDF text.
    """
    text = _clean_whitespace(full_text)
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    head_text = "\n".join(lines[:45])

    title = ""
    authors = ""
    year: Optional[int] = None
    program = ""
    keywords = ""
    abstract = ""

    # 1. Explicit labeled fields (if present)
    for ln in lines[:40]:
        if not title:
            m = re.match(r"^(?:Title|Study Title|Project Title)\s*[:\-]\s*(.+)$", ln, re.I)
            if m:
                title = m.group(1).strip()
        if not authors:
            m = re.match(r"^(?:Authors?|Researchers?|Submitted\s+by|Presented\s+by)\s*[:\-]\s*(.+)$", ln, re.I)
            if m:
                authors = m.group(1).strip()
        if not program:
            m = re.match(r"^(?:Program|Course|Diploma\s+Program)\s*[:\-]\s*(.+)$", ln, re.I)
            if m:
                prog_val = m.group(1).strip()
                for code, aliases in PROGRAM_KEYWORDS:
                    if re.search(rf"\b{code}\b", prog_val, re.I) or any(a in prog_val.lower() for a in aliases):
                        program = code
                        break
        if year is None:
            m = re.match(r"^(?:Year|Publication\s+Year|Date)\s*[:\-]\s*.*?(\b(?:19\d{2}|20[0-3]\d)\b)", ln, re.I)
            if m:
                year = int(m.group(1))
        if not keywords:
            m = re.match(r"^(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*(.+)$", ln, re.I)
            if m:
                keywords = m.group(1).strip().rstrip(".")

    # 2. Title fallback from cover/first page (skipping institutional boilerplate)
    if not title:
        boilerplate = re.compile(
            r"^(?:republic of the philippines|polytechnic university of the philippines|"
            r"office of the|institute of technology|department|a (?:capstone|thesis|research)|"
            r"presented to|submitted to|in partial fulfillment|manila|sta\.?\s*mesa|"
            r"program\s*:|authors?\s*:|year\s*:)",
            re.I,
        )
        title_lines: List[str] = []
        for ln in lines[:20]:
            if boilerplate.search(ln):
                if title_lines:
                    break
                continue
            if re.match(r"^(?:by|presented by|submitted by)\b", ln, re.I):
                break
            if len(ln) >= 6:
                title_lines.append(ln)
                if len(" ".join(title_lines)) > 160 or len(title_lines) >= 3:
                    break
        if title_lines:
            title = " ".join(title_lines).strip(" -|:")

    # 3. Authors fallback after "Presented by" / "Submitted by" / "By"
    if not authors:
        by_match = re.search(
            r"(?:Presented\s+by|Submitted\s+by|Researchers?|By)\s*:?\s*\n+(.+?)(?:\n\s*\n|\n(?:Diploma|Bachelor|Polytechnic|Institute|October|November|December|January|February|March|April|May|June|July|August|September|\d{4}))",
            head_text,
            re.I | re.S,
        )
        if by_match:
            raw_auth = [re.sub(r"^\d+[\.\)]\s*", "", a.strip()) for a in by_match.group(1).splitlines() if a.strip()]
            raw_auth = [a for a in raw_auth if len(a) > 2 and not re.search(r"university|institute|diploma|fulfillment", a, re.I)]
            if raw_auth:
                authors = ", ".join(raw_auth[:8])

    # 4. Program detection across header/early pages
    if not program:
        early = text[:6000].lower()
        for code, aliases in PROGRAM_KEYWORDS:
            if re.search(rf"\b{code.lower()}\b", early) or any(a in early for a in aliases):
                program = code
                break

    # 5. Publication Year detection
    if year is None:
        years_found = [int(y) for y in re.findall(r"\b(20[0-3]\d|199\d)\b", text[:6000])]
        years_found = [y for y in years_found if 1995 <= y <= 2035]
        if years_found:
            year = max(years_found)

    # 6. Abstract extraction
    abs_match = re.search(
        r"(?:^|\n)\s*ABSTRACT\s*[:\-]?\s*\n+(.+?)(?=\n\s*(?:Keywords?|Index\s+Terms?|CHAPTER\s+[1I]|INTRODUCTION|TABLE\s+OF\s+CONTENTS|ACKNOWLEDGMENT)\b|$)",
        text,
        re.I | re.S,
    )
    if abs_match:
        abstract = re.sub(r"\s+", " ", abs_match.group(1)).strip()
    elif not abstract and len(text) > 120:
        paras = [re.sub(r"\s+", " ", p).strip() for p in text.split("\n\n") if len(p.strip()) >= 80]
        for p in paras:
            if not re.search(r"polytechnic university|partial fulfillment|table of contents", p, re.I):
                abstract = p
                break

    if len(abstract) > 2500:
        abstract = abstract[:2500].rsplit(" ", 1)[0].strip() + "..."

    # 7. Keywords fallback near abstract
    if not keywords:
        kw_match = re.search(r"(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*([^\n]+)", text, re.I)
        if kw_match:
            keywords = kw_match.group(1).strip().rstrip(".")

    missing_fields: List[str] = []
    if not title:
        missing_fields.append("title")
    if not authors:
        missing_fields.append("authors")
    if not abstract:
        missing_fields.append("abstract")
    if not program:
        missing_fields.append("program")
    if year is None:
        missing_fields.append("year")

    return {
        "title": title[:255],
        "authors": authors[:255],
        "year": year,
        "program": program,
        "keywords": keywords[:500],
        "abstract": abstract,
        "missing_fields": missing_fields,
    }


def process_pdf(pdf_path: str) -> Dict[str, Any]:
    if not os.path.isfile(pdf_path):
        return {"ok": False, "error": "PDF file not found."}

    digital_text, pages = extract_digital_text(pdf_path, max_pages=None)
    alnum_count = len(re.sub(r"[^A-Za-z0-9]", "", digital_text))

    extraction_method = "digital"
    ocr_used = False
    final_text = digital_text

    if alnum_count < 80:
        ocr_text, ocr_pages = extract_ocr_text(pdf_path, max_pages=OCR_MAX_PAGES)
        ocr_alnum = len(re.sub(r"[^A-Za-z0-9]", "", ocr_text))
        if ocr_alnum > alnum_count:
            final_text = ocr_text
            pages = ocr_pages
            extraction_method = "ocr"
            ocr_used = True
        elif alnum_count == 0:
            extraction_method = "none"

    metadata = parse_academic_metadata(final_text, pages) if final_text else {
        "title": "",
        "authors": "",
        "year": None,
        "program": "",
        "keywords": "",
        "abstract": "",
        "missing_fields": ["title", "authors", "abstract", "program", "year"],
    }

    return {
        "ok": True,
        "extraction_method": extraction_method,
        "ocr_used": ocr_used,
        "page_count": len(pages),
        "char_count": len(final_text),
        "needs_manual_fallback": len(metadata["missing_fields"]) > 0 or extraction_method == "none",
        "metadata": metadata,
        "text": final_text[:MAX_TEXT_CHARS],
    }


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Usage: pdf_ocr_extract.py <pdf_path>"}))
        sys.exit(1)

    result = process_pdf(sys.argv[1])
    print(json.dumps(result, ensure_ascii=False))