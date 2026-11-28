<?php
/**
 * Conversor JSON -> SQLite (InfinyStream).
 *
 * De `peliculas.json` + `series.json` genera las 4 bases del export, con el
 * mismo esquema que consumen el visor web y los scripts de build:
 *
 *   meta.db                  content_index, content_fts, recent_episodes,
 *                            catalog_meta
 *   enlaces_movies.db        content_enlaces  (season = -1)
 *   enlaces_series_a-m.db    content_enlaces  (series A-M)
 *   enlaces_series_n-z.db    content_enlaces  (series N-Z)
 *
 * Y los índices estáticos derivados: catalog-index.json, db-index.json,
 * episode-names.json, sinopsis.json, version.json.
 *
 * FUSIÓN: si se pasa un 4º argumento con las BD anteriores, las filas cuyo
 * content_id NO aparece en los JSON se conservan (enlaces huérfanos de
 * scraping anterior). Para los IDs que sí están en el JSON manda el JSON,
 * así que editar/borrar un enlace desde el panel sí tiene efecto.
 *
 * Sin servidor: corre en local o en GitHub Actions.
 *
 * Uso:
 *   php -d memory_limit=1G tools/json_to_sqlite.php \
 *       <peliculas.json> <series.json> <salida> [bd_anteriores]
 */
declare(strict_types=1);

$moviesFile  = $argv[1] ?? __DIR__ . '/../peliculas.json';
$seriesFile  = $argv[2] ?? __DIR__ . '/../series.json';
$outDir      = $argv[3] ?? __DIR__ . '/../db';
$existingDir = $argv[4] ?? null;
@mkdir($outDir, 0777, true);

function logLine(string $s): void { fwrite(STDOUT, $s . "\n"); }
function txt($v): string { return trim((string) ($v ?? '')); }
function readJson(string $path): array {
    if (!is_file($path)) throw new RuntimeException("No existe $path");
    $j = json_decode(file_get_contents($path), true);
    if (!is_array($j)) throw new RuntimeException("JSON inválido en $path");
    return $j;
}
function normLetter(string $s): string {
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
    $s = strtoupper(trim($s));
    return $s === '' ? '#' : $s[0];
}
function splitDb(string $title): string {
    $l = normLetter($title);
    return ($l >= 'A' && $l <= 'M') ? 'enlaces_series_a-m.db' : 'enlaces_series_n-z.db';
}
function genresOf(array $it): string {
    $g = $it['genres'] ?? [];
    return is_array($g) ? implode(',', array_filter(array_map('txt', $g))) : txt($g);
}
function yearOf(array $it): string {
    $y = txt($it['year'] ?? '');
    if ($y !== '') return $y;
    return substr(txt($it['release_date'] ?? ''), 0, 4);
}
function put(string $dir, string $name, $data): void {
    $s = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    file_put_contents($dir . '/' . $name, $s);
    logLine($name . ': ' . strlen($s) . ' bytes');
}

$movies = readJson($moviesFile);
$series = readJson($seriesFile);
logLine('peliculas=' . count($movies) . ' series=' . count($series));

// IDs presentes en los JSON = "fuente de verdad".
$jsonIds = [];
foreach ($movies as $m) { $id = txt($m['tmdb_id'] ?? ''); if ($id !== '') $jsonIds[$id] = 1; }
foreach ($series as $s) { $id = txt($s['tmdb_id'] ?? ''); if ($id !== '') $jsonIds[$id] = 1; }

/* ---------- Crear las 4 BD ---------- */
$dbs = [];
foreach (['meta.db', 'enlaces_movies.db', 'enlaces_series_a-m.db', 'enlaces_series_n-z.db'] as $name) {
    $path = $outDir . '/' . $name;
    if (is_file($path)) unlink($path);
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dbs[$name] = $pdo;
}
$meta = $dbs['meta.db'];
$meta->exec('CREATE TABLE content_index (
    id TEXT PRIMARY KEY, title TEXT NOT NULL, original_title TEXT, overview TEXT,
    poster_path TEXT, type TEXT NOT NULL, year TEXT, genres TEXT,
    vote_average REAL DEFAULT 0.0, original_language TEXT,
    popularity REAL DEFAULT 0.0, is_anime INTEGER DEFAULT 0)');
$meta->exec('CREATE TABLE recent_episodes (
    content_id TEXT NOT NULL, content_title TEXT, content_poster TEXT,
    season INTEGER NOT NULL, episode INTEGER NOT NULL, episode_name TEXT,
    updated_at TEXT, PRIMARY KEY (content_id, season, episode))');
