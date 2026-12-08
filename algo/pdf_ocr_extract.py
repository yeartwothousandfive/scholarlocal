#!/usr/bin/env python3
"""
ScholarLocal - Fast Automated Full-Document PDF Text Extraction, Parallel Tesseract OCR,
and Intelligent Academic Metadata Parser.

Pipeline:
  1. Digital PDF text extraction (pdftotext C++ first for 10-30x speed -> pypdf -> pdfplumber)
  2. Automatic parallel Tesseract OCR fallback for scanned PDFs (pypdfium2 + OpenCV + pytesseract)
  3. Intelligent academic metadata extraction:
     - Title, Publication Year, PUP ITECH Diploma Program, Keywords
     - Smart multi-author detection returning both `authors` string and `authors_list` array
     - Smart Abstract detection with intelligent fallback to Executive Summary, Background of the Study,
       Project Context, Introduction, or Rationale — strictly excluding Table of Contents, List of Figures,
       List of Tables, Approval Sheets, Acknowledgments, and front-matter boilerplate.
"""

import concurrent.futures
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

NON_AUTHOR_RE = re.compile(
    r"\b(?:republic|philippines|polytechnic|university|institute|technology|college|"
    r"department|diploma|bachelor|master|doctor|degree|fulfillment|requirements|"
    r"capstone|thesis|project|research|study|submitted|presented|prepared|faculty|"
    r"committee|adviser|advisor|critic|panel|dean|chairperson|director|professor|"
    r"instructor|manila|mesa|campus|abstract|introduction|chapter|table of contents|"
    r"list of figures|list of tables|acknowledgment|dedication|approval|certificate|"
    r"keywords?|index terms?|january|february|march|april|may|june|july|august|"
    r"september|october|november|december|http|www\.|@)\b",
    re.I,
)

TOC_NOISE_HEADING_RE = re.compile(
    r"\b(?:table\s+of\s+contents|list\s+of\s+figures|list\s+of\s+tables|"
    r"list\s+of\s+appendices|list\s+of\s+abbreviations|list\s+of\s+acronyms|"
    r"list\s+of\s+symbols|approval\s+sheet|certificate\s+of\s+originality|"
    r"certification|dedication|acknowledgments?|curriculum\s+vitae|"
    r"references|bibliography|appendices)\b",
    re.I,
)


def _clean_whitespace(text: str) -> str:
    text = text.replace("\x00", " ").replace("\ufeff", "")
    text = re.sub(r"[ \t]+", " ", text)
    text = re.sub(r"\r\n|\r", "\n", text)
    text = re.sub(r"\n{3,}", "\n\n", text)
    return text.strip()


def extract_digital_text(pdf_path: str, max_pages: Optional[int] = None) -> Tuple[str, List[str]]:
    """Extract embedded text across ALL pages (or up to max_pages) from a digital PDF.
    Prioritizes Poppler `pdftotext` (C++) for 10-30x faster extraction on large PDFs."""
    pages: List[str] = []

    # 1. Fastest path: Poppler pdftotext (C++)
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
                timeout=45,
            )
            if proc.returncode == 0 and proc.stdout:
                raw_pages = [p.strip() for p in proc.stdout.split("\x0c")]
                pages = [_clean_whitespace(p) for p in raw_pages if p.strip()]
                joined = _clean_whitespace("\n\n".join(pages))
                if len(re.sub(r"[^A-Za-z0-9]", "", joined)) >= 40:
                    return joined, pages
        except Exception:
            pass

    # 2. Fallback: pypdf
    try:
        from pypdf import PdfReader  # type: ignore

        pages = []
        reader = PdfReader(pdf_path)
        selected_pages = reader.pages if max_pages is None else reader.pages[:max_pages]
        for page in selected_pages:
            txt = page.extract_text() or ""
            pages.append(_clean_whitespace(txt))
        joined = _clean_whitespace("\n\n".join(pages))
        if len(re.sub(r"[^A-Za-z0-9]", "", joined)) >= 40:
            return joined, pages
    except Exception:
        pass

    # 3. Fallback: pdfplumber
    try:
        import pdfplumber  # type: ignore

        pages = []
        with pdfplumber.open(pdf_path) as pdf:
            selected_pages = pdf.pages if max_pages is None else pdf.pages[:max_pages]
            for page in selected_pages:
                txt = page.extract_text() or ""
                pages.append(_clean_whitespace(txt))
        joined = _clean_whitespace("\n\n".join(pages))
        if len(re.sub(r"[^A-Za-z0-9]", "", joined)) >= 40:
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


