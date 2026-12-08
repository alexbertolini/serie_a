<?php
declare(strict_types=1);

if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
}
if (function_exists('mb_internal_encoding')) {
    @mb_internal_encoding('UTF-8');
}

// ============================================================================
// 1. DATABASE CONFIGURATION & SELF-BOOTSTRAP SCHEMA
// ============================================================================
$localConfigPath = __DIR__ . '/config.php';
$config          = is_file($localConfigPath) ? (require $localConfigPath) : [];
if (!is_array($config)) {
    $config = [];
}

$dbHost   = (string)($config['db_host'] ?? 'localhost');
$dbName   = (string)($config['db_name'] ?? 'your_database_name');
$dbUser   = (string)($config['db_user'] ?? 'your_db_user');
$dbPass   = (string)($config['db_pass'] ?? 'your_db_password');
$dbPrefix = (string)($config['db_prefix'] ?? 'sa_');

function sanitizeTablePrefix(string $prefix): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $prefix) ?? '';
    if ($clean !== '' && !str_ends_with($clean, '_')) {
        $clean .= '_';
    }
    return $clean;
}

$tablePrefix = sanitizeTablePrefix($dbPrefix);

$pdo = new PDO(
    "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
    $dbUser,
    $dbPass,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);

function ensureSchema(PDO $pdo, string $prefix): void
{
    $clubsTable = $prefix . 'clubs';
    $progTable  = $prefix . 'progression_points';
    $syncTable  = $prefix . 'sync_state';
    $fkName     = 'fk_' . substr($prefix . 'prog_club', 0, 50);

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `{$clubsTable}` (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(60) NOT NULL UNIQUE,
            short_code CHAR(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `{$progTable}` (
            season VARCHAR(16) NOT NULL,
            club_id INT UNSIGNED NOT NULL,
            matchday TINYINT UNSIGNED NOT NULL,
            cum_points SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season, club_id, matchday),
            CONSTRAINT `{$fkName}` FOREIGN KEY (club_id) REFERENCES `{$clubsTable}`(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `{$syncTable}` (
            source_key VARCHAR(64) PRIMARY KEY,
            loaded TINYINT(1) NOT NULL DEFAULT 0,
            last_synced_at DATETIME DEFAULT NULL,
            notes VARCHAR(255) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

ensureSchema($pdo, $tablePrefix);

$clubsTable = $tablePrefix . 'clubs';
$progTable  = $tablePrefix . 'progression_points';
$syncTable  = $tablePrefix . 'sync_state';

// ============================================================================
// 2. SEASON NAVIGATION & ERA SCORING HELPERS
// ============================================================================
function normalizeSeason(string $rawSeason): string
{
    $trimmed = trim($rawSeason);
    if (preg_match('/^(\d{4})-(\d{4})$/', $trimmed, $m)) {
        $start = (int)$m[1];
        $end   = (int)$m[2];
        if ($end === $start + 1 && $start >= 1929 && $end <= 2100) {
            return sprintf('%04d-%04d', $start, $end);
        }
    }
    return '2026-2027';
}

function shiftSeason(string $season, int $deltaYears): string
{
    [$start] = array_map('intval', explode('-', $season));
    $nextStart = max(1929, min(2099, $start + $deltaYears));
    $nextEnd   = $nextStart + 1;
    return sprintf('%04d-%04d', $nextStart, $nextEnd);
}

function pointsPerWinForSeason(string $season): int
{
    [$start] = array_map('intval', explode('-', $season));
    // Serie A moved from 2 points per win to 3 points per win in 1994-1995
    return $start <= 1993 ? 2 : 3;
}

function seasonWikiPage(string $season): string
{
    return 'Serie_A_' . $season;
}

function seasonSyncKey(string $season): string
{
    return 'wiki_' . str_replace('-', '_', $season);
}

function shortClubCode(string $teamName): string
{
    $letters = preg_replace('/[^[:alpha:]]/u', '', $teamName) ?? $teamName;
    if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
        $prefix = mb_strtoupper(mb_substr($letters, 0, 3, 'UTF-8'), 'UTF-8');
        $len    = mb_strlen($prefix, 'UTF-8');
        return $prefix . str_repeat('X', max(0, 3 - $len));
    }
    $prefix = strtoupper(substr($letters, 0, 3));
    return str_pad($prefix, 3, 'X');
}

function countOrdinalMarkers(string $text): int
{
    if (function_exists('mb_substr_count')) {
        return mb_substr_count($text, 'ª', 'UTF-8');
    }
    return substr_count($text, 'ª');
}

$season       = normalizeSeason((string)($_GET['season'] ?? '2026-2027'));
$prevSeason   = shiftSeason($season, -1);
$nextSeason   = shiftSeason($season, 1);
$wikiPage     = seasonWikiPage($season);
$syncKey      = seasonSyncKey($season);
$pointsPerWin = pointsPerWinForSeason($season);

// ============================================================================
// 3. WIKIPEDIA FETCH (WITH CACHE & 429 COOLDOWN) + PARSER
// ============================================================================
function fetchWikipediaWikitext(string $pageTitle, bool $forceRefresh = false, ?int &$retryAfterSec = null): string
{
    $retryAfterSec = null;
    $cacheDir      = __DIR__ . '/cache';
    $safeName      = preg_replace('/[^a-zA-Z0-9_-]/', '_', $pageTitle) ?? 'wiki';
    $cacheFile     = $cacheDir . '/' . $safeName . '.json';
    $cooldownFile  = $cacheDir . '/' . $safeName . '.cooldown';
    $maxAgeSec     = 1800;
    $cooldownSec   = 15 * 60;

    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }

    if (!$forceRefresh && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $maxAgeSec) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (!empty($cached['wikitext']) && is_string($cached['wikitext'])) {
            return $cached['wikitext'];
        }
    }

    if (is_file($cooldownFile) && (time() - filemtime($cooldownFile)) < $cooldownSec) {
        $remaining = max(1, $cooldownSec - (time() - filemtime($cooldownFile)));
        if (is_file($cacheFile)) {
            $fallback = json_decode((string)file_get_contents($cacheFile), true);
            if (!empty($fallback['wikitext']) && is_string($fallback['wikitext'])) {
                return $fallback['wikitext'];
            }
        }
        $retryAfterSec = $remaining;
        throw new RuntimeException("In pausa dopo HTTP 429; riprova tra circa {$remaining} secondi.");
    }

    $url = 'https://it.wikipedia.org/w/api.php?' . http_build_query([
        'action' => 'parse',
        'page'   => $pageTitle,
        'prop'   => 'wikitext',
        'format' => 'json',
        'utf8'   => 1,
    ]);

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Estensione cURL PHP non disponibile.');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
        ],
        CURLOPT_USERAGENT      => 'SerieATracker/1.11 (https://github.com; contact@example.com)',
    ]);
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $code !== 200) {
        if ($code === 429) {
            @file_put_contents($cooldownFile, (string)time(), LOCK_EX);
            $retryAfterSec = $cooldownSec;
        }
        if (is_file($cacheFile)) {
            $fallback = json_decode((string)file_get_contents($cacheFile), true);
            if (!empty($fallback['wikitext']) && is_string($fallback['wikitext'])) {
                return $fallback['wikitext'];
            }
        }
        if ($code === 429) {
            throw new RuntimeException("In pausa dopo HTTP 429; riprova tra circa {$cooldownSec} secondi.");
        }
        throw new RuntimeException("Wikipedia API error (HTTP {$code}): {$err}");
    }

    @unlink($cooldownFile);

    $data     = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $wikitext = $data['parse']['wikitext']['*'] ?? '';
    if (!is_string($wikitext) || $wikitext === '') {
        throw new RuntimeException('Empty wikitext returned from Wikipedia.');
    }

    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents(
            $cacheFile,
            json_encode(['fetched_at' => time(), 'wikitext' => $wikitext], JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }

    return $wikitext;
}

function cleanWikiCell(string $cell): string
{
    $cell = preg_replace('/<!--.*?-->/s', '', $cell) ?? $cell;
    $cell = strip_tags($cell);
    $cell = preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]+)\]\]/', '$1', $cell) ?? $cell;

    // Extract value from templates like {{Abbr|23|15 punti di penalizzazione}}
    $cell = preg_replace('/\{\{\s*[Aa]bbr\s*\|([^|}]+)\|[^}]*\}\}/', '$1', $cell) ?? $cell;

    for ($i = 0; $i < 3; $i++) {
        $cell = preg_replace('/\{\{[^{}]*\}\}/', '', $cell) ?? $cell;
    }

    // Ignore postponed match markers like "*"
    $cell = str_replace(["'''", "''", '*'], '', $cell);
    return trim(preg_replace('/\s+/u', ' ', $cell) ?? $cell);
}

function stripLeadingWikiAttrs(string $content): string
{
    $content = trim($content);
    if (preg_match('/^(?:[a-zA-Z0-9_-]+\s*=\s*"[^"]*"|\s)+\|\s*(.*)$/s', $content, $m)) {
        return trim($m[1]);
    }
    return $content;
}

function isInvalidTeamHeaderName(string $name): bool
{
    if ($name === '' || str_contains($name, '!!')) {
        return true;
    }
    if (preg_match('/^\d+ª(?:\s*!|\s+\d+ª)/u', $name) || preg_match('/^\d+ª?$/u', $name)) {
        return true;
    }
    if (countOrdinalMarkers($name) >= 2) {
        return true;
    }
    return false;
}

function purgeBogusHeaderTeams(PDO $pdo, string $clubsTable, string $progTable): void
{
    $rows    = $pdo->query("SELECT id, name FROM `{$clubsTable}`")->fetchAll();
    $delProg = $pdo->prepare("DELETE FROM `{$progTable}` WHERE club_id = :id");
    $delClub = $pdo->prepare("DELETE FROM `{$clubsTable}` WHERE id = :id");

    foreach ($rows as $r) {
        $name = (string)$r['name'];
        if (isInvalidTeamHeaderName($name) || str_contains($name, '!!')) {
            $id = (int)$r['id'];
            $delProg->execute([':id' => $id]);
            $delClub->execute([':id' => $id]);
        }
    }
}

function importClassificaInDivenireFromWiki(
    PDO $pdo,
    string $clubsTable,
    string $progTable,
    string $season,
    string $wikitext
): int {
    $pos = stripos($wikitext, 'Classifica in divenire');
    if ($pos === false) {
        throw new RuntimeException('Sezione "Classifica in divenire" non trovata nel wikitext.');
    }
    $section = substr($wikitext, $pos);

    if (!preg_match('/^\{\|.*?^\|\}/ms', $section, $tableMatch)) {
        throw new RuntimeException('Tabella wikitext per "Classifica in divenire" non trovata.');
    }
    $tableWiki = $tableMatch[0];

    $selectClub = $pdo->prepare("SELECT id FROM `{$clubsTable}` WHERE name = :name LIMIT 1");
    $insertClub = $pdo->prepare("INSERT IGNORE INTO `{$clubsTable}` (name, short_code) VALUES (:name, :code)");
    $upsertPts  = $pdo->prepare(
        "INSERT INTO `{$progTable}` (season, club_id, matchday, cum_points)
         VALUES (:season, :club_id, :matchday, :cum_points)
         ON DUPLICATE KEY UPDATE cum_points = VALUES(cum_points)"
    );

    $updatedClubs  = 0;
    $lines         = preg_split('/\R/', $tableWiki) ?: [];
    $currentClubId = null;
    $currentMd     = 1;

    $flushPoints = static function (array $rawCells) use ($season, &$currentClubId, &$currentMd, $upsertPts): void {
        if ($currentClubId === null) {
            return;
        }
        foreach ($rawCells as $cell) {
            if ($currentMd > 38) {
                break;
            }
            $cleanVal = cleanWikiCell($cell);
            if ($cleanVal !== '' && preg_match('/\d+/', $cleanVal, $numMatch)) {
                $upsertPts->execute([
                    ':season'     => $season,
                    ':club_id'    => $currentClubId,
                    ':matchday'   => $currentMd,
                    ':cum_points' => (int)$numMatch[0],
                ]);
            }
            $currentMd++;
        }
    };

    $pdo->beginTransaction();
    try {
        purgeBogusHeaderTeams($pdo, $clubsTable, $progTable);

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '{|') || str_starts_with($trimmed, '|-')) {
                continue;
            }
            if (str_starts_with($trimmed, '|}')) {
                break;
            }

            if (str_starts_with($trimmed, '!') && !str_starts_with($trimmed, '!!')) {
                $afterBang = ltrim(substr($trimmed, 1));
                if (
                    $afterBang === '' ||
                    preg_match('/^(?:rowspan|colspan)\s*=/i', $afterBang) ||
                    stripos($afterBang, 'zwsp') !== false
                ) {
                    $currentClubId = null;
                    continue;
                }

                $inlinePts = null;
                $pipePos   = strpos($afterBang, '|');
                if ($pipePos !== false) {
                    $leftPart  = substr($afterBang, 0, $pipePos);
                    $rightPart = substr($afterBang, $pipePos + 1);

                    if (preg_match('/^[a-zA-Z0-9_-]+\s*=\s*"[^"]*"\s*$/', trim($leftPart))) {
                        $secondPipe = strpos($rightPart, '|');
                        if ($secondPipe !== false) {
                            $teamRaw   = substr($rightPart, 0, $secondPipe);
                            $inlinePts = substr($rightPart, $secondPipe + 1);
                        } else {
                            $teamRaw = $rightPart;
                        }
                    } else {
                        $teamRaw   = $leftPart;
                        $inlinePts = $rightPart;
                    }
                } else {
                    $teamRaw = $afterBang;
                }

                $teamName = cleanWikiCell(stripLeadingWikiAttrs($teamRaw));
                if (isInvalidTeamHeaderName($teamName)) {
                    $currentClubId = null;
                    continue;
                }

                $selectClub->execute([':name' => $teamName]);
                $clubId = $selectClub->fetchColumn();

                if ($clubId === false) {
                    $insertClub->execute([
                        ':name' => $teamName,
                        ':code' => shortClubCode($teamName),
                    ]);
                    $selectClub->execute([':name' => $teamName]);
                    $clubId = $selectClub->fetchColumn();
                }

                if ($clubId === false) {
                    $currentClubId = null;
                    continue;
                }

                $currentClubId = (int)$clubId;
                $currentMd     = 1;
                $updatedClubs++;

                if ($inlinePts !== null && trim($inlinePts) !== '') {
                    $flushPoints(explode('||', stripLeadingWikiAttrs($inlinePts)));
                }
                continue;
            }

            if ($currentClubId !== null && (str_starts_with($trimmed, '|') || str_starts_with($trimmed, '!!'))) {
                $cellBody = stripLeadingWikiAttrs(ltrim($trimmed, '!|'));
                $flushPoints(explode('||', $cellBody));
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return $updatedClubs;
}

// ============================================================================
// 4. GRADIENT HELPER (0 = RED, MAX CURRENT POINTS = GREEN)
// ============================================================================
function cellGradientStyle(int $points, int $maxCurrentPoints): string
{
    if ($maxCurrentPoints <= 0 || $points <= 0) {
        return 'background-color: rgb(239, 68, 68); color: #ffffff;';
    }

    $ratio = min(1.0, max(0.0, $points / $maxCurrentPoints));

    if ($ratio < 0.5) {
        $t = $ratio * 2.0;
        $r = (int)round(239 + (250 - 239) * $t);
        $g = (int)round(68  + (204 - 68)  * $t);
        $b = (int)round(68  + (21  - 68)  * $t);
    } else {
        $t = ($ratio - 0.5) * 2.0;
        $r = (int)round(250 + (34  - 250) * $t);
        $g = (int)round(204 + (197 - 204) * $t);
        $b = (int)round(21  + (94  - 21)  * $t);
    }

    $luminance = 0.299 * $r + 0.587 * $g + 0.114 * $b;
    $fg = $luminance > 155 ? '#0f172a' : '#ffffff';

    return sprintf('background-color: rgb(%d, %d, %d); color: %s;', $r, $g, $b, $fg);
}

// ============================================================================
// 5. AUTO-LOAD WIKIPEDIA ONCE PER SEASON + LIVE REFRESH
// ============================================================================
$syncMessage   = null;
$retryAfterSec = null;

$syncStmt = $pdo->prepare("SELECT loaded, last_synced_at FROM `{$syncTable}` WHERE source_key = :k");
$syncStmt->execute([':k' => $syncKey]);
$syncRow = $syncStmt->fetch();

$alreadyLoaded = !empty($syncRow['loaded']);
$forceSync     = isset($_GET['sync_wiki']) && $_GET['sync_wiki'] === '1';

if (!$alreadyLoaded || $forceSync) {
    try {
        $wikitext = fetchWikipediaWikitext($wikiPage, $forceSync, $retryAfterSec);
        $count    = importClassificaInDivenireFromWiki($pdo, $clubsTable, $progTable, $season, $wikitext);

        $upsertSync = $pdo->prepare(
            "INSERT INTO `{$syncTable}` (source_key, loaded, last_synced_at, notes)
             VALUES (:key, 1, NOW(), :notes)
             ON DUPLICATE KEY UPDATE loaded = 1, last_synced_at = NOW(), notes = VALUES(notes)"
        );
        $upsertSync->execute([
            ':key'   => $syncKey,
            ':notes' => "Stagione {$season}: aggiornate {$count} squadre da Wikipedia",
        ]);
        $syncMessage = "Dati caricati da Wikipedia per {$season} ({$count} squadre).";

        $syncStmt->execute([':k' => $syncKey]);
        $syncRow = $syncStmt->fetch();
    } catch (Throwable $e) {
        $syncMessage = "Sincronizzazione Wikipedia ({$season}) non riuscita: " . $e->getMessage();
        if ($retryAfterSec === null && preg_match('/tra circa (\d+) secondi/i', $e->getMessage(), $m)) {
            $retryAfterSec = max(1, (int)$m[1]);
        }
    }
} else {
    purgeBogusHeaderTeams($pdo, $clubsTable, $progTable);
}

// ============================================================================
// 6. PREPARE ALPHABETICAL TABLE & CHART DATA FOR SELECTED SEASON
// ============================================================================
$clubStmt = $pdo->prepare(
    "SELECT DISTINCT c.id, c.name, c.short_code
     FROM `{$clubsTable}` c
     INNER JOIN `{$progTable}` p ON p.club_id = c.id AND p.season = :season
     ORDER BY c.name ASC"
);
$clubStmt->execute([':season' => $season]);
$clubRows = $clubStmt->fetchAll();

$progStmt = $pdo->prepare(
    "SELECT club_id, matchday, cum_points
     FROM `{$progTable}`
     WHERE season = :season"
);
$progStmt->execute([':season' => $season]);
$progRows = $progStmt->fetchAll();

$matrix           = [];
$latestMatchday   = 0;
$maxMatchdayInDb  = 0;
$maxCurrentPoints = 0;

foreach ($progRows as $row) {
    $cId = (int)$row['club_id'];
    $md  = (int)$row['matchday'];
    $pts = (int)$row['cum_points'];
    $matrix[$cId][$md] = $pts;

    if ($md > $maxMatchdayInDb) {
        $maxMatchdayInDb = $md;
    }
    if ($pts > $maxCurrentPoints) {
        $maxCurrentPoints = $pts;
    }
    if ($pts > 0 && $md > $latestMatchday) {
        $latestMatchday = $md;
    }
}

$totalMatchdays = count($clubRows) > 0
    ? max(30, min(38, $maxMatchdayInDb > 0 ? $maxMatchdayInDb : ((count($clubRows) - 1) * 2)))
    : 38;
$chartMaxPoints = $totalMatchdays * $pointsPerWin;

$labels = [];
for ($md = 1; $md <= $totalMatchdays; $md++) {
    $labels[] = $md . 'ª';
}

// "Media inglese": 1 pt/matchday in 2-pt win era, 2 pts/matchday in 3-pt win era
$mediaInglesePerMd = $pointsPerWin === 2 ? 1 : 2;
$mediaIngleseSeries = [];
for ($md = 1; $md <= $totalMatchdays; $md++) {
    $mediaIngleseSeries[] = $md * $mediaInglesePerMd;
}

$palette = [
    '#1d4ed8', '#dc2626', '#16a34a', '#d97706', '#7c3aed',
    '#0891b2', '#db2777', '#4f46e5', '#65a30d', '#ea580c',
    '#0d9488', '#9333ea', '#ca8a04', '#2563eb', '#e11d48',
    '#059669', '#6d28d9', '#c2410c', '#0284c7', '#475569',
];

$datasets = [];
foreach ($clubRows as $idx => $club) {
    $cId    = (int)$club['id'];
    $series = [];
    for ($md = 1; $md <= $totalMatchdays; $md++) {
        $series[] = isset($matrix[$cId][$md]) ? (int)$matrix[$cId][$md] : null;
    }

    $color      = $palette[$idx % count($palette)];
    $datasets[] = [
        'label'           => $club['name'],
        'isMediaInglese'  => false,
        'data'            => $series,
        'borderColor'     => $color,
        'backgroundColor' => $color,
        'borderWidth'     => 1.75,
        'tension'         => 0.2,
        'pointRadius'     => 1.5,
        'spanGaps'        => true,
        'fill'            => false,
    ];
}

$datasets[] = [
    'label'           => 'Media inglese',
    'isMediaInglese'  => true,
    'data'            => $mediaIngleseSeries,
    'borderColor'     => '#64748b',
    'backgroundColor' => '#64748b',
    'borderWidth'     => 1.5,
    'borderDash'      => [4, 3],
    'tension'         => 0,
    'pointRadius'     => 0,
    'fill'            => false,
];

$prevUrl    = '?season=' . urlencode($prevSeason);
$nextUrl    = '?season=' . urlencode($nextSeason);
$syncUrl    = '?season=' . urlencode($season) . '&sync_wiki=1';
$refreshUrl = '?season=' . urlencode($season);
?>
<!DOCTYPE html>
<html lang="it">
<head>
  <meta charset="UTF-8">
  <?php if ($retryAfterSec !== null && $retryAfterSec > 0): ?>
  <meta http-equiv="refresh" content="<?= (int)$retryAfterSec ?>;url=<?= htmlspecialchars($refreshUrl, ENT_QUOTES, 'UTF-8') ?>">
  <?php endif; ?>
  <title>Serie A <?= htmlspecialchars($season, ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    * { box-sizing: border-box; }
    html, body {
      margin: 0;
      padding: 0;
      height: 100%;
      font-family: system-ui, -apple-system, sans-serif;
      background: #f8fafc;
      color: #0f172a;
      font-size: 11px;
    }
    .page {
      height: 100vh;
      max-height: 100vh;
      padding: 8px 10px;
      display: flex;
      flex-direction: column;
      gap: 6px;
      overflow: hidden;
    }
    .topbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      flex-wrap: wrap;
      flex: 0 0 auto;
    }
    .title-group {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .topbar h1 {
      margin: 0;
      font-size: 14px;
      font-weight: 700;
    }
    .season-nav {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 11px;
    }
    .season-nav a {
      text-decoration: none;
      color: #0f172a;
      background: #e2e8f0;
      padding: 1px 6px;
      border-radius: 4px;
      font-weight: 600;
    }
    .season-nav a:hover {
      background: #cbd5e1;
    }
    .meta {
      font-size: 10.5px;
      color: #475569;
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .notice {
      padding: 4px 8px;
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      border-radius: 4px;
      font-size: 10.5px;
      flex: 0 0 auto;
    }
    .split-grid {
      flex: 1 1 auto;
      min-height: 0;
      display: grid;
      grid-template-columns: minmax(0, 54%) minmax(0, 46%);
      gap: 8px;
      align-items: stretch;
    }
    .panel {
      background: #fff;
      border: 1px solid #cbd5e1;
      border-radius: 5px;
      min-height: 0;
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }
    .table-scroll {
      flex: 1 1 auto;
      overflow: auto;
      width: 100%;
    }
    table {
      border-collapse: collapse;
      width: max-content;
      min-width: 100%;
      font-size: 10px;
      line-height: 1.15;
    }
    th, td {
      border: 1px solid rgba(15, 23, 42, 0.12);
      padding: 2px 3px;
      text-align: center;
      white-space: nowrap;
      font-variant-numeric: tabular-nums;
    }
    th.team, td.team {
      text-align: left;
      position: sticky;
      left: 0;
      background: #ffffff;
      color: #0f172a;
      font-weight: 600;
      font-size: 10px;
      padding: 2px 5px;
      cursor: pointer;
      z-index: 2;
      transition: background-color 0.12s ease, box-shadow 0.12s ease;
    }
    td.team:hover {
      background: #e0f2fe;
      box-shadow: inset 2px 0 0 #0284c7;
    }
    thead th {
      position: sticky;
      top: 0;
      background: #f1f5f9;
      z-index: 3;
      font-size: 9.5px;
      padding: 2px 3px;
    }
    thead th.team {
      z-index: 4;
    }
    .chart-panel {
      padding: 6px 8px;
    }
    .chart-canvas-wrap {
      position: relative;
      flex: 1 1 auto;
      min-height: 0;
      width: 100%;
    }
    @media (max-width: 960px) {
      html, body, .page { height: auto; max-height: none; overflow: auto; }
      .split-grid { grid-template-columns: 1fr; }
      .chart-canvas-wrap { height: 320px; }
    }
  </style>
</head>
<body>
  <div class="page">
    <div class="topbar">
      <div class="title-group">
        <h1>Serie A <?= htmlspecialchars($season, ENT_QUOTES, 'UTF-8') ?></h1>
        <nav class="season-nav" aria-label="Cambia campionato">
          <a href="<?= htmlspecialchars($prevUrl, ENT_QUOTES, 'UTF-8') ?>">← <?= htmlspecialchars($prevSeason, ENT_QUOTES, 'UTF-8') ?></a>
          <a href="<?= htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($nextSeason, ENT_QUOTES, 'UTF-8') ?> →</a>
        </nav>
      </div>
      <div class="meta">
        <span>Stato: <strong><?= !empty($syncRow['loaded']) ? 'Caricato' : 'Non caricato' ?></strong></span>
        <?php if (!empty($syncRow['last_synced_at'])): ?>
          <span>(<?= htmlspecialchars((string)$syncRow['last_synced_at'], ENT_QUOTES, 'UTF-8') ?>)</span>
        <?php endif; ?>
        <span>Max attuale: <strong><?= (int)$maxCurrentPoints ?> pt</strong></span>
        <span>Scala max: <strong><?= (int)$chartMaxPoints ?> pt</strong> (<?= (int)$pointsPerWin ?> pt/vitt., media <?= (int)$mediaInglesePerMd ?> pt/g)</span>
        <a href="<?= htmlspecialchars($syncUrl, ENT_QUOTES, 'UTF-8') ?>">Aggiorna da Wikipedia</a>
      </div>
    </div>

    <?php if ($syncMessage !== null): ?>
      <div class="notice" id="syncNotice" data-retry-after="<?= $retryAfterSec !== null ? (int)$retryAfterSec : '' ?>"><?= htmlspecialchars($syncMessage, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="split-grid">
      <div class="panel">
        <div class="table-scroll">
          <table>
            <thead>
              <tr>
                <th class="team">Squadra</th>
                <?php for ($md = 1; $md <= $totalMatchdays; $md++): ?>
                  <th><?= $md ?>ª</th>
                <?php endfor; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($clubRows as $club): ?>
                <?php
                  $cId      = (int)$club['id'];
                  $teamName = (string)$club['name'];
                ?>
                <tr>
                  <td class="team" data-team="<?= htmlspecialchars($teamName, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($teamName, ENT_QUOTES, 'UTF-8') ?>
                  </td>
                  <?php for ($md = 1; $md <= $totalMatchdays; $md++): ?>
                    <?php
                      $hasVal = isset($matrix[$cId][$md]) && $md <= $latestMatchday;
                      $pts    = $hasVal ? (int)$matrix[$cId][$md] : 0;
                      $style  = $hasVal ? cellGradientStyle($pts, $maxCurrentPoints) : 'background-color: #f8fafc; color: #94a3b8;';
                    ?>
                    <td style="<?= $style ?>"><?= $hasVal ? $pts : '–' ?></td>
                  <?php endfor; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="panel chart-panel">
        <div class="chart-canvas-wrap">
          <canvas id="progressionChart"></canvas>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <script>
  (() => {
    const noticeEl = document.getElementById('syncNotice');
    const rawRetry = noticeEl ? noticeEl.getAttribute('data-retry-after') : '';
    let remaining = rawRetry ? parseInt(rawRetry, 10) : 0;
    if (noticeEl && remaining > 0) {
      const baseText = noticeEl.textContent.replace(/\s*\(aggiornamento automatico tra \d+s\)\.?\s*$/i, '');
      const renderCountdown = () => {
        noticeEl.textContent = `${baseText} (aggiornamento automatico tra ${remaining}s).`;
      };
      renderCountdown();
      const timer = setInterval(() => {
        remaining -= 1;
        if (remaining <= 0) {
          clearInterval(timer);
          window.location.href = <?= json_encode($refreshUrl, JSON_UNESCAPED_UNICODE) ?>;
          return;
        }
        renderCountdown();
      }, 1000);
    }

    const ctx = document.getElementById('progressionChart').getContext('2d');
    const baseDatasets = <?= json_encode($datasets, JSON_UNESCAPED_UNICODE) ?>;
    const chartMaxPoints = <?= (int)$chartMaxPoints ?>;

    const chart = new Chart(ctx, {
      type: 'line',
      data: {
        labels: <?= json_encode($labels, JSON_UNESCAPED_UNICODE) ?>,
        datasets: baseDatasets
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'nearest', axis: 'xy', intersect: true },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: (context) => {
                if (context.parsed.y === null) {
                  return `${context.dataset.label}: –`;
                }
                return `${context.dataset.label} (${context.label}): ${context.parsed.y} pt`;
              }
            }
          }
        },
        scales: {
          x: {
            ticks: { autoSkip: false, maxRotation: 0, font: { size: 8.5 }, padding: 1 }
          },
          y: {
            min: 0,
            max: chartMaxPoints,
            ticks: { font: { size: 9.5 }, padding: 2 }
          }
        }
      },
      plugins: [{
        id: 'gapInterpolationDash',
        beforeDatasetsDraw(chartInstance) {
          chartInstance.data.datasets.forEach((ds) => {
            if (ds.isMediaInglese || !ds.spanGaps) return;
            ds.segment = {
              borderDash: (segCtx) => (segCtx.p0.skip || segCtx.p1.skip) ? [3, 3] : undefined
            };
          });
        }
      }]
    });

    function setHighlightedTeam(teamName) {
      chart.data.datasets.forEach((ds) => {
        if (ds.isMediaInglese) {
          ds.borderColor = '#64748b';
          ds.borderWidth = 1.5;
          return;
        }
        if (!teamName) {
          ds.borderWidth = 1.75;
          ds.pointRadius = 1.5;
          ds.borderColor = ds.backgroundColor;
        } else if (ds.label === teamName) {
          ds.borderWidth = 4.5;
          ds.pointRadius = 3.5;
          ds.borderColor = ds.backgroundColor;
        } else {
          ds.borderWidth = 1.25;
          ds.pointRadius = 1;
          ds.borderColor = ds.backgroundColor + '2e';
        }
      });
      chart.update('none');
    }

    document.querySelectorAll('td.team[data-team]').forEach((cell) => {
      const team = cell.getAttribute('data-team');
      cell.addEventListener('mouseenter', () => setHighlightedTeam(team));
      cell.addEventListener('mouseleave', () => setHighlightedTeam(null));
    });
  })();
  </script>
</body>
</html>