$meta->exec('CREATE TABLE catalog_meta (key TEXT PRIMARY KEY, value TEXT)');
$hasFts = true;
try {
    $meta->exec('CREATE VIRTUAL TABLE content_fts USING fts5(id UNINDEXED, title, original_title, genres)');
} catch (Throwable $e) {
    $hasFts = false;
    logLine('Aviso: FTS5 no disponible; el visor busca en cliente igualmente.');
}
$schemaEnlaces = 'CREATE TABLE content_enlaces (
    content_id TEXT NOT NULL, content_type TEXT NOT NULL, season INTEGER NOT NULL,
    episode INTEGER NOT NULL, name TEXT NOT NULL, url TEXT NOT NULL, type TEXT,
    PRIMARY KEY (content_id, season, episode, url))';
foreach ($dbs as $name => $pdo) if ($name !== 'meta.db') $pdo->exec($schemaEnlaces);

$insIndex  = $meta->prepare('INSERT OR IGNORE INTO content_index
    (id,title,original_title,overview,poster_path,type,year,genres,vote_average,
     original_language,popularity,is_anime) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
$insFts    = $hasFts
    ? $meta->prepare('INSERT INTO content_fts(id,title,original_title,genres) VALUES (?,?,?,?)')
    : null;
$insRecent = $meta->prepare('INSERT OR IGNORE INTO recent_episodes
    (content_id,content_title,content_poster,season,episode,episode_name,updated_at)
    VALUES (?,?,?,?,?,?,?)');
$insLink = [];
foreach ($dbs as $name => $pdo) {
    if ($name === 'meta.db') continue;
    $insLink[$name] = $pdo->prepare('INSERT OR IGNORE INTO content_enlaces
        (content_id,content_type,season,episode,name,url,type) VALUES (?,?,?,?,?,?,?)');
}

$seenIds = [];
function addIndex(PDO $meta, $insIndex, $insFts, array &$seenIds,
                  string $id, array $it, string $type): void {
    if ($id === '' || isset($seenIds[$id])) return;
    $seenIds[$id] = 1;
    $title  = txt($it['title'] ?? '') ?: txt($it['original_title'] ?? '');
    $orig   = txt($it['original_title'] ?? '');
    $ov     = txt($it['overview'] ?? $it['description'] ?? $it['descripcion'] ?? '');
    $poster = txt($it['poster_path'] ?? $it['poster'] ?? '');
    $genres = genresOf($it);
    $anime  = stripos($genres, 'Anime') !== false ? 1 : 0;
    $insIndex->execute([$id, $title, $orig, $ov, $poster, $type, yearOf($it),
                        $genres, 0.0, '', 0.0, $anime]);
    if ($insFts) $insFts->execute([$id, $title, $orig, $genres]);
}

/* ---------- 1) Conservar filas huérfanas de las BD anteriores ---------- */
$kept = ['index' => 0, 'links' => 0, 'recent' => 0];
if ($existingDir && is_dir($existingDir)) {
    logLine('Fusionando BD anteriores desde ' . $existingDir);
    foreach ($dbs as $name => $pdo) { if ($name !== 'meta.db') $pdo->exec('BEGIN'); }
    $meta->exec('BEGIN');

    $oldMetaPath = $existingDir . '/meta.db';
    if (is_file($oldMetaPath)) {
        $old = new PDO('sqlite:' . $oldMetaPath);
        foreach ($old->query('SELECT * FROM content_index') as $r) {
            if (isset($jsonIds[(string) $r['id']])) continue;
            addIndex($meta, $insIndex, $insFts, $seenIds, (string) $r['id'], [
                'title' => $r['title'], 'original_title' => $r['original_title'],
                'overview' => $r['overview'], 'poster_path' => $r['poster_path'],
                'year' => $r['year'], 'genres' => explode(',', (string) $r['genres']),
            ], (string) $r['type']);
            $kept['index']++;
        }
        foreach ($old->query('SELECT * FROM recent_episodes') as $r) {
            if (isset($jsonIds[(string) $r['content_id']])) continue;
            $insRecent->execute([$r['content_id'], $r['content_title'],
                $r['content_poster'], $r['season'], $r['episode'],
                $r['episode_name'], $r['updated_at']]);
            $kept['recent']++;
        }
    }
    foreach (['enlaces_movies.db', 'enlaces_series_a-m.db', 'enlaces_series_n-z.db'] as $name) {
        $path = $existingDir . '/' . $name;
        if (!is_file($path)) continue;
        $old = new PDO('sqlite:' . $path);
        foreach ($old->query('SELECT * FROM content_enlaces') as $r) {
            if (isset($jsonIds[(string) $r['content_id']])) continue;
            $insLink[$name]->execute([$r['content_id'], $r['content_type'],
                $r['season'], $r['episode'], $r['name'], $r['url'], $r['type']]);
            $kept['links']++;
        }
    }
    $meta->exec('COMMIT');
    foreach ($dbs as $name => $pdo) if ($name !== 'meta.db') $pdo->exec('COMMIT');
    logLine('conservados: fichas=' . $kept['index'] . ' enlaces=' . $kept['links'] .
            ' episodios=' . $kept['recent']);
}

/* ---------- 2) Insertar los JSON (mandan sobre su propio ID) ---------- */
foreach ($dbs as $name => $pdo) $pdo->exec('BEGIN');
$counts = ['movies' => 0, 'series' => 0, 'episodes' => 0];
$dbIndex = [];

foreach ($movies as $m) {
    $id = txt($m['tmdb_id'] ?? '');
    addIndex($meta, $insIndex, $insFts, $seenIds, $id, $m, 'MOVIE');
    if ($id === '') continue;
    foreach (($m['enlaces'] ?? []) as $l) {
        if (!is_array($l)) continue;
        $url = txt($l['opcion'] ?? $l['url'] ?? '');
        if ($url === '') continue;
        $insLink['enlaces_movies.db']->execute([
            $id, 'MOVIE', -1, -1, txt($l['nombre'] ?? '') ?: 'Servidor', $url, ''
        ]);
        $counts['movies']++;
        $dbIndex[$id] = 'enlaces_movies.db';
    }
}

foreach ($series as $s) {
    $id    = txt($s['tmdb_id'] ?? '');
    $title = txt($s['title'] ?? '') ?: txt($s['original_title'] ?? '');
    addIndex($meta, $insIndex, $insFts, $seenIds, $id, $s, 'SERIES');
    if ($id === '') continue;
    $poster = txt($s['poster_path'] ?? '');
    $target = splitDb($title);
    $stmt   = $insLink[$target];
    foreach (($s['temporadas'] ?? []) as $t) {
        if (!is_array($t)) continue;
        $season = (int) ($t['season_num'] ?? 0);
        foreach (($t['capitulos'] ?? []) as $c) {
            if (!is_array($c)) continue;
            $ep   = (int) ($c['ep_num'] ?? 0);
            $name = txt($c['nombre'] ?? '') ?: ('Episodio ' . $ep);
            $insRecent->execute([$id, $title, $poster, $season, $ep, $name,
                                 txt($c['fecha_estreno'] ?? '')]);
            $counts['episodes']++;
            foreach (($c['enlaces'] ?? []) as $l) {
                if (!is_array($l)) continue;
                $url = txt($l['opcion'] ?? $l['url'] ?? '');
                if ($url === '') continue;
                $stmt->execute([$id, 'SERIES', $season, $ep,
                                txt($l['nombre'] ?? '') ?: 'Servidor', $url, '']);
                $counts['series']++;
                $dbIndex[$id] = $target;
            }
        }
    }
}
foreach ($dbs as $pdo) $pdo->exec('COMMIT');

$version = gmdate('Y-m-d');
$meta->exec("INSERT OR REPLACE INTO catalog_meta(key,value) VALUES('version','$version')");

/* ---------- 3) Índices derivados, consultando las BD recién creadas ---------- */
$catalog = []; $sinopsis = [];
foreach ($meta->query('SELECT id,title,poster_path,type,year,genres,vote_average,is_anime,overview FROM content_index') as $r) {
    $id = (string) $r['id'];
    $catalog[] = [
        'id' => $id, 't' => (string) $r['title'], 'p' => (string) $r['poster_path'],
        'k' => (string) $r['type'], 'y' => (string) $r['year'],
        'g' => (string) $r['genres'], 'r' => (float) $r['vote_average'],
        'a' => (int) $r['is_anime'],
    ];
    $ov = trim((string) $r['overview']);
    if ($ov !== '') $sinopsis[$id] = $ov;
}
foreach ($dbs as $name => $pdo) {
    if ($name === 'meta.db') continue;
    foreach ($pdo->query('SELECT DISTINCT content_id FROM content_enlaces') as $r) {
        $dbIndex[(string) $r['content_id']] = $name;
    }
}
$epNames = [];
foreach ($meta->query('SELECT content_id, season, episode, episode_name FROM recent_episodes') as $r) {
    $n = trim((string) $r['episode_name']);
    if ($n === '' || $n === 'Episodio ' . (int) $r['episode']) continue;
    $epNames[$r['content_id'] . '|' . (int) $r['season'] . '|' . (int) $r['episode']] = $n;
}

put($outDir, 'catalog-index.json', $catalog);
put($outDir, 'db-index.json', $dbIndex);
put($outDir, 'episode-names.json', $epNames);
put($outDir, 'sinopsis.json', $sinopsis);
put($outDir, 'version.json', [
    'version' => $version, 'items' => count($catalog), 'generated_at' => gmdate('c'),
]);

logLine('enlaces_peliculas=' . $counts['movies'] . ' enlaces_series=' . $counts['series'] .
        ' episodios=' . $counts['episodes']);
logLine('content_index=' . count($catalog) . ' sinopsis=' . count($sinopsis) .
        ' db_index=' . count($dbIndex));
logLine('LISTO en ' . $outDir . ' (FTS5=' . ($hasFts ? 'si' : 'no') . ')');