def _ocr_single_image(img: Any) -> str:
    import pytesseract  # type: ignore

    processed = _preprocess_pil_for_ocr(img)
    txt = pytesseract.image_to_string(processed, lang="eng", config="--psm 6")
    return txt.strip() if txt else ""


def extract_ocr_text(pdf_path: str, max_pages: int = OCR_MAX_PAGES) -> Tuple[str, List[str]]:
    """Render PDF pages to images and run parallel Tesseract OCR."""
    pages_text: List[str] = []

    try:
        import pytesseract  # type: ignore  # noqa: F401

        images = []
        try:
            import pypdfium2 as pdfium  # type: ignore

            pdf = pdfium.PdfDocument(pdf_path)
            n = min(len(pdf), max_pages)
            for i in range(n):
                page = pdf[i]
                bitmap = page.render(scale=1.6)
                images.append(bitmap.to_pil())
        except Exception:
            from pdf2image import convert_from_path  # type: ignore

            images = convert_from_path(pdf_path, dpi=160, first_page=1, last_page=max_pages)

        if not images:
            return "", []

        workers = min(4, max(1, (os.cpu_count() or 2)), len(images))
        if workers > 1 and len(images) > 1:
            with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as ex:
                results = list(ex.map(_ocr_single_image, images))
            pages_text = [r for r in results if r]
        else:
            for img in images:
                txt = _ocr_single_image(img)
                if txt:
                    pages_text.append(txt)

        joined = _clean_whitespace("\n\n".join(pages_text))
        return joined, pages_text
    except Exception:
        return "", []


def _normalize_author_name(raw: str) -> str:
    """Clean and normalize a single candidate author name."""
    name = re.sub(r"^\s*(?:\d+[\.\)\-]|[\u2022\-\*])\s*", "", raw).strip()
    name = re.sub(r"\s+", " ", name).strip(" ,;:-•*")
    # Strip trailing degree/role suffixes in parentheses
    name = re.sub(r"\s*\([^)]{1,40}\)\s*$", "", name).strip()
    if not name:
        return ""
    # Convert ALL-CAPS names (common on PUP cover pages) to clean Title Case
    letters = [c for c in name if c.isalpha()]
    if letters and all(c.isupper() for c in letters):
        parts = []
        for token in name.split(" "):
            if re.match(r"^(?:II|III|IV|VI|VII|VIII|IX|X)$", token):
                parts.append(token)
            elif re.match(r"^[A-Z]\.$", token):
                parts.append(token)
            elif token.lower() in ("de", "del", "dela", "la", "las", "los", "san", "sta.", "van", "von"):
                parts.append(token.capitalize())
            else:
                parts.append(token.capitalize())
        name = " ".join(parts)
    return name


