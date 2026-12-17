<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/tfidf.php';
require_once __DIR__ . '/includes/rate_limit.php';

$user = current_user();
if (!$user && !is_setting_enabled('public_repository_access', true)) {
    header('Location: ' . url('login.php?next=' . urlencode('browse.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''))));
    exit;
}

$pdo = get_db();

$query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 200, 'UTF-8');
if ($query !== '' && mb_strlen($query, 'UTF-8') < 2) {
    $query = '';
}
if ($query !== '') {
    enforce_rate_limit('browse_search', 60, 60, $user, false);
}
$authorFilter = mb_substr(trim((string) ($_GET['author'] ?? '')), 0, 120, 'UTF-8');
$sort = (string) ($_GET['sort'] ?? 'relevance');
if (!in_array($sort, ['relevance', 'newest', 'views'], true)) {
    $sort = 'relevance';
}

$selectedYears = [];
if (!empty($_GET['year']) && is_string($_GET['year'])) {
    $rawYear = trim((string) $_GET['year']);
    $selectedYears[] = (ctype_digit($rawYear) && (int) $rawYear <= 2021) ? '2021-earlier' : $rawYear;
}
if (!empty($_GET['years']) && is_array($_GET['years'])) {
    foreach ($_GET['years'] as $y) {
        $rawY = trim((string) $y);
        $selectedYears[] = (ctype_digit($rawY) && (int) $rawY <= 2021) ? '2021-earlier' : $rawY;
    }
}
$selectedYears = array_values(array_unique(array_filter($selectedYears)));

$selectedPrograms = [];
if (!empty($_GET['program']) && is_string($_GET['program'])) {
    $selectedPrograms[] = (string) $_GET['program'];
}
if (!empty($_GET['programs']) && is_array($_GET['programs'])) {
    foreach ($_GET['programs'] as $p) {
        $selectedPrograms[] = (string) $p;
    }
}
$selectedPrograms = array_values(array_unique(array_filter($selectedPrograms)));

$allStudies = $pdo->query("SELECT id, slug, title, authors, year, department, program, abstract, keywords, file_status, review_status, view_count FROM studies WHERE review_status = 'approved' ORDER BY year DESC, id DESC")->fetchAll();

// Build dynamic year filter list from DB (2022+ individually, plus 2021 & earlier)
$yearOptions = [];
$dbYears = array_unique(array_map(static fn(array $s): int => (int) $s['year'], $allStudies));
rsort($dbYears);
foreach ($dbYears as $dy) {
    if ($dy >= 2022) {
        $yearOptions[(string) $dy] = (string) $dy;
    }
}
if (empty($yearOptions)) {
    $curYear = (int) date('Y');
    for ($y = $curYear; $y >= 2022; $y--) {
        $yearOptions[(string) $y] = (string) $y;
    }
}
$yearOptions['2021-earlier'] = '2021 & earlier';

// Apply metadata filters
$filtered = array_values(array_filter($allStudies, static function (array $s) use ($selectedYears, $selectedPrograms, $authorFilter): bool {
    if (!empty($selectedYears)) {
        $matchYear = false;
        foreach ($selectedYears as $y) {
            if ($y === '2021-earlier' && (int) $s['year'] <= 2021) {
                $matchYear = true;
            } elseif ((string) $s['year'] === $y) {
                $matchYear = true;
            }
        }
        if (!$matchYear) {
            return false;
        }
    }
    if (!empty($selectedPrograms) && !in_array($s['program'], $selectedPrograms, true)) {
        return false;
    }
    if ($authorFilter !== '') {
        $foldedAuthors = tfidf_fold_ascii((string) $s['authors']);
        $foldedFilter = tfidf_fold_ascii($authorFilter);
        if ($foldedFilter !== '' && !str_contains($foldedAuthors, $foldedFilter)) {
            return false;
        }
    }
    return true;
}));

// Apply Full-Document TF-IDF + Cosine Similarity + Full-Text Phrase/Name Matching
$scoreById = [];
$matchInfoById = [];
if ($query !== '') {
    $hasActiveFilters = !empty($selectedYears) || !empty($selectedPrograms) || $authorFilter !== '';
    $candidateIds = $hasActiveFilters
        ? array_map(static fn(array $s): int => (int) $s['id'], $filtered)
        : null;
    $ranked = tfidf_rank_studies_indexed($pdo, $query, $candidateIds);
    $byId = [];
    foreach ($filtered as $s) {
        $byId[(string) $s['id']] = $s;
    }
    $visibleStudies = [];
    foreach ($ranked as $match) {
        $idKey = (string) $match['id'];
        if (isset($byId[$idKey])) {
            $scoreById[$idKey] = $match['score'];
            $matchInfoById[$idKey] = [
                'source'  => (string) ($match['match_source'] ?? 'metadata'),
                'snippet' => (string) ($match['match_snippet'] ?? ''),
            ];
            $visibleStudies[] = $byId[$idKey];
        }
    }
} else {
    $visibleStudies = $filtered;
}

if ($sort === 'newest') {
    usort($visibleStudies, static fn(array $a, array $b): int => ((int) $b['year'] <=> (int) $a['year']) ?: ((int) $b['id'] <=> (int) $a['id']));
} elseif ($sort === 'views') {
    usort($visibleStudies, static fn(array $a, array $b): int => ((int) $b['view_count'] <=> (int) $a['view_count']) ?: ((int) $b['year'] <=> (int) $a['year']));
}

$clearAuthorParams = [];
if ($query !== '') {
    $clearAuthorParams['q'] = $query;
}
if (!empty($selectedYears)) {
    $clearAuthorParams['years'] = $selectedYears;
}
if (!empty($selectedPrograms)) {
    $clearAuthorParams['programs'] = $selectedPrograms;
}
if ($sort !== 'relevance') {
    $clearAuthorParams['sort'] = $sort;
}
$clearAuthorUrl = url('browse.php' . (!empty($clearAuthorParams) ? '?' . http_build_query($clearAuthorParams) : ''));

$activeFilterCount = count($selectedYears) + count($selectedPrograms);

/**
 * Safely highlights matched query terms without corrupting HTML entities (e.g. &amp;).
 * Splits raw text first, then HTML-escapes every matched and unmatched segment.
 */
function highlight_snippet_html(string $snippet, string $query): string
{
    $words = array_values(array_unique(array_filter(
        preg_split('/[^\p{L}\p{N}]+/u', trim($query)) ?: [],
        static fn(string $w): bool => mb_strlen($w, 'UTF-8') >= 2
    )));
    if (empty($words)) {
        return e($snippet);
    }
    usort($words, static fn(string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    $words = array_slice($words, 0, 12);
    $patterns = array_map(static fn(string $w): string => preg_quote($w, '/'), $words);
    $regex = '/((?<![\p{L}\p{N}])(?:' . implode('|', $patterns) . ')(?![\p{L}\p{N}]))/iu';
    $parts = preg_split($regex, $snippet, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return e($snippet);
    }
    $html = '';
    foreach ($parts as $idx => $part) {
        $html .= ($idx % 2 === 1) ? ('<mark>' . e($part) . '</mark>') : e($part);
    }
    return $html;
}

$pageTitle = ($query !== '' ? "Results for \"$query\" · " : 'Browse Studies · ') . APP_NAME;
$activeNav = 'browse';
require __DIR__ . '/includes/header.php';
?>
<main class="page-main" id="main-content">
    <section class="page-banner">
        <div class="content-wrap">
            <p class="eyebrow">PUP ITECH REPOSITORY</p>
            <h1>Search the collection</h1>
            <form class="compact-search" action="<?= e(url('browse.php')) ?>" method="get">
                <?php foreach ($selectedYears as $y): ?><input type="hidden" name="years[]" value="<?= e($y) ?>"><?php endforeach; ?>
                <?php foreach ($selectedPrograms as $p): ?><input type="hidden" name="programs[]" value="<?= e($p) ?>"><?php endforeach; ?>
                <?php if ($authorFilter !== ''): ?><input type="hidden" name="author" value="<?= e($authorFilter) ?>"><?php endif; ?>
                <input type="hidden" name="sort" value="<?= e($sort) ?>">
                <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                <input name="q" type="search" value="<?= e($query) ?>" placeholder="Search titles, authors, names, or text inside full PDFs" aria-label="Search repository">
                <button type="submit">Search</button>
            </form>
        </div>
    </section>

    <div class="content-wrap results-layout">
        <div class="mobile-filter-bar">
            <button type="button" class="outline-button mobile-filter-toggle" id="mobileFilterToggle" aria-expanded="false" aria-controls="filterSidebar">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
                Filters<?= $activeFilterCount > 0 ? ' (' . $activeFilterCount . ')' : '' ?>
            </button>
            <?php if ($activeFilterCount > 0 || $query !== '' || $authorFilter !== ''): ?>
                <a class="mobile-filter-clear" href="<?= e(url('browse.php')) ?>">Reset all</a>
            <?php endif; ?>
        </div>

        <aside class="filter-sidebar" id="filterSidebar">
            <form id="browseFilterForm" action="<?= e(url('browse.php')) ?>" method="get">
                <?php if ($query !== ''): ?>
                    <input type="hidden" name="q" value="<?= e($query) ?>">
                <?php endif; ?>
                <?php if ($authorFilter !== ''): ?>
                    <input type="hidden" name="author" value="<?= e($authorFilter) ?>">
                <?php endif; ?>
                <input type="hidden" name="sort" value="<?= e($sort) ?>">

                <div class="filter-title">
                    <strong>Filter results</strong>
                    <a href="<?= e(url('browse.php')) ?>">Clear all</a>
                </div>

                <fieldset>
                    <legend>Publication year</legend>
                    <?php foreach ($yearOptions as $val => $label): ?>
                        <?php $valStr = (string) $val; ?>
                        <label>
                            <input type="checkbox" name="years[]" value="<?= e($valStr) ?>" <?= in_array($valStr, $selectedYears, true) ? 'checked' : '' ?>>
                            <span><?= e($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>

                <fieldset>
                    <legend>Diploma program</legend>
                    <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                        <label>
                            <input type="checkbox" name="programs[]" value="<?= e($code) ?>" <?= in_array($code, $selectedPrograms, true) ? 'checked' : '' ?>>
                            <span><?= e($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            </form>
        </aside>

        <section class="results-list">
            <div class="results-summary">
                <div>
                    <p class="breadcrumb"><a href="<?= e(url('index.php')) ?>">Home</a> <span>/</span> Search results</p>
                    <h2><?= $query !== '' ? 'Results for “' . e($query) . '”' : 'All research studies' ?></h2>
                    <span>
                        <?= count($visibleStudies) ?> <?= count($visibleStudies) === 1 ? 'study' : 'studies' ?>
                        <?= $query !== '' ? 'ranked by full-document TF-IDF cosine similarity' : 'in the approved archive' ?>
                    </span>
                    <?php if ($authorFilter !== ''): ?>
                        <div class="active-filter-bar">
                            <span>Author: <strong><?= e($authorFilter) ?></strong></span>
                            <a href="<?= e($clearAuthorUrl) ?>">&times; Remove</a>
                        </div>
                    <?php endif; ?>
                </div>
                <form class="sort-select" action="<?= e(url('browse.php')) ?>" method="get">
                    <?php if ($query !== ''): ?><input type="hidden" name="q" value="<?= e($query) ?>"><?php endif; ?>
                    <?php if ($authorFilter !== ''): ?><input type="hidden" name="author" value="<?= e($authorFilter) ?>"><?php endif; ?>
                    <?php foreach ($selectedYears as $y): ?><input type="hidden" name="years[]" value="<?= e($y) ?>"><?php endforeach; ?>
                    <?php foreach ($selectedPrograms as $p): ?><input type="hidden" name="programs[]" value="<?= e($p) ?>"><?php endforeach; ?>
                    <label>
                        Sort by
                        <select name="sort" data-auto-submit="1">
                            <option value="relevance" <?= $sort === 'relevance' ? 'selected' : '' ?>>Most relevant</option>
                            <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
                            <option value="views" <?= $sort === 'views' ? 'selected' : '' ?>>Most viewed</option>
                        </select>
                    </label>
                </form>
            </div>

            <?php if (empty($visibleStudies)): ?>
                <div class="search-empty">
                    <svg aria-hidden="true" width="27" height="27" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                    <strong>No matching studies found</strong>
                    <span>Try broader keywords, a name mentioned in a study, fewer filters, or a different research topic.</span>
                </div>
            <?php else: ?>
                <?php foreach ($visibleStudies as $study): ?>
                    <?php
                    $idKey = (string) $study['id'];
                    $matchInfo = $matchInfoById[$idKey] ?? null;
                    ?>
                    <article class="result-card">
                        <div class="result-meta">
                            <span><?= e(ITECH_PROGRAMS[$study['program']] ?? $study['program']) ?></span>
                            <span class="year-badge"><?= (int) $study['year'] ?></span>
                            <?php if ($matchInfo && $matchInfo['source'] === 'full_text'): ?>
                                <span class="fulltext-badge">Matched in full PDF</span>
                            <?php endif; ?>
                            <?php if (isset($scoreById[$idKey])): ?>
                                <span class="similarity-badge"><?= max(1, (int) round($scoreById[$idKey] * 100)) ?>% relevance</span>
                            <?php endif; ?>
                        </div>
                        <h3><?= e($study['title']) ?></h3>
                        <p class="authors">By <?= e($study['authors']) ?></p>
                        <p class="abstract"><?= e($study['abstract']) ?></p>
                        <?php if ($matchInfo && $matchInfo['snippet'] !== ''): ?>
                            <div class="fulltext-snippet">
                                <small>Document excerpt:</small>
                                <p><?= highlight_snippet_html($matchInfo['snippet'], $query) ?></p>
                            </div>
                        <?php endif; ?>
                        <div class="card-footer">
                            <span><?= e($study['department']) ?> &middot; <?= (int) $study['view_count'] ?> views</span>
                            <a class="btn-primary" href="<?= e(url('study.php?id=' . (int) $study['id'])) ?>">
                                View full document
                                <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>
                            </a>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>