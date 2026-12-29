<?php
// AvianVisitors - JSON facade over BirdNET-Pi's birds.db. Read-only.
// Symlinked into the BirdNET-Pi Caddy site root at /avian/api/.
//
// Endpoints (?action=...):
//   stats       - totals (detections, unique species, today, last hour)
//   lifelist    - every species with first_seen, last_seen, total_count
//   recent      - &hours=N (default 24): species heard in the window
//   windowcounts- distinct species per time window, for the kiosk's
//                 automatic window picker (?window=auto)
//   rhythm      - &hours=N: minute-by-minute rhythm for the selected window
//   hourly      - species-by-hour ledger for one calendar day
//   species     - &sci=<sci_name>: per-species detail page
//   timeseries  - &days=N: daily detection counts per species
//   firstseen   - every species' earliest detection
//   calendar    - detection totals by calendar date
//
// Default LAN deploy ships without auth. If you've exposed the Pi via
// Cloudflare or a tunnel, add a Caddy `basic_auth` matcher around the
// /avian/api/* path - see avian/forwarding/.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=30');

// PHP resolves __DIR__ through symlinks to the realpath. This script
// lives at $HOME/BirdNET-Pi/avian/api/birdnet-api.php (served via the
// ${EXTRACTED}/avian symlink). dirname(..., 2) walks to the BirdNET-Pi
// install root. Works under any username because we never bake the
// home directory in. getenv('HOME') would resolve to /var/lib/caddy
// under PHP-FPM (BirdNET-Pi runs it as the caddy user), so it can't
// be relied on.
$DB_PATH = dirname(__DIR__, 2) . '/scripts/birds.db';
$CONF_PATH = dirname(__DIR__, 2) . '/birdnet.conf';

// SITE_NAME is already public on BirdNET-Pi's legacy homepage. Read only that
// key so the collage can share its canonical title without exposing the rest
// of birdnet.conf, which can contain API and service credentials.
function publicSiteName(string $path): string {
    if (!is_readable($path) || is_dir($path)) return 'BirdNET-Pi';
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) return 'BirdNET-Pi';
    $value = '';
    foreach ($lines as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) continue;
        if (preg_match('/^\s*(?:export\s+)?SITE_NAME\s*=\s*(.*)$/', $line, $match) !== 1) continue;
        $raw = trim($match[1]);
        if (str_starts_with($raw, '"')) {
            if (preg_match('/^"([^"\\\\]*)"\s*(?:#.*)?$/', $raw, $quoted) !== 1) continue;
            $raw = $quoted[1];
        } elseif (str_starts_with($raw, "'")) {
            if (preg_match("/^'([^']*)'\\s*(?:#.*)?$/", $raw, $quoted) !== 1) continue;
            $raw = $quoted[1];
        } else {
            $raw = preg_replace('/\s+#.*$/', '', $raw) ?? '';
            $raw = trim($raw);
        }
        if (strlen($raw) <= 60 && preg_match("/^[A-Za-z0-9 _.,'-]*$/u", $raw) === 1) {
            $value = $raw;
        }
    }
    return $value !== '' ? $value : 'BirdNET-Pi';
}

/* ============================================================
   Species names in the visitor's language.

   birds.db stores Com_Name as it was at detection time, in whatever
   DATABASE_LANG the station ran under back then. Sci_Name is stable, so
   the display name is resolved from it at read time against BirdNET-Pi's
   own translation tables (model/l18n/labels_<lang>.json, 7058 species,
   36 languages). Nothing in the database is rewritten and no migration
   is needed; an unknown species or a missing table simply keeps the
   stored name.
   ============================================================ */

/* Two-letter tag, optionally with a region, in the casing the label
   files use: "de", "zh_CN". Anything else is not a language tag. */
function avianNormalizeLang(string $lang): string {
    if (preg_match('/^([A-Za-z]{2})(?:_([A-Za-z]{2}))?$/', $lang, $m) !== 1) return '';
    return strtolower($m[1]) . (isset($m[2]) ? '_' . strtoupper($m[2]) : '');
}

function avianLabelPath(string $lang): string {
    $tag = avianNormalizeLang($lang);
    if ($tag === '') return '';
    $dir = dirname(__DIR__, 2) . '/model/l18n';
    $path = $dir . '/labels_' . $tag . '.json';
    $real = realpath($path);
    $realDir = realpath($dir);
    if ($real === false || $realDir === false) return '';
    // Belt and braces: the pattern above already forbids traversal.
    if (strncmp($real, $realDir . DIRECTORY_SEPARATOR, strlen($realDir) + 1) !== 0) return '';
    return $real;
}

function avianRequestedLang(): string {
    $tag = avianNormalizeLang((string)($_GET['lang'] ?? ''));
    if ($tag === '') return '';
    return avianLabelPath($tag) !== '' ? $tag : '';
}

/* One species, looked up in the raw file text.

   json_decode() on the whole table would allocate 7058 entries per
   request. A station has heard a few dozen species, and the Pi 3 A+ pays
   for every millisecond and megabyte, so the needed keys are picked out
   of the raw text instead. Scientific names are ASCII binomials and the
   tables are plain UTF-8 with no \u escapes, so a direct match is sound;
   the value is still decoded as JSON so escapes are handled properly. */
function avianLookupName(string $raw, string $sci): string {
    if ($sci === '') return '';
    $pattern = '/"' . preg_quote($sci, '/') . '"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/';
    if (preg_match($pattern, $raw, $match) !== 1) return '';
    $decoded = json_decode($match[1]);
    return is_string($decoded) ? $decoded : '';
}

function avianSpeciesNames(array $sciNames, string $lang): array {
    static $files = [];
    static $seen = [];
    if ($lang === '' || !$sciNames) return [];
    if (!array_key_exists($lang, $files)) {
        $path = avianLabelPath($lang);
        $files[$lang] = $path === '' ? false : @file_get_contents($path);
        $seen[$lang] = [];
    }
    if ($files[$lang] === false) return [];
    $out = [];
    foreach ($sciNames as $sci) {
        if (!array_key_exists($sci, $seen[$lang])) {
            $seen[$lang][$sci] = avianLookupName($files[$lang], $sci);
        }
        if ($seen[$lang][$sci] !== '') $out[$sci] = $seen[$lang][$sci];
    }
    return $out;
}

/* Walk a response payload and collect every scientific name in it.

   A node that carries 'sci' sets the species for itself and everything
   below it, which covers both shapes the endpoints produce: rows of
   {sci, com, ...} and the species page's {sci, summary: {com, ...}}. */
function avianCollectSci($node, string $inherited, array &$found): void {
    if (!is_array($node)) return;
    $sci = $inherited;
    if (isset($node['sci']) && is_string($node['sci']) && $node['sci'] !== '') {
        $sci = $node['sci'];
    }
    if ($sci !== '' && array_key_exists('com', $node)) $found[$sci] = true;
    foreach ($node as $value) {
        if (is_array($value)) avianCollectSci($value, $sci, $found);
    }
}

function avianApplyNames($node, string $inherited, array $names) {
    if (!is_array($node)) return $node;
    $sci = $inherited;
    if (isset($node['sci']) && is_string($node['sci']) && $node['sci'] !== '') {
        $sci = $node['sci'];
    }
    if ($sci !== '' && array_key_exists('com', $node) && isset($names[$sci])) {
        $node['com'] = $names[$sci];
    }
    foreach ($node as $key => $value) {
        if (is_array($value)) $node[$key] = avianApplyNames($value, $sci, $names);
    }
    return $node;
}

function avianTranslatePayload(array $payload, string $lang): array {
    if ($lang === '') return $payload;
    $found = [];
    avianCollectSci($payload, '', $found);
    if (!$found) return $payload;
    $names = avianSpeciesNames(array_keys($found), $lang);
    if (!$names) return $payload;
    return avianApplyNames($payload, '', $names);
}

/* Single exit for every data payload, so species names are resolved in
   exactly one place. Error responses still echo directly. */
function avian_json(array $payload): void {
    echo json_encode(avianTranslatePayload($payload, avianRequestedLang()));
}

if (defined('AVIAN_BIRDNET_API_LIBRARY_ONLY')) return;

if (!file_exists($DB_PATH)) {
    http_response_code(503);
    echo json_encode(['error' => 'birds.db not found']);
    exit;
}

try {
    $db = new SQLite3($DB_PATH, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(2000);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'db open failed']);
    exit;
}

function rows(SQLite3 $db, string $sql, array $bind = []): array {
    $stmt = $db->prepare($sql);
    foreach ($bind as $k => $v) $stmt->bindValue($k, $v);
    $res = $stmt->execute();
    $out = [];
    while ($r = $res->fetchArray(SQLITE3_ASSOC)) $out[] = $r;
    return $out;
}
function one(SQLite3 $db, string $sql, array $bind = []) {
    $r = rows($db, $sql, $bind);
    return $r[0] ?? null;
}

function validIsoDate(string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

// A stats date is always interpreted in the station's SQLite local clock.
// Today ends at the current second; a historical date ends at 23:59:59.
// Returning the same shape from every date-aware action keeps the frontend's
// timeline, lists, ledger, and rhythm on one coherent cutoff.
function dateContext(SQLite3 $db): array {
    $today = one($db, "SELECT DATE('now','localtime') AS d")['d'] ?? date('Y-m-d');
    $asked = $_GET['date'] ?? null;
    if ($asked !== null && (!is_string($asked) || !validIsoDate($asked) || $asked > $today)) {
        http_response_code(400);
        echo json_encode(['error' => 'bad date']);
        exit;
    }
    $date = $asked ?? $today;
    $isToday = $date === $today;
    $anchor = $isToday
        ? (one($db, "SELECT DATETIME('now','localtime') AS t")['t'] ?? ($today.' 23:59:59'))
        : $date.' 23:59:59';
    return ['date' => $date, 'today' => $today, 'is_today' => $isToday, 'anchor' => $anchor];
}

function windowClause(int $hours): string {
    $through = "DATETIME(Date||' '||Time) <= DATETIME(:anchor)";
    if ($hours >= 1000000) return $through;
    return $through." AND DATETIME(Date||' '||Time) > DATETIME(:anchor,'-".$hours." hours')";
}

$action = $_GET['action'] ?? 'stats';

switch ($action) {

    case 'stats': {
        $ctx = dateContext($db);
        $bind = [':anchor' => $ctx['anchor']];
        $total       = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind)['n'] ?? 0);
        $species     = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind)['n'] ?? 0);
        $day         = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE Date = :d", [':d' => $ctx['date']])['n'] ?? 0);
        $daySpec     = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE Date = :d", [':d' => $ctx['date']])['n'] ?? 0);
        $lastHour    = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE ".windowClause(1), $bind)['n'] ?? 0);
        $week        = (int)(one($db, "SELECT COUNT(*) AS n FROM detections WHERE ".windowClause(168), $bind)['n'] ?? 0);
        $weekSpec    = (int)(one($db, "SELECT COUNT(DISTINCT Sci_Name) AS n FROM detections WHERE ".windowClause(168), $bind)['n'] ?? 0);
        $first       = one($db, "SELECT MIN(Date) AS d FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)", $bind);
        avian_json([
            'totals'    => ['detections' => $total, 'species' => $species],
            'today'     => ['detections' => $day, 'species' => $daySpec],
            'last_hour' => ['detections' => $lastHour],
            'week'      => ['detections' => $week,  'species' => $weekSpec],
            'started'   => $first['d'] ?? null,
            'date'      => $ctx['date'],
            'station_date' => $ctx['today'],
            'is_today'  => $ctx['is_today'],
            'anchor'    => $ctx['anchor'],
            'as_of'     => date('c'),
        ]);
        break;
    }

    case 'lifelist': {
        // n = total calls (matches the `recent` action's alias so the
        // frontend can read either response interchangeably).
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, MIN(Date||' '||Time) AS first_seen, "
        . "       MAX(Date||' '||Time) AS last_seen, COUNT(*) AS n, MAX(Confidence) AS best_conf "
        . "FROM detections GROUP BY Sci_Name ORDER BY first_seen ASC"
        );
        avian_json(['species' => $rs, 'as_of' => date('c')]);
        break;
    }

    case 'recent': {
        // Cap raised to 1,000,000 hours (~114 years) so the frontend's
        // "ALL" button can turn off the time filter without needing a
        // separate code path.
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($db);
        $where = windowClause($hours);
        $bind = [':anchor' => $ctx['anchor']];
        // species-collapsed view: one row per species seen in the window,
        // with the file of its highest-confidence detection inside the window.
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, COUNT(*) AS n, MAX(Confidence) AS best_conf, "
        . "       MAX(Date||' '||Time) AS last_seen "
        . "FROM detections "
        . "WHERE $where "
        . "GROUP BY Sci_Name ORDER BY last_seen DESC",
          $bind
        );
        // for each row, attach the file of the top-confidence detection in the window
        foreach ($rs as &$r) {
            $best = one($db,
              "SELECT File_Name AS file, Date AS d, Time AS t, Confidence AS conf "
            . "FROM detections "
            . "WHERE Sci_Name = :sn "
            . "AND $where "
            . "ORDER BY Confidence DESC LIMIT 1",
              [':sn' => $r['sci'], ':anchor' => $ctx['anchor']]
            );
            $r['top_file'] = $best['file'] ?? null;
            $r['top_at']   = isset($best['d']) ? ($best['d'].' '.$best['t']) : null;
        }
        avian_json([
            'hours' => $hours, 'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'anchor' => $ctx['anchor'],
            'species' => $rs, 'site_name' => publicSiteName($CONF_PATH), 'as_of' => date('c')
        ]);
        break;
    }

    case 'species': {
        $sci = $_GET['sci'] ?? '';
        if ($sci === '') { http_response_code(400); echo json_encode(['error' => 'sci= required']); break; }
        $limit = max(1, min(1000, (int)($_GET['limit'] ?? 500)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $detections = rows($db,
          "SELECT Date AS d, Time AS t, File_Name AS file, Confidence AS conf "
        . "FROM detections WHERE Sci_Name = :sn ORDER BY Date DESC, Time DESC "
        . "LIMIT ".$limit." OFFSET ".$offset,
          [':sn' => $sci]
        );
        $summary = one($db,
          "SELECT Com_Name AS com, COUNT(*) AS total, MIN(Date||' '||Time) AS first_seen, "
        . "       MAX(Date||' '||Time) AS last_seen, MAX(Confidence) AS best_conf "
        . "FROM detections WHERE Sci_Name = :sn",
          [':sn' => $sci]
        );
        avian_json([
            'sci' => $sci,
            'summary' => $summary,
            'detections' => $detections,
            'page' => ['limit' => $limit, 'offset' => $offset, 'returned' => count($detections)],
        ]);
        break;
    }

    case 'timeseries': {
        // Aggregated time-bucketed counts for the stats charts.
        //   daily   - last $days days, detections + unique species per day
        //   by_hour - detections grouped by hour of day, last 30 days
        // The frontend backfills missing dates with zero - sparse data days
        // are otherwise dropped by the GROUP BY.
        $days = max(1, min(90, (int)($_GET['days'] ?? 30)));
        $daily = rows($db,
          "SELECT Date AS date, COUNT(*) AS detections, COUNT(DISTINCT Sci_Name) AS species "
        . "FROM detections "
        . "WHERE Date >= DATE('now','localtime','-".($days - 1)." day') "
        . "GROUP BY Date ORDER BY Date"
        );
        $by_hour = rows($db,
          "SELECT CAST(strftime('%H', Time) AS INT) AS hour, COUNT(*) AS detections "
        . "FROM detections "
        . "WHERE Date >= DATE('now','localtime','-30 day') "
        . "GROUP BY hour ORDER BY hour"
        );
        avian_json([
            'days'    => $days,
            'daily'   => $daily,
            'by_hour' => $by_hour,
            'as_of'   => date('c'),
        ]);
        break;
    }

    case 'firstseen': {
        // Most recent additions to the life list - first detection per
        // species, sorted by first_seen DESC. Powers the "First Detections"
        // section on the stats view.
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
        $ctx = dateContext($db);
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, MIN(Date||' '||Time) AS first_seen, "
        . "       COUNT(*) AS total "
        . "FROM detections WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor) "
        . "GROUP BY Sci_Name ORDER BY first_seen DESC LIMIT :lim",
          [':anchor' => $ctx['anchor'], ':lim' => $limit]
        );
        avian_json([
            'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'species' => $rs, 'as_of' => date('c')
        ]);
        break;
    }

    case 'calendar': {
        // Small date index for the Stats calendar. Counts let the UI mark
        // days with detections without guessing from the currently selected
        // window, while empty days remain selectable and honest.
        $today = one($db, "SELECT DATE('now','localtime') AS d")['d'] ?? date('Y-m-d');
        $rs = rows($db,
          "SELECT Date AS date, COUNT(*) AS detections, "
        . "COUNT(DISTINCT Sci_Name) AS species FROM detections "
        . "WHERE Date <= :today GROUP BY Date ORDER BY Date",
          [':today' => $today]
        );
        avian_json([
            'station_date' => $today,
            'first_date' => $rs[0]['date'] ?? null,
            'last_date' => $rs ? $rs[count($rs) - 1]['date'] : null,
            'days' => $rs,
            'as_of' => date('c'),
        ]);
        break;
    }

    case 'today': {
        // Everything ?view=today draws: one row per species heard on the
        // station's calendar day, i.e. since 00:00 and not over the last 24
        // hours, the latest first. One statement; `recent` would cost an
        // extra query per species for a recording this view never plays.
        $ctx = dateContext($db);
        $rs = rows($db,
          "SELECT Sci_Name AS sci, Com_Name AS com, COUNT(*) AS n, "
        . "       MAX(Date||' '||Time) AS last_seen "
        . "FROM detections WHERE Date = :d "
        . "GROUP BY Sci_Name ORDER BY last_seen DESC, n DESC, sci ASC",
          [':d' => $ctx['date']]
        );
        avian_json([
            'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'species' => $rs,
            'site_name' => publicSiteName($CONF_PATH), 'as_of' => date('c')
        ]);
        break;
    }

    case 'windowcounts': {
        // How many distinct species sit inside each of the frontend's time
        // windows, and nothing else. The kiosk display (?window=auto) has no
        // keyboard, so the page picks its own window and needs this answer
        // every 30 seconds.
        //
        // Deliberately one grouped statement rather than one query per rung:
        // `recent` would answer the same question, but it costs an extra
        // query per species found, and the ladder would be walked from the
        // bottom up exactly when the station is quiet.
        //
        // No confidence filter here, on purpose. CONFIDENCE in birdnet.conf
        // decides what is written to the database in the first place, so what
        // is stored in a window is precisely what the collage draws for it.
        // A filter here would make the counter disagree with the screen.
        $ctx = dateContext($db);
        $bind = [':anchor' => $ctx['anchor']];
        $ladder = [1, 12, 24, 168, 1000000];
        $selects = [];
        foreach ($ladder as $hours) {
            $selects[] = $hours >= 1000000
                ? "COUNT(DISTINCT Sci_Name) AS w".$hours
                : "COUNT(DISTINCT CASE WHEN DATETIME(Date||' '||Time) > "
                  ."DATETIME(:anchor,'-".$hours." hours') THEN Sci_Name END) AS w".$hours;
        }
        $row = one($db,
          "SELECT ".implode(', ', $selects)." FROM detections "
        . "WHERE DATETIME(Date||' '||Time) <= DATETIME(:anchor)",
          $bind
        );
        $out = [];
        foreach ($ladder as $hours) $out[(string)$hours] = (int)($row['w'.$hours] ?? 0);
        avian_json([
            'hours' => $out, 'date' => $ctx['date'], 'station_date' => $ctx['today'],
            'is_today' => $ctx['is_today'], 'anchor' => $ctx['anchor'], 'as_of' => date('c')
        ]);
        break;
    }

    case 'rhythm': {
        // Minute-of-day pulse for the stats window. Short windows and 24H show
        // one selected day against the preceding week's average. 7D shows the
        // average daily shape of that seven-day block against the seven days
        // immediately before it. ALL intentionally returns the selected day:
        // the global date pager can then walk the station history day by day.
        $days = max(1, min(30, (int)($_GET['days'] ?? 7)));
        $hours = max(1, min(1000000, (int)($_GET['hours'] ?? 24)));
        $ctx = dateContext($db);
        // Slot 0..1439 = hour*60 + minute.
        $slot = "(CAST(strftime('%H', Time) AS INT) * 60 "
              . "+ CAST(strftime('%M', Time) AS INT))";
        $day = $ctx['date'];
        $isToday = $ctx['is_today'];
        $mode = $hours === 168 ? 'week' : ($hours >= 1000000 ? 'all-day' : 'day');
        if ($mode === 'week') {
            $today = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / 7, 2) AS detections "
            . "FROM detections WHERE DATETIME(Date||' '||Time) > DATETIME(:anchor,'-168 hours') "
            . "AND DATETIME(Date||' '||Time) <= DATETIME(:anchor) GROUP BY slot ORDER BY slot",
              [':anchor' => $ctx['anchor']]
            );
            $avg = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / 7, 2) AS avg "
            . "FROM detections WHERE DATETIME(Date||' '||Time) > DATETIME(:anchor,'-336 hours') "
            . "AND DATETIME(Date||' '||Time) <= DATETIME(:anchor,'-168 hours') GROUP BY slot ORDER BY slot",
              [':anchor' => $ctx['anchor']]
            );
        } else {
            $today = rows($db,
              "SELECT $slot AS slot, COUNT(*) AS detections "
            . "FROM detections WHERE Date = :d GROUP BY slot ORDER BY slot",
              [':d' => $day]
            );
            $avg = rows($db,
              "SELECT $slot AS slot, ROUND(COUNT(*) * 1.0 / ".$days.", 2) AS avg "
            . "FROM detections WHERE Date >= DATE(:d,'-".$days." day') AND Date < :d "
            . "GROUP BY slot ORDER BY slot",
              [':d' => $day]
            );
        }
        // The station's own current slot: the frontend draws the live day's
        // line only up to it. A past day is complete, so its line runs the
        // whole way.
        $nb = one($db, "SELECT (CAST(strftime('%H','now','localtime') AS INT) * 60 "
                     . "+ CAST(strftime('%M','now','localtime') AS INT)) AS s");
        $nowSlot = ($isToday && $mode !== 'week') ? (int)($nb['s'] ?? 1439) : 1439;
        $rangeStart = $hours <= 1 ? max(0, $nowSlot - 59)
                    : ($hours <= 12 ? max(0, $nowSlot - 719) : 0);
        $rangeEnd = $hours <= 12 ? $nowSlot : 1439;
        avian_json([
            'days'     => $days,
            'hours'    => $hours,
            'mode'     => $mode,
            'date'     => $day,
            'station_date' => $ctx['today'],
            'is_today' => $isToday,
            'slots'    => 1440,
            'today'    => $today,
            'avg'      => $avg,
            'now_slot' => $nowSlot,
            'now_hour' => intdiv($nowSlot, 60),
            'range_start_slot' => $rangeStart,
            'range_end_slot' => $rangeEnd,
            'as_of'    => date('c'),
        ]);
        break;
    }

    case 'hourly': {
        // Species-by-hour ledger for one calendar day (the station's local
        // date): the day's top species, each with per-hour detection counts.
        // Hours with no rows are absent - the frontend backfills zeros, same
        // convention as timeseries. Powers the hourly tab on the stats view.
        // "Today" comes from SQLite's localtime, the same clock the rows
        // were written against and the same one the rhythm query uses.
        // PHP's date() follows date.timezone, which on a stock Pi is UTC:
        // taking today from there puts a US station a day ahead every
        // evening and the ledger reads empty.
        $ctx = dateContext($db);
        $today = $ctx['today'];
        $date = $ctx['date'];
        $limit = max(1, min(30, (int)($_GET['limit'] ?? 15)));
        $rs = rows($db,
          "WITH top AS ( "
        . "  SELECT Sci_Name FROM detections WHERE Date = :d "
        . "  GROUP BY Sci_Name ORDER BY COUNT(*) DESC, Sci_Name ASC LIMIT :lim "
        . ") "
        . "SELECT d.Sci_Name AS sci, d.Com_Name AS com, "
        . "       CAST(strftime('%H', d.Time) AS INT) AS hour, COUNT(*) AS n "
        . "FROM detections d JOIN top ON top.Sci_Name = d.Sci_Name "
        . "WHERE d.Date = :d GROUP BY d.Sci_Name, hour",
          [':d' => $date, ':lim' => $limit]
        );
        // Pivot to one entry per species, ordered by the day's total.
        $species = [];
        foreach ($rs as $r) {
            $sci = $r['sci'];
            if (!isset($species[$sci])) {
                $species[$sci] = ['sci' => $sci, 'com' => $r['com'], 'total' => 0, 'hours' => []];
            }
            $species[$sci]['hours'][] = ['hour' => (int)$r['hour'], 'n' => (int)$r['n']];
            $species[$sci]['total'] += (int)$r['n'];
        }
        $species = array_values($species);
        usort($species, function ($a, $b) {
            return $b['total'] <=> $a['total'] ?: strcmp($a['sci'], $b['sci']);
        });
        avian_json([
            'date'    => $date,
            'station_date' => $today,
            'is_today' => $date === $today,
            'anchor_hour' => $date === $today
                ? (int)(one($db, "SELECT CAST(strftime('%H','now','localtime') AS INT) AS h")['h'] ?? 23)
                : 23,
            'species' => $species,
            'as_of'   => date('c'),
        ]);
        break;
    }

    default:
        http_response_code(404);
        echo json_encode(['error' => 'unknown action']);
}