def _is_valid_author_name(candidate: str, allow_single_word: bool = False) -> bool:
    """Verify whether a string looks like a genuine human author name."""
    if not candidate or len(candidate) < (3 if allow_single_word else 4) or len(candidate) > 85:
        return False
    if re.search(r"[\d:|/\\]", candidate):
        return False
    if NON_AUTHOR_RE.search(candidate):
        return False
    words = [w for w in re.split(r"[\s,]+", candidate) if w and any(c.isalpha() for c in w)]
    min_words = 1 if allow_single_word else 2
    if len(words) < min_words or len(words) > 7:
        return False
    # Reject lines that look like technical titles or labels
    lower_words = [w.lower() for w in words]
    stop_hits = sum(
        1 for w in lower_words
        if w in (
            "the", "for", "with", "from", "this", "that", "into", "using", "based",
            "system", "study", "analysis", "design", "development", "automated",
            "monitoring", "detection", "optimization", "forecasting", "program",
            "year", "archive", "scholarlocal", "approved", "urban", "smart",
            "solar", "microgrid", "railway", "track", "flood", "prototype", "optical",
        )
    )
    if stop_hits >= 1:
        return False
    return True


def split_authors_string(raw: str, allow_single_word: bool = False) -> List[str]:
    """Intelligently split an author string into individual author names,
    preserving 'Surname, First M.' pairs while splitting separate authors."""
    if not raw or not raw.strip():
        return []

    text = raw.strip()
    # Replace semicolons, pipes, bullets, and ' & ' / ' and ' with newline separators
    text = re.sub(r"\s*[;|•]\s*", "\n", text)
    text = re.sub(r"\s+(?:and|&)\s+", "\n", text, flags=re.I)

    chunks: List[str] = []
    for line in text.splitlines():
        line = line.strip()
        if not line:
            continue
        # Detect "Surname, First M., Surname2, First2 M." pattern
        comma_parts = [p.strip() for p in line.split(",") if p.strip()]
        if len(comma_parts) >= 2:
            def _looks_like_surname(part: str) -> bool:
                if "." in part:
                    return False
                w = part.split()
                if len(w) == 1:
                    return True
                if len(w) in (2, 3) and re.match(r"^(?:de|del|dela|san|sta\.?|la|las|los|van|von|mac|mc)$", w[0], re.I):
                    return True
                return False

            # Check if alternating Surname, GivenName pairs (e.g. "Baldomero, Kier Justine D., Carlos, Sebastian Paul S.")
            is_last_first_pairs = (
                len(comma_parts) % 2 == 0
                and all(_looks_like_surname(comma_parts[i]) for i in range(0, len(comma_parts), 2))
                and all(len(comma_parts[i + 1].split()) >= 1 for i in range(0, len(comma_parts), 2))
            )
            if is_last_first_pairs:
                for i in range(0, len(comma_parts), 2):
                    chunks.append(f"{comma_parts[i]}, {comma_parts[i + 1]}")
            elif len(comma_parts) == 2 and _looks_like_surname(comma_parts[0]):
                # Single "Surname, First M."
                chunks.append(f"{comma_parts[0]}, {comma_parts[1]}")
            else:
                # Standard comma-separated "First Last, First2 Last2"
                chunks.extend(comma_parts)
        else:
            chunks.append(line)

    result: List[str] = []
    seen = set()
    for ch in chunks:
        norm = _normalize_author_name(ch)
        if _is_valid_author_name(norm, allow_single_word=allow_single_word):
            key = norm.lower()
            if key not in seen:
                seen.add(key)
                result.append(norm)
    return result[:12]


