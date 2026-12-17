<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/tfidf.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';

header('Content-Type: application/json; charset=utf-8');

$tStart = microtime(true);
$user = current_user();
if (!$user && !is_setting_enabled('public_repository_access', true)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.', 'results' => []]);
    exit;
}

enforce_rate_limit('api_search', 60, 60, $user, true);

$query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 200, 'UTF-8');
if (mb_strlen($query, 'UTF-8') < 2) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Enter at least two characters to search.', 'results' => []]);
    exit;
}

$programFilter = trim((string) ($_GET['program'] ?? ''));
if ($programFilter !== '' && !array_key_exists($programFilter, ITECH_PROGRAMS)) {
    $programFilter = '';
}
$yearFilter = (int) ($_GET['year'] ?? 0);

$pdo = get_db();
$sql = "SELECT id, slug, title, authors, year, program, file_status, view_count FROM studies WHERE review_status = 'approved'";
$params = [];
if ($programFilter !== '') {
    $sql .= ' AND program = ?';
    $params[] = $programFilter;
}
if ($yearFilter > 0) {
    $sql .= ' AND year = ?';
    $params[] = $yearFilter;
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$candidates = $stmt->fetchAll();

$candidateIds = ($programFilter !== '' || $yearFilter > 0)
    ? array_map(static fn(array $s): int => (int) $s['id'], $candidates)
    : null;

$ranked = tfidf_rank_studies_indexed($pdo, $query, $candidateIds);

$byId = [];
foreach ($candidates as $s) {
    $byId[(string) $s['id']] = $s;
}

$enriched = [];
foreach ($ranked as $match) {
    $key = (string) $match['id'];
    if (!isset($byId[$key])) {
        continue;
    }
    $s = $byId[$key];
    $enriched[] = [
        'id'            => (int) $s['id'],
        'slug'          => (string) $s['slug'],
        'title'         => (string) $s['title'],
        'authors'       => (string) $s['authors'],
        'year'          => (int) $s['year'],
        'program'       => (string) $s['program'],
        'file_status'   => (string) $s['file_status'],
        'view_count'    => (int) $s['view_count'],
        'url'           => url('study.php?id=' . (int) $s['id']),
        'score'         => $match['score'],
        'match_source'  => $match['match_source'] ?? 'metadata',
        'match_snippet' => $match['match_snippet'] ?? '',
    ];
}

echo json_encode([
    'ok'         => true,
    'query'      => $query,
    'count'      => count($enriched),
    'latency_ms' => round((microtime(true) - $tStart) * 1000, 2),
    'results'    => $enriched,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);