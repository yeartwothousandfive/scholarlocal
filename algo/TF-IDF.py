"""
ScholarLocal - Graduated Full-Document TF-IDF + Cosine Similarity (pure Python, no libraries needed)

Mirrors includes/tfidf.php in the ScholarLocal PHP repository:
  Field TF Weights: Title 4.0x, Authors 2.5x, Keywords 2.5x, Abstract 1.5x, Program 1.0x, Body 1.0x
  TF     = (weighted token count in document) / (total weighted tokens in document)
  IDF    = ln((N + 1) / (df + 1)) + 1        N  = number of studies
                                             df = number of studies that contain the token
  Weight = TF * IDF
  Cosine = (A . B) / (|A| * |B|)             1.0 = very similar, 0.0 = nothing in common
"""

import argparse
import math
import re
import unicodedata
from dataclasses import dataclass, field


@dataclass
class Study:
    id: str
    title: str
    abstract: str = ""
    authors: str = ""
    program: str = ""
    keywords: list = field(default_factory=list)
    extracted_text: str = ""


BASE_STOP_WORDS = {
    "a", "an", "and", "are", "as", "at", "be", "by", "for", "from",
    "has", "have", "in", "into", "is", "it", "its", "of", "on", "or",
    "that", "the", "their", "this", "to", "using", "was", "were", "with",
}

DOMAIN_STOP_WORDS = {
    "study", "research", "system", "based", "pup", "itech", "philippines",
}

STOP_WORDS = BASE_STOP_WORDS | DOMAIN_STOP_WORDS

FIELD_TF_WEIGHTS = {
    "title": 4.0,
    "authors": 2.5,
    "keywords": 2.5,
    "abstract": 1.5,
    "program": 1.0,
    "extracted_text": 1.0,
}


def normalize_token(token: str) -> str:
    """Lightweight stemming matching includes/tfidf.php."""
    if len(token) > 5 and token.endswith("ies"):
        return token[:-3] + "y"
    if len(token) > 5 and token.endswith("ing"):
        return token[:-3]
    if len(token) > 4 and token.endswith("ed"):
        return token[:-2]
    if len(token) > 4 and token.endswith("es"):
        return token[:-2]
    if len(token) > 3 and token.endswith("s") and not token.endswith("ss"):
        return token[:-1]
    return token


def fold_ascii(text: str) -> str:
    text = unicodedata.normalize("NFKD", text).lower()
    return re.sub(r"[\u0300-\u036f]", "", text)


def tokenize(text: str, include_bigrams: bool = True, use_domain_stopwords: bool = True) -> list:
    words = re.split(r"[^a-z0-9]+", fold_ascii(text))
    stop_set = STOP_WORDS if use_domain_stopwords else BASE_STOP_WORDS
    unigrams = [
        normalize_token(w)
        for w in words
        if len(w) > 1 and w not in stop_set
    ]
    if not include_bigrams or len(unigrams) < 2:
        return unigrams
    bigrams = [f"{unigrams[i]}_{unigrams[i + 1]}" for i in range(len(unigrams) - 1)]
    return unigrams + bigrams


def document_weighted_tf(study: Study, use_domain_stopwords: bool = True) -> dict:
    """Compute per-field weighted TF matching includes/tfidf.php."""
    fields = {
        "title": study.title,
        "authors": study.authors,
        "keywords": " ".join(study.keywords),
        "abstract": study.abstract,
        "program": study.program,
        "extracted_text": study.extracted_text,
    }
    weighted_counts = {}
    total_weight = 0.0
    for name, text in fields.items():
        if not text.strip():
            continue
        w = FIELD_TF_WEIGHTS[name]
        for tok in tokenize(text, include_bigrams=True, use_domain_stopwords=use_domain_stopwords):
            weighted_counts[tok] = weighted_counts.get(tok, 0.0) + w
            total_weight += w
    if total_weight <= 0:
        return {}
    return {tok: val / total_weight for tok, val in weighted_counts.items()}


def build_idf(tf_maps: list) -> dict:
    n = len(tf_maps)
    document_frequency = {}
    for tf_map in tf_maps:
        for token in tf_map.keys():
            document_frequency[token] = document_frequency.get(token, 0) + 1
    return {
        token: math.log((n + 1) / (df + 1)) + 1
        for token, df in document_frequency.items()
    }


def vectorize_tf(tf_map: dict, idf: dict) -> dict:
    return {tok: tf_val * idf[tok] for tok, tf_val in tf_map.items() if tok in idf}