def _extract_authors(lines: List[str], head_text: str) -> List[str]:
    """Multi-strategy intelligent author extractor for PUP ITECH capstone/thesis PDFs."""
    # Strategy 1: Explicit single-line labeled field ("Authors: ...", "Researchers: ...")
    for idx, ln in enumerate(lines[:50]):
        m = re.match(r"^(?:Authors?|Researchers?|Proponents?|Submitted\s+by|Presented\s+by|Prepared\s+by)\s*[:\-]\s*(.+)$", ln, re.I)
        if m:
            found = split_authors_string(m.group(1), allow_single_word=True)
            if found:
                return found

    # Strategy 2: Multi-line block after "Presented by" / "Submitted by" / "Researchers" / "Proponents" / "By"
    by_patterns = [
        r"(?:Presented\s+by|Submitted\s+by|Prepared\s+by|Researchers?|Proponents?|Authors?|By)\s*:?\s*\n+(.+?)(?=\n\s*\n|\n\s*(?:Diploma|Bachelor|Master|Polytechnic|Institute|Department|College|In\s+Partial|Adviser|Advisor|Thesis\s+Adviser|Faculty|October|November|December|January|February|March|April|May|June|July|August|September|20\d{2}|19\d{2}|ABSTRACT|CHAPTER)\b|$)",
    ]
    for pat in by_patterns:
        m = re.search(pat, head_text, re.I | re.S)
        if m:
            block = m.group(1)
            found = split_authors_string(block)
            if found:
                return found

    # Strategy 3: Scan cover/first-page lines for a contiguous cluster of 1-8 valid human names
    best_cluster: List[str] = []
    current_cluster: List[str] = []
    for ln in lines[:45]:
        if ":" in ln or "|" in ln or re.search(r"\b(?:adviser|advisor|critic|panel|dean|chairperson|abstract|table of contents|program|year)\b", ln, re.I):
            if len(current_cluster) > len(best_cluster):
                best_cluster = current_cluster
            current_cluster = []
            continue
        # Check if this line itself contains comma/semicolon-separated names or a single name
        cand = split_authors_string(ln)
        if cand and len(ln) <= 95:
            current_cluster.extend(cand)
        else:
            if len(current_cluster) > len(best_cluster):
                best_cluster = current_cluster
            current_cluster = []
    if len(current_cluster) > len(best_cluster):
        best_cluster = current_cluster

    if best_cluster:
        deduped: List[str] = []
        seen = set()
        for a in best_cluster:
            k = a.lower()
            if k not in seen:
                seen.add(k)
                deduped.append(a)
        return deduped[:12]

    return []


def _is_frontmatter_or_toc_noise(block: str) -> bool:
    """Returns True if a text block looks like a Table of Contents, List of Figures/Tables,
    Approval Sheet, Dedication, Acknowledgment, or non-abstract boilerplate."""
    if not block or len(block.strip()) < 60:
        return True

    sample = block[:600]
    if TOC_NOISE_HEADING_RE.search(sample):
        return True

    # Dotted TOC leaders (e.g. "Chapter 1 .......... 1" or ". . . . . 12")
    if re.search(r"\.{4,}|(?:\.\s){4,}", block):
        return True

    # High ratio of lines ending in page numbers or roman numerals (classic TOC / List of Figures)
    lines = [ln.strip() for ln in block.splitlines() if ln.strip()]
    if len(lines) >= 3:
        page_num_lines = sum(
            1 for ln in lines
            if re.search(r"(?:\s+\d{1,4}|\s+[ivxlcdm]{1,6})$", ln, re.I)
            and len(ln) < 110
        )
        if page_num_lines / len(lines) >= 0.35:
            return True

    # Figure / Table listing lines
    fig_tbl_lines = sum(1 for ln in lines if re.match(r"^(?:Figure|Fig\.|Table|Appendix)\s+\d+", ln, re.I))
    if fig_tbl_lines >= 2:
        return True

    # Institutional cover/approval boilerplate
    if re.search(r"\b(?:in partial fulfillment of the requirements|approval sheet|this thesis entitled|has been examined and approved|we hereby certify)\b", sample, re.I):
        return True

    return False


def _clean_abstract_text(raw: str) -> str:
    """Normalize whitespace, remove stray page numbers/headers, and clamp length cleanly."""
    lines = []
    for ln in raw.splitlines():
        s = ln.strip()
        if not s:
            continue
        # Skip standalone page numbers or roman numerals
        if re.match(r"^(?:\d{1,4}|[ivxlcdm]{1,6}|page\s+\d+)$", s, re.I):
            continue
        # Skip dotted TOC lines that might have leaked in
        if re.search(r"\.{4,}|(?:\.\s){4,}", s):
            continue
        lines.append(s)
    joined = re.sub(r"\s+", " ", " ".join(lines)).strip()
    # Fix hyphenated line breaks like "develop- ment"
    joined = re.sub(r"([A-Za-z])-\s+([a-z])", r"\1\2", joined)
    if len(joined) > 2500:
        joined = joined[:2500].rsplit(" ", 1)[0].strip() + "..."
    return joined


def _extract_abstract_intelligent(text: str) -> Tuple[str, str]:
    """
    Intelligently extract the study Abstract. If no explicit ABSTRACT section exists,
    falls back in priority order to:
      1. Executive Summary / Project Summary / Summary
      2. Background of the Study / Project Background / Project Context / Context and Rationale
      3. Introduction (Chapter 1 body)
      4. Rationale / Overview / Statement of the Problem
      5. First substantive academic prose paragraph
    Strictly ignores Table of Contents, List of Figures, List of Tables, and front-matter boilerplate.
    Returns (abstract_text, abstract_source).
    """
    stop_boundary = (
        r"(?=\n\s*(?:"
        r"Keywords?|Index\s+Terms?|"
        r"CHAPTER\s+[12I]{1,2}\b|"
        r"TABLE\s+OF\s+CONTENTS|LIST\s+OF\s+(?:FIGURES|TABLES|APPENDICES|ABBREVIATIONS|ACRONYMS)|"
        r"ACKNOWLEDGMENT|DEDICATION|APPROVAL\s+SHEET|"
        r"STATEMENT\s+OF\s+THE\s+PROBLEM|OBJECTIVES\s+OF\s+THE\s+STUDY|"
        r"SIGNIFICANCE\s+OF\s+THE\s+STUDY|SCOPE\s+AND\s+(?:LIMITATION|DELIMITATION)|"
        r"THEORETICAL\s+FRAMEWORK|CONCEPTUAL\s+FRAMEWORK|DEFINITION\s+OF\s+TERMS|"
        r"REVIEW\s+OF\s+RELATED\s+LITERATURE|METHODOLOGY|REFERENCES|BIBLIOGRAPHY"
        r")\b|$)"
    )

    section_candidates = [
        ("abstract", r"(?:^|\n)\s*(?:ABSTRACT)\s*[:\-]?\s*\n+(.+?)" + stop_boundary),
        ("summary", r"(?:^|\n)\s*(?:EXECUTIVE\s+SUMMARY|PROJECT\s+SUMMARY|STUDY\s+SUMMARY)\s*[:\-]?\s*\n+(.+?)" + stop_boundary),
        ("background", r"(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?BACKGROUND\s+OF\s+THE\s+STUDY|PROJECT\s+BACKGROUND|CONTEXT\s+AND\s+RATIONALE|PROJECT\s+CONTEXT)\s*[:\-]?\s*\n+(.+?)" + stop_boundary),
        ("introduction", r"(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?INTRODUCTION)\s*[:\-]?\s*\n+(.+?)" + stop_boundary),
        ("rationale", r"(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?(?:RATIONALE|OVERVIEW\s+OF\s+THE\s+STUDY|PROJECT\s+OVERVIEW|STATEMENT\s+OF\s+THE\s+PROBLEM))\s*[:\-]?\s*\n+(.+?)" + stop_boundary),
    ]

    for source_key, pattern in section_candidates:
        for m in re.finditer(pattern, text, re.I | re.S):
            raw_block = m.group(1).strip()
            # Ensure we didn't match an entry inside the Table of Contents (e.g. "ABSTRACT ........ iii")
            if _is_frontmatter_or_toc_noise(raw_block):
                continue
            cleaned = _clean_abstract_text(raw_block)
            if len(cleaned) >= 90 and len(re.findall(r"[A-Za-z]{3,}", cleaned)) >= 15:
                return cleaned, source_key

    # Final intelligent prose fallback: pick first real academic prose paragraphs (skipping TOC/front-matter)
    paras = [p.strip() for p in re.split(r"\n\s*\n", text) if len(p.strip()) >= 120]
    collected: List[str] = []
    for p in paras:
        if _is_frontmatter_or_toc_noise(p):
            continue
        cleaned_p = _clean_abstract_text(p)
        # Must look like prose (at least 2 sentence endings or >= 160 chars with normal punctuation)
        if len(cleaned_p) >= 120 and len(re.findall(r"[.!?](?:\s|$)", cleaned_p)) >= 1:
            collected.append(cleaned_p)
            if len(" ".join(collected)) >= 600 or len(collected) >= 2:
                break

    if collected:
        return _clean_abstract_text(" ".join(collected)), "fallback_prose"

    return "", ""


