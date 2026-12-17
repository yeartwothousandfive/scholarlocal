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


def _env_int(name: str, default: int, minimum: int) -> int:
    try:
        raw = os.environ.get(name, "")
        val = int(raw) if raw.strip() else default
    except (ValueError, TypeError):
        val = default
    return max(minimum, val)


MAX_TEXT_CHARS = _env_int("SCHOLARLOCAL_MAX_TEXT_CHARS", 2000000, 100000)
OCR_MAX_PAGES = _env_int("SCHOLARLOCAL_OCR_MAX_PAGES", 60, 10)
DIGITAL_MAX_FALLBACK_PAGES = _env_int("SCHOLARLOCAL_DIGITAL_MAX_PAGES", 300, 20)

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
            cmd.extend(["--", pdf_path, "-"])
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
        page_limit = DIGITAL_MAX_FALLBACK_PAGES if max_pages is None else max_pages
        selected_pages = reader.pages[:page_limit]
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
            page_limit = DIGITAL_MAX_FALLBACK_PAGES if max_pages is None else max_pages
            selected_pages = pdf.pages[:page_limit]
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

    # Clamp oversized pages (e.g. CAD blueprints) to protect Render RAM
    max_dim = 2400
    w, h = img.size
    if max(w, h) > max_dim:
        scale = max_dim / float(max(w, h))
        img = img.resize((max(1, int(w * scale)), max(1, int(h * scale))))

    processed = _preprocess_pil_for_ocr(img)
    try:
        txt = pytesseract.image_to_string(processed, lang="eng", config="--psm 6", timeout=30)
        return txt.strip() if txt else ""
    except RuntimeError:
        return ""
    finally:
        try:
            processed.close()
        except Exception:
            pass


def extract_ocr_text(pdf_path: str, max_pages: int = OCR_MAX_PAGES) -> Tuple[str, List[str]]:
    """Render PDF pages in bounded batches and run Tesseract OCR with low memory overhead."""
    pages_text: List[str] = []

    try:
        import pytesseract  # type: ignore  # noqa: F401

        try:
            import pypdfium2 as pdfium  # type: ignore

            pdf = pdfium.PdfDocument(pdf_path)
            try:
                n = min(len(pdf), max_pages)
                workers = min(2, max(1, (os.cpu_count() or 1)))
                batch_size = max(2, workers * 2)
                for start in range(0, n, batch_size):
                    batch_imgs = []
                    for i in range(start, min(n, start + batch_size)):
                        page = pdf[i]
                        try:
                            bitmap = page.render(scale=1.5)
                            try:
                                batch_imgs.append(bitmap.to_pil())
                            finally:
                                bitmap.close()
                        finally:
                            page.close()
                    if workers > 1 and len(batch_imgs) > 1:
                        with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as ex:
                            results = list(ex.map(_ocr_single_image, batch_imgs))
                        pages_text.extend(r for r in results if r)
                    else:
                        for img in batch_imgs:
                            txt = _ocr_single_image(img)
                            if txt:
                                pages_text.append(txt)
                    for img in batch_imgs:
                        try:
                            img.close()
                        except Exception:
                            pass
            finally:
                pdf.close()
        except Exception:
            from pdf2image import convert_from_path  # type: ignore

            for page_num in range(1, max_pages + 1):
                imgs = convert_from_path(pdf_path, dpi=150, first_page=page_num, last_page=page_num)
                if not imgs:
                    break
                for img in imgs:
                    try:
                        txt = _ocr_single_image(img)
                        if txt:
                            pages_text.append(txt)
                    finally:
                        try:
                            img.close()
                        except Exception:
                            pass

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
        r"(?:^|\n)[ \t]*(?:Presented\s+by|Submitted\s+by|Prepared\s+by|Researchers?|Proponents?|Authors?|By)\s*:?[ \t]*\n+(.+?)(?=\n\s*\n|\n\s*(?:Diploma|Bachelor|Master|Polytechnic|Institute|Department|College|In\s+Partial|Adviser|Advisor|Thesis\s+Adviser|Faculty|October|November|December|January|February|March|April|May|June|July|August|September|20\d{2}|19\d{2}|ABSTRACT|CHAPTER)\b|$)",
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