def vectorize_tokens(tokens: list, idf: dict) -> dict:
    counts = {}
    for tok in tokens:
        counts[tok] = counts.get(tok, 0) + 1
    length = max(len(tokens), 1)
    return {tok: (cnt / length) * idf[tok] for tok, cnt in counts.items() if tok in idf}


def cosine_similarity(left: dict, right: dict) -> float:
    dot_product = sum(value * right.get(token, 0.0) for token, value in left.items())
    left_magnitude = math.sqrt(sum(v * v for v in left.values()))
    right_magnitude = math.sqrt(sum(v * v for v in right.values()))
    if left_magnitude == 0 or right_magnitude == 0:
        return 0.0
    return dot_product / (left_magnitude * right_magnitude)


def phrase_boost(study: Study, query: str) -> float:
    q = fold_ascii(re.sub(r"\s+", " ", query).strip())
    if not q:
        return 0.0
    words = [w for w in re.split(r"[^a-z0-9]+", q) if len(w) >= 2]
    f_title = fold_ascii(study.title)
    f_ak = fold_ascii(f"{study.authors} {' '.join(study.keywords)}")
    f_abs = fold_ascii(study.abstract)
    f_meta = f"{f_title} {f_ak} {f_abs}"
    f_body = fold_ascii(study.extracted_text)

    if q in f_title:
        return 0.40
    if q in f_ak:
        return 0.32
    if q in f_abs:
        return 0.24
    meta_hits = sum(1 for w in words if w in f_meta)
    body_hits = sum(1 for w in words if w in f_body) if f_body else 0
    if len(words) >= 2 and meta_hits == len(words):
        return 0.18
    if f_body and q in f_body:
        return 0.16
    if words and body_hits == len(words):
        return 0.10
    if body_hits > 0 and meta_hits == 0:
        return round(0.06 * (body_hits / max(1, len(words))), 4)
    return 0.0


def build_vectors(studies: list, use_domain_stopwords: bool = True):
    tf_maps = [document_weighted_tf(s, use_domain_stopwords=use_domain_stopwords) for s in studies]
    idf = build_idf(tf_maps)
    return idf, [vectorize_tf(tf_map, idf) for tf_map in tf_maps]


def rank_studies(studies: list, query: str) -> list:
    if not query.strip() or not studies:
        return []

    use_domain = True
    query_tokens = tokenize(query, include_bigrams=True, use_domain_stopwords=True)
    if not query_tokens:
        use_domain = False
        query_tokens = tokenize(query, include_bigrams=True, use_domain_stopwords=False)

    idf, vectors = build_vectors(studies, use_domain_stopwords=use_domain)
    query_vector = vectorize_tokens(query_tokens, idf) if query_tokens else {}

    results = []
    for study, vector in zip(studies, vectors):
        cos = cosine_similarity(query_vector, vector) if query_vector else 0.0
        score = min(1.0, cos + phrase_boost(study, query))
        if score > 0:
            results.append((study.id, round(score, 4)))
    return sorted(results, key=lambda r: r[1], reverse=True)


def build_related_study_index(studies: list, limit: int = 3) -> dict:
    _, vectors = build_vectors(studies)
    index = {}
    for i, study in enumerate(studies):
        scored = [
            (other.id, cosine_similarity(vectors[i], vectors[j]))
            for j, other in enumerate(studies)
            if i != j
        ]
        scored = [r for r in scored if r[1] > 0]
        index[study.id] = sorted(scored, key=lambda r: r[1], reverse=True)[:limit]
    return index


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="ScholarLocal TF-IDF + Cosine Similarity demo")
    parser.add_argument("--query", "-q", type=str, default=None, help="Search query (non-interactive)")
    args = parser.parse_args()

    studies = [
        Study("1", "Barangay Health Awareness Web System",
              "A web system that shares health information for residents.",
              "Dela Cruz, Juan", "DIT", ["health", "web", "barangay"]),
        Study("2", "Inventory Management System for a Small Store",
              "Tracks stock, sales and suppliers using a database.",
              "Santos, Maria", "DIT", ["inventory", "sales"],
              extracted_text="This chapter cites the prior barangay health work by Dela Cruz, Juan."),
        Study("3", "Mobile Health Monitoring App",
              "An Android app that records daily health data of patients.",
              "Reyes, Angela", "DIT", ["health", "mobile", "android"]),
    ]
    titles = {s.id: s.title for s in studies}

    query = args.query.strip() if args.query is not None else (input("Search: ").strip() or "Dela Cruz")
    print(f"\nResults for '{query}':")
    for study_id, score in rank_studies(studies, query):
        print(f"  {score:.4f}  {titles[study_id]}")