def parse_academic_metadata(full_text: str, pages: Optional[List[str]] = None) -> Dict[str, Any]:
    """
    Heuristically extract academic metadata (title, authors, authors_list, year, program,
    keywords, abstract, abstract_source) from PUP ITECH capstone/thesis PDF text.
    """
    text = _clean_whitespace(full_text)
    lines = [ln.strip() for ln in text.splitlines() if ln.strip()]
    head_text = "\n".join(lines[:60])

    title = ""
    year: Optional[int] = None
    program = ""
    keywords = ""

    # 1. Explicit labeled fields (if present)
    for ln in lines[:45]:
        if not title:
            m = re.match(r"^(?:Title|Study Title|Project Title)\s*[:\-]\s*(.+)$", ln, re.I)
            if m:
                title = m.group(1).strip()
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
            r"program\s*:|authors?\s*:|year\s*:|table of contents|list of figures|list of tables)",
            re.I,
        )
        title_lines: List[str] = []
        for ln in lines[:25]:
            if boilerplate.search(ln):
                if title_lines:
                    break
                continue
            if re.match(r"^(?:by|presented by|submitted by|prepared by|researchers?|proponents?)\b", ln, re.I):
                break
            if len(ln) >= 6:
                title_lines.append(ln)
                if len(" ".join(title_lines)) > 170 or len(title_lines) >= 3:
                    break
        if title_lines:
            title = " ".join(title_lines).strip(" -|:")

    # 3. Intelligent Authors extraction (returns list + formatted string)
    authors_list = _extract_authors(lines, head_text)
    authors = "; ".join(authors_list) if any("," in a for a in authors_list) else ", ".join(authors_list)

    # 4. Program detection across header/early pages
    if not program:
        early = text[:7000].lower()
        for code, aliases in PROGRAM_KEYWORDS:
            if re.search(rf"\b{code.lower()}\b", early) or any(a in early for a in aliases):
                program = code
                break

    # 5. Publication Year detection
    if year is None:
        years_found = [int(y) for y in re.findall(r"\b(20[0-3]\d|199\d)\b", text[:7000])]
        years_found = [y for y in years_found if 1995 <= y <= 2035]
        if years_found:
            year = max(years_found)

    # 6. Intelligent Abstract / Background of the Study extraction (never TOC/List of Figures)
    abstract, abstract_source = _extract_abstract_intelligent(text)

    # 7. Keywords fallback near abstract
    if not keywords:
        kw_match = re.search(r"(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*([^\n]+)", text, re.I)
        if kw_match:
            keywords = kw_match.group(1).strip().rstrip(".")

    missing_fields: List[str] = []
    if not title:
        missing_fields.append("title")
    if not authors_list:
        missing_fields.append("authors")
    if not abstract:
        missing_fields.append("abstract")
    if not program:
        missing_fields.append("program")
    if year is None:
        missing_fields.append("year")

    return {
        "title": title[:255],
        "authors": authors[:500],
        "authors_list": authors_list,
        "year": year,
        "program": program,
        "keywords": keywords[:500],
        "abstract": abstract,
        "abstract_source": abstract_source,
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
        "authors_list": [],
        "year": None,
        "program": "",
        "keywords": "",
        "abstract": "",
        "abstract_source": "",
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