SQL_SCHEMA_TOKEN_RE = re.compile(
    r"\b(?:VARCHAR|NVARCHAR|INT|INTEGER|BIGINT|SMALLINT|TINYINT|MEDIUMINT|"
    r"DATETIME|TIMESTAMP|DECIMAL|NUMERIC|BOOLEAN|BOOL|ENUM|MEDIUMTEXT|LONGTEXT|"
    r"AUTO_INCREMENT|PRIMARY\s+KEY|FOREIGN\s+KEY|NOT\s+NULL|PK|FK)\b"
)

DATA_DICT_HEADER_RE = re.compile(
    r"\b(?:field\s+data\s+type|data\s+type\s+key|column\s+name\s+data\s+type|"
    r"attribute\s+type\s+description|table\s+structure|data\s+dictionary|"
    r"entity\s+relationship|connects\s+to\s+[A-Z_]{3,})\b",
    re.I,
)

COVER_METADATA_RE = re.compile(
    r"\b(?:republic\s+of\s+the\s+philippines|scholarlocal\s+approved\s+archive|"
    r"in\s+partial\s+fulfillment\s+of\s+the\s+requirements|"
    r"approval\s+sheet|this\s+thesis\s+entitled|has\s+been\s+examined\s+and\s+approved|"
    r"we\s+hereby\s+certify|submitted\s+to\s+the\s+faculty)\b",
    re.I,
)

PROSE_FUNCTION_WORDS = frozenset({
    "the", "of", "and", "to", "in", "a", "is", "for", "that", "this", "with",
    "as", "by", "on", "are", "be", "from", "an", "was", "were", "it", "which",
    "or", "at", "can", "also", "through", "into", "between", "using", "based",
    "study", "research", "system", "project", "paper", "thesis", "capstone",
    "develops", "developed", "presents", "aims", "designed", "proposed",
    "provides", "enables", "results", "findings", "students", "users", "data",
})


def _is_data_dictionary_or_table_noise(block: str) -> bool:
    """Detect database schema tables, data dictionaries, code dumps, or jumbled tabular cells."""
    if not block:
        return True

    if DATA_DICT_HEADER_RE.search(block):
        return True

    # Reject if it begins immediately with a SQL/schema datatype (e.g. from matching a table cell "abstract\nTEXT ...")
    if re.match(r"^\s*(?:TEXT|VARCHAR|NVARCHAR|INT|INTEGER|BIGINT|DATETIME|DECIMAL|BOOLEAN|CHAR|FLOAT|DOUBLE|ENUM|PK|FK)\b", block):
        return True

    # Count SQL/schema datatype & key tokens (case-sensitive uppercase)
    sql_hits = len(SQL_SCHEMA_TOKEN_RE.findall(block))
    if sql_hits >= 3:
        return True

    # Count snake_case identifiers (e.g. course_id, uploaded_by, file_path, term_id)
    snake_hits = len(re.findall(r"\b[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b", block))
    if snake_hits >= 3:
        return True

    # Count ALL_CAPS_UNDERSCORE table/constant identifiers (e.g. VOCABULARY_TERM, PDF_VIEW_LOG)
    caps_underscore_hits = len(re.findall(r"\b[A-Z]{2,}(?:_[A-Z0-9]{2,})+\b", block))
    if caps_underscore_hits >= 2:
        return True

    # Count pipe-delimited metadata lines (e.g. "Program: DIT | Year: 2026 | Archive")
    if block.count("|") >= 2:
        return True

    return False


def _is_frontmatter_or_toc_noise(block: str) -> bool:
    """Returns True if a text block looks like a Table of Contents, List of Figures/Tables,
    Approval Sheet, Cover Page, Data Dictionary, or non-abstract boilerplate."""
    if not block or len(block.strip()) < 60:
        return True

    sample = block[:700]
    if TOC_NOISE_HEADING_RE.search(sample):
        return True

    if COVER_METADATA_RE.search(sample):
        return True

    if _is_data_dictionary_or_table_noise(block):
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

    # Cover-page labeled metadata lines ("Authors: ...", "Program: ...", "Year: ...")
    meta_label_lines = sum(
        1 for ln in lines
        if re.match(r"^(?:Title|Authors?|Researchers?|Program|Course|Year|Date|Adviser|Advisor)\s*[:\-]", ln, re.I)
    )
    if meta_label_lines >= 2:
        return True

    return False


def _is_coherent_academic_prose(cleaned: str) -> bool:
    """Validate that an extracted abstract is genuine coherent academic prose, not jumbled words or table dumps."""
    if not cleaned or len(cleaned) < 90:
        return False

    if _is_data_dictionary_or_table_noise(cleaned) or COVER_METADATA_RE.search(cleaned[:500]):
        return False

    words = re.findall(r"[A-Za-z]+", cleaned)
    if len(words) < 15:
        return False

    # Reject text dominated by ALL-CAPS words (tables, headers, schemas)
    all_caps_words = sum(1 for w in words if len(w) >= 2 and w.isupper())
    if (all_caps_words / len(words)) > 0.30:
        return False

    # Reject text with too many non-prose symbols/digits (e.g. code, tabular numbers, URLs)
    prose_chars = len(re.findall(r"[A-Za-z\s,.;:()\'\"\-]", cleaned))
    if (prose_chars / max(1, len(cleaned))) < 0.80:
        return False

    # Check standard English prose function-word ratio
    func_hits = sum(1 for w in words if w.lower() in PROSE_FUNCTION_WORDS)
    if (func_hits / len(words)) < 0.14:
        return False

    # Count real sentence endings (excluding common abbreviations like "et al.", "Fig.", "Dr.")
    masked = re.sub(r"\b(?:et\s+al|Fig|No|Dr|Mr|Mrs|Ms|St|Sta|Prof|Engr|Inc|Ltd|vs|e\.g|i\.e)\.", "ABBR", cleaned, flags=re.I)
    sentences = re.findall(r"[A-Za-z0-9][.!?](?:\s|$)", masked)
    if len(sentences) < 1:
        return False
    if len(sentences) == 1 and len(cleaned) < 140:
        return False

    return True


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
        # Stop if a numbered database table / data dictionary starts mid-block
        if re.match(r"^(?:\d+\.\s+[A-Z]{2,}(?:_[A-Z0-9]{2,})+|Field\s+Data\s+Type\s+Key)\b", s):
            break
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
      1. Executive Summary / Project Summary / Study Summary
      2. Background of the Study / Project Background / Project Context / Context and Rationale
      3. Introduction (Chapter 1 body)
      4. Rationale / Overview / Statement of the Problem
      5. First substantive academic prose paragraph
    Strictly excludes Table of Contents, List of Figures/Tables, Cover Pages,
    Database Schemas / Data Dictionaries, and jumbled tabular text.
    Returns (abstract_text, abstract_source).
    """
    stop_boundary = (
        r"(?=\n\s*(?:"
        r"Keywords?|Index\s+Terms?|"
        r"CHAPTER\s+[0-9IVX]+\b|"
        r"(?:\d+(?:\.\d+)?\s+)?(?:INTRODUCTION|BACKGROUND\s+OF\s+THE\s+STUDY|STATEMENT\s+OF\s+THE\s+PROBLEM|"
        r"OBJECTIVES\s+OF\s+THE\s+STUDY|SIGNIFICANCE\s+OF\s+THE\s+STUDY|"
        r"SCOPE\s+AND\s+(?:LIMITATION|DELIMITATION)|THEORETICAL\s+FRAMEWORK|"
        r"CONCEPTUAL\s+FRAMEWORK|DEFINITION\s+OF\s+TERMS|REVIEW\s+OF\s+RELATED\s+LITERATURE|"
        r"METHODOLOGY|DATA\s+DICTIONARY|DATABASE\s+SCHEMA|ENTITY\s+RELATIONSHIP|REFERENCES|BIBLIOGRAPHY)|"
        r"TABLE\s+OF\s+CONTENTS|LIST\s+OF\s+(?:FIGURES|TABLES|APPENDICES|ABBREVIATIONS|ACRONYMS)|"
        r"ACKNOWLEDGMENT|DEDICATION|APPROVAL\s+SHEET"
        r")\b|$)"
    )

    # Note: ABSTRACT heading requires proper capitalization (ABSTRACT or Abstract, never lowercase "abstract" table cell)
    section_candidates: List[Tuple[str, str, int]] = [
        ("abstract", r"(?:^|\n)[ \t]*(?:(?:[0-9IVX]+\.\s*)?(?:ABSTRACT|Abstract))[ \t]*(?:[:\-\u2014][ \t]*|\n+)(.+?)" + stop_boundary, re.S),
        ("summary", r"(?:^|\n)[ \t]*(?:(?:[0-9IVX]+\.\s*)?(?:EXECUTIVE\s+SUMMARY|Executive\s+Summary|PROJECT\s+SUMMARY|Project\s+Summary|STUDY\s+SUMMARY|Study\s+Summary))[ \t]*(?:[:\-\u2014][ \t]*|\n+)(.+?)" + stop_boundary, re.S),
        ("background", r"(?:^|\n)[ \t]*(?:(?:\d+(?:\.\d+)?\s+)?(?:BACKGROUND\s+OF\s+THE\s+STUDY|PROJECT\s+BACKGROUND|CONTEXT\s+AND\s+RATIONALE|PROJECT\s+CONTEXT))[ \t]*(?:[:\-\u2014][ \t]*|\n+)(.+?)" + stop_boundary, re.I | re.S),
        ("introduction", r"(?:^|\n)[ \t]*(?:(?:\d+(?:\.\d+)?\s+)?(?:INTRODUCTION|Introduction))[ \t]*(?:[:\-\u2014][ \t]*|\n+)(.+?)" + stop_boundary, re.S),
        ("rationale", r"(?:^|\n)[ \t]*(?:(?:\d+(?:\.\d+)?\s+)?(?:RATIONALE|OVERVIEW\s+OF\s+THE\s+STUDY|PROJECT\s+OVERVIEW|STATEMENT\s+OF\s+THE\s+PROBLEM))[ \t]*(?:[:\-\u2014][ \t]*|\n+)(.+?)" + stop_boundary, re.I | re.S),
    ]

    # Prefer matches in the first half of the document (front matter / Chapter 1) before later pages
    front_cutoff = max(12000, int(len(text) * 0.55))
    search_windows = [text[:front_cutoff], text] if len(text) > front_cutoff else [text]

    for window in search_windows:
        for source_key, pattern, flags in section_candidates:
            for m in re.finditer(pattern, window, flags):
                raw_block = m.group(1).strip()
                if _is_frontmatter_or_toc_noise(raw_block):
                    continue
                cleaned = _clean_abstract_text(raw_block)
                if _is_coherent_academic_prose(cleaned):
                    return cleaned, source_key

    # Final intelligent prose fallback: pick first genuine academic prose paragraphs
    paras = [p.strip() for p in re.split(r"\n\s*\n", text[:front_cutoff]) if len(p.strip()) >= 120]
    collected: List[str] = []
    for p in paras:
        if _is_frontmatter_or_toc_noise(p):
            continue
        cleaned_p = _clean_abstract_text(p)
        if _is_coherent_academic_prose(cleaned_p):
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
                    if re.search(rf"\b{re.escape(code)}\b", prog_val, re.I) or any(
                        re.search(rf"\b{re.escape(a)}\b", prog_val, re.I) for a in aliases
                    ):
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
            if re.search(rf"\b{re.escape(code.lower())}\b", early) or any(
                re.search(rf"\b{re.escape(a)}\b", early) for a in aliases
            ):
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

    truncated_text = final_text[:MAX_TEXT_CHARS]
    return {
        "ok": True,
        "extraction_method": extraction_method,
        "ocr_used": ocr_used,
        "page_count": len(pages),
        "char_count": len(truncated_text),
        "needs_manual_fallback": len(metadata["missing_fields"]) > 0 or extraction_method == "none",
        "metadata": metadata,
        "text": truncated_text,
    }


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Usage: pdf_ocr_extract.py <pdf_path>"}))
        sys.exit(1)

    result = process_pdf(sys.argv[1])
    print(json.dumps(result, ensure_ascii=False))