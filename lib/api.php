<?php
// Biblioteka assetów Trasy Studio (PRJ-006, etap 1): pliki wspólne dla wszystkich z dostępem do edytora.
// Dane poza katalogiem www: <PLAY_ROOT>/library/ (index.json: foldery i pliki, blobs/<aa>/<sha256>.<ext>: treść raz, po hashu).
// Dostęp: ten sam klucz co publikacja (<PLAY_ROOT>/publish-key.json, nagłówek X-Publish-Key), bez kont i uprawnień.
//
// GET  ?a=get&h=<sha256>.<ext>          treść pliku (publiczna: adres to hash treści), Range, cache na rok
// GET  ?a=list                    [K]   { folders, files } (kosz razem, pole trashed); czyści kosz starszy niż 30 dni
// GET  ?a=info                    [K]   sugerowany rozmiar kawałka, limity, zajęte i wolne miejsce
// POST ?a=chunk&id&i&n            [K]   body: surowe bajty kawałka (kolejno, ponowienie tego samego i bez szkody)
// POST ?a=fetch&id                [K]   body JSON { url }: serwer pobiera plik z sieci jako wysyłkę id → { name, mime, size }; potem commit
// POST ?a=part&id                 [K]   treść wysyłki id przed zatwierdzeniem (przeglądarka liczy z niej miniaturę)
// POST ?a=commit&id               [K]   body JSON { name, folder, mime, meta, thumb (JPEG base64) } → { file, dup }
// POST ?a=op                      [K]   body JSON { op: mkdir|rename|move|trash|restore|purge, ... } → { folders, files, usage[, created] }
//                                       komentarze w polu pliku comments: comment { id, comment?, text, author, x?, y?, t? } (nowy albo zmiana),
//                                       comment_done { id, comment, done }, comment_delete { id, comment }
// POST ?a=usage                   [K]   body JSON { project: { id, name }, blobs: [...] }: pliki Biblioteki użyte w projekcie (D-073);
//                                       treść użytego pliku zostaje na serwerze także po usunięciu wpisu z kosza
// Projekty (D-088): wpis pliku z polem project { id, rev, author, versions: [{ rev, date, author, size }] }, bez blob; treść w <PLAY_ROOT>/library/projects/
// tylko z kluczem (nigdy przez ?a=get), ostatnie 20 wersji.
// GET  ?a=project&file[&rev]      [K]   treść projektu (JSON), nagłówki X-Project-Rev, X-Project-Id, X-Project-Name
// POST ?a=project_save&id         [K]   wysyłka id (chunk) jako nowa wersja; body JSON { file?, base, force?, name?, folder?, folder_name?, pid, author, meta, thumb, blobs }
//                                       → { file }; 409 { conflict: plik } gdy serwer ma nowszą wersję niż base albo projekt pid już tu jest; 410: w koszu
// POST ?a=op  project_copy { id, name } | project_restore { id, rev }
// Odpowiedzi JSON: {ok:true,...} albo {ok:false,error} z kodem HTTP (poza get).

declare(strict_types=1);

const MAX_FILE = 2 * 1024 * 1024 * 1024;
const CHUNK_MAX = 64 * 1024 * 1024;
const MAX_THUMB = 512 * 1024;
const TRASH_DAYS = 30;
const PROJECT_MAX = 64 * 1024 * 1024;
const PROJECT_VERSIONS = 20;
const INDEX_DAYS = 14; // dzienne kopie index.json
// rozszerzenie zapisane przy treści i typ przy wysyłce; reszta jako .bin (application/octet-stream)
const MIME = [
  'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif',
  'svg' => 'image/svg+xml', 'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
  'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'm4a' => 'audio/mp4',
  'aac' => 'audio/aac', 'flac' => 'audio/flac', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
  'gpx' => 'application/gpx+xml', 'kml' => 'application/vnd.google-earth.kml+xml', 'kmz' => 'application/vnd.google-earth.kmz',
  'fit' => 'application/octet-stream', 'tcx' => 'application/xml', 'cube' => 'text/plain', 'json' => 'application/json',
  'glb' => 'model/gltf-binary', 'txt' => 'text/plain', 'csv' => 'text/csv', 'pdf' => 'application/pdf', 'zip' => 'application/zip', 'bin' => 'application/octet-stream',
];
const ORIGINS = ['https://app.trasy-studio.pl', 'https://trasy-studio.pl', 'https://www.trasy-studio.pl'];

$ROOT = getenv('PLAY_ROOT') ?: dirname(__DIR__, 3) . '/play.trasy-studio.pl';
$LIB = "$ROOT/library";
$KEYFILE = "$ROOT/publish-key.json";

function out(int $code, array $data): never {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode(($code < 400 ? ['ok' => true] : ['ok' => false]) + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
function fail(int $code, string $msg): never { out($code, ['error' => $msg]); }

function bytes_ini(string $k): int {
  $v = trim((string) ini_get($k));
  if ($v === '' || $v === '-1') return PHP_INT_MAX;
  $n = (int) $v;
  return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

$a = $_GET['a'] ?? '';

// --- treść (publiczna, adres = hash): bez CORS z listą, bo pliki trafiają do tekstur i canvasu z dowolnego źródła edytora
if ($a === 'get') {
  $h = (string) ($_GET['h'] ?? '');
  if (!preg_match('/^([0-9a-f]{64})\.([a-z0-9]{1,5})$/', $h, $m) || !isset(MIME[$m[2]])) { http_response_code(400); exit; }
  $file = "$LIB/blobs/" . substr($h, 0, 2) . "/$h";
  if (!is_file($file)) { http_response_code(404); exit; }
  $size = filesize($file);
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
  header('Content-Type: ' . MIME[$m[2]]);
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox"); // SVG bez skryptów
  header('Cache-Control: public, max-age=31536000, immutable');
  header('ETag: "' . $m[1] . '"');
  header('Accept-Ranges: bytes');
  if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '"' . $m[1] . '"') { http_response_code(304); exit; }
  $from = 0; $to = $size - 1;
  if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $r) && ($r[1] !== '' || $r[2] !== '')) {
    if ($r[1] === '') { $from = max(0, $size - (int) $r[2]); }
    else { $from = (int) $r[1]; if ($r[2] !== '') $to = min($to, (int) $r[2]); }
    if ($from > $to || $from >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $from-$to/$size");
  }
  header('Content-Length: ' . ($to - $from + 1));
  if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
  @set_time_limit(0);
  while (ob_get_level()) ob_end_clean();
  $fh = fopen($file, 'rb');
  fseek($fh, $from);
  for ($left = $to - $from + 1; $left > 0 && !connection_aborted();) {
    $buf = fread($fh, min(1 << 20, $left));
    if ($buf === false || $buf === '') break;
    echo $buf; flush();
    $left -= strlen($buf);
  }
  fclose($fh);
  exit;
}

// --- CORS (edytor na app.trasy-studio.pl, dev na localhost)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ORIGINS, true) || preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $origin)) {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin');
  header('Access-Control-Allow-Headers: X-Publish-Key, Content-Type');
  header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  header('Access-Control-Expose-Headers: X-Project-Rev, X-Project-Id, X-Project-Name');
  header('Access-Control-Max-Age: 600');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// --- klucz (ten sam co publikacja)
$key = (string) ($_SERVER['HTTP_X_PUBLISH_KEY'] ?? '');
if (strlen($key) < 24) fail(401, 'Brak klucza serwera albo za krótki (min. 24 znaki).');
$stored = is_file($KEYFILE) ? (json_decode((string) file_get_contents($KEYFILE), true)['hash'] ?? '') : '';
if ($stored === '' || !password_verify($key, $stored)) { usleep(300000); fail(403, 'Nieprawidłowy klucz serwera.'); }

foreach (["$LIB/blobs", "$LIB/tmp", "$LIB/projects"] as $d) if (!is_dir($d) && !mkdir($d, 0700, true)) fail(500, 'Nie mogę utworzyć katalogu biblioteki.');

// --- indeks: odczyt i zmiana pod blokadą
function blank(): array { return ['v' => 1, 'folders' => [], 'files' => [], 'usage' => []]; }
// uszkodzony indeks to błąd, nie pusta biblioteka: inaczej czyszczenie kosza usunęłoby całą treść
function read_index(string $LIB): array {
  $f = "$LIB/index.json";
  $raw = is_file($f) ? (string) file_get_contents($f) : '';
  if ($raw === '') {
    if (is_file($f) || glob("$LIB/index-*.json")) fail(500, 'Indeks biblioteki jest pusty: potrzebna kopia z serwera (index-RRRR-MM-DD.json).');
    return blank();
  }
  $d = json_decode($raw, true);
  if (!is_array($d)) fail(500, 'Indeks biblioteki jest uszkodzony: potrzebna kopia z serwera (index-RRRR-MM-DD.json).');
  return $d + blank();
}
// zmiana pod blokadą; nowy indeks najpierw w pliku obok, potem podmiana (przerwany zapis nie psuje starego)
function with_index(string $LIB, callable $fn): mixed {
  $h = fopen("$LIB/index.lock", 'c');
  flock($h, LOCK_EX);
  $idx = read_index($LIB);
  $before = json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $res = $fn($idx); // wyjątek: bez zapisu, blokada schodzi z zamknięciem pliku
  $json = json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if ($json === false) fail(500, 'Nie mogę zapisać indeksu biblioteki.');
  if ($json !== $before || !is_file("$LIB/index.json")) {
    $day = "$LIB/index-" . date('Y-m-d') . '.json';
    if (is_file("$LIB/index.json") && !is_file($day)) {
      copy("$LIB/index.json", $day);
      foreach (array_slice(array_reverse(glob("$LIB/index-*.json") ?: []), INDEX_DAYS) as $old) @unlink($old);
    }
    if (file_put_contents("$LIB/index.tmp", $json) !== strlen($json) || !rename("$LIB/index.tmp", "$LIB/index.json")) fail(500, 'Nie mogę zapisać indeksu biblioteki.');
  }
  flock($h, LOCK_UN); fclose($h);
  return $res;
}
function blob_path(string $LIB, string $name): string { return "$LIB/blobs/" . substr($name, 0, 2) . "/$name"; }
function new_id(): string { return bin2hex(random_bytes(6)); }
function clean_name(mixed $s): string {
  $s = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '', (string) $s) ?? '');
  if (!preg_match('/^.{1,200}$/us', $s)) throw new InvalidArgumentException('Nieprawidłowa nazwa.');
  return $s;
}
function folder_ok(array $idx, mixed $id): ?string {
  if ($id === null || $id === '') return null;
  foreach ($idx['folders'] as $f) if ($f['id'] === $id) return $id;
  throw new InvalidArgumentException('Nie ma takiego folderu.');
}
// usuwa z indeksu wpisy i treść, do której nic już się nie odwołuje
function drop(array &$idx, string $LIB, array $fileIds, array $folderIds): void {
  foreach ($idx['files'] as $f) { // projekt usunięty na zawsze: jego pliki przestają być używane (chyba że mieszka już w pliku lokalnym)
    $pid = $f['project']['id'] ?? null;
    if ($pid !== null && in_array($f['id'], $fileIds, true) && !empty($idx['usage'][$pid]['lib'])) unset($idx['usage'][$pid]);
  }
  $idx['files'] = array_values(array_filter($idx['files'], fn($f) => !in_array($f['id'], $fileIds, true)));
  $idx['folders'] = array_values(array_filter($idx['folders'], fn($f) => !in_array($f['id'], $folderIds, true)));
  $used = [];
  foreach ($idx['files'] as $f) { $used[$f['blob']] = 1; if (!empty($f['thumb'])) $used[$f['thumb']] = 1; foreach ($f['project']['versions'] ?? [] as $v) foreach ($v['blobs'] as $b) $used[$b] = 1; }
  foreach ($idx['usage'] as $u) foreach ($u['blobs'] as $b) $used[$b] = 1; // projekty: treść zostaje
  foreach (glob("$LIB/blobs/*/*") ?: [] as $p) if (!isset($used[basename($p)])) @unlink($p);
  clean_projects($idx, $LIB);
}
// treść wersji, do której nic się już nie odwołuje
function clean_projects(array $idx, string $LIB): void {
  $used = [];
  foreach ($idx['files'] as $f) foreach ($f['project']['versions'] ?? [] as $v) $used["{$v['hash']}.json"] = 1;
  foreach (glob("$LIB/projects/*.json") ?: [] as $p) if (!isset($used[basename($p)])) @unlink($p);
}
function live_project(array $idx, string $pid): ?array {
  foreach ($idx['files'] as $f) if (($f['project']['id'] ?? null) === $pid && empty($f['trashed'])) return $f;
  return null;
}
function project_name(mixed $s): string { return clean_name(preg_replace('/\.json$/i', '', (string) $s)) . '.json'; }
function short_text(mixed $s, int $n): string { return preg_match("/^.{1,$n}/us", trim(preg_replace('/[\x00-\x1f\x7f]/u', '', (string) $s) ?? ''), $m) ? $m[0] : ''; }
function blob_list(mixed $b): array { return array_values(array_unique(array_filter(array_map('strval', (array) $b), fn($x) => (bool) preg_match('/^[0-9a-f]{64}\.[a-z0-9]{1,5}$/', $x)))); }
function save_thumb(string $LIB, mixed $b64): ?string {
  if (!is_string($b64) || strlen($b64) >= MAX_THUMB * 1.4) return null;
  $jpg = base64_decode($b64, true);
  if ($jpg === false || !str_starts_with($jpg, "\xFF\xD8\xFF")) return null;
  $thumb = hash('sha256', $jpg) . '.jpg';
  $tp = blob_path($LIB, $thumb);
  if (!is_dir(dirname($tp))) mkdir(dirname($tp), 0700, true);
  if (!is_file($tp)) file_put_contents($tp, $jpg);
  return $thumb;
}
// plik dla przeglądarki: wersje projektu bez hashy i list użytych plików
function public_file(array $f): array {
  if (isset($f['project'])) $f['project']['versions'] = array_map(fn($v) => ['rev' => $v['rev'], 'date' => $v['date'], 'author' => $v['author'], 'size' => $v['size']], $f['project']['versions']);
  return $f;
}
// poddrzewo folderu (z nim samym)
function subtree(array $idx, array $roots): array {
  $all = $roots;
  for ($grow = true; $grow;) {
    $grow = false;
    foreach ($idx['folders'] as $f) if (in_array($f['parent'], $all, true) && !in_array($f['id'], $all, true)) { $all[] = $f['id']; $grow = true; }
  }
  return $all;
}
function purge_old(array &$idx, string $LIB): void {
  $limit = time() - TRASH_DAYS * 86400;
  $folders = array_column(array_filter($idx['folders'], fn($f) => ($f['trashed'] ?? 0) && $f['trashed'] < $limit), 'id');
  $folders = subtree($idx, $folders);
  $files = array_column(array_filter($idx['files'], fn($f) => (($f['trashed'] ?? 0) && $f['trashed'] < $limit) || in_array($f['folder'], $folders, true)), 'id');
  if ($folders || $files) drop($idx, $LIB, $files, $folders);
}
function public_index(array $idx): array { return ['folders' => $idx['folders'], 'files' => array_map('public_file', $idx['files']), 'usage' => (object) $idx['usage']]; }

if ($a === 'list') {
  $idx = with_index($LIB, function (array &$idx) use ($LIB) { purge_old($idx, $LIB); return $idx; });
  out(200, public_index($idx));
}

if ($a === 'info') {
  $idx = read_index($LIB);
  $used = [];
  foreach ($idx['files'] as $f) $used[$f['blob']] = $f['size'];
  $post = bytes_ini('post_max_size');
  out(200, [
    'chunk' => max(256 * 1024, min(CHUNK_MAX, (int) ($post * 0.9))),
    'max_file' => MAX_FILE,
    'used' => array_sum($used),
    'free' => @disk_free_space($LIB) ?: null,
  ]);
}

if ($a === 'project') {
  $idx = read_index($LIB);
  $i = array_search((string) ($_GET['file'] ?? ''), array_column($idx['files'], 'id'), true);
  $f = $i === false ? null : $idx['files'][$i];
  if (empty($f['project'])) fail(404, 'Nie ma takiego projektu w Bibliotece.');
  $rev = (int) ($_GET['rev'] ?? $f['project']['rev']);
  $v = array_values(array_filter($f['project']['versions'], fn($x) => $x['rev'] === $rev))[0] ?? null;
  $file = $v ? "$LIB/projects/{$v['hash']}.json" : '';
  if (!$v || !is_file($file)) fail(404, 'Nie ma już tej wersji projektu.');
  header('Content-Type: application/json; charset=utf-8');
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: no-store');
  header("X-Project-Rev: $rev");
  header("X-Project-Id: {$f['project']['id']}");
  header('X-Project-Name: ' . rawurlencode($f['name']));
  header('Content-Length: ' . filesize($file));
  while (ob_get_level()) ob_end_clean();
  readfile($file);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'POST');
$TMP = "$LIB/tmp";
foreach (glob("$TMP/*") ?: [] as $f) if (filemtime($f) < time() - 86400) @unlink($f); // porzucone wysyłki

// --- kawałki: dopisywane kolejno do jednego pliku; i < zapisanych = ponowienie (pominięte)
if ($a === 'chunk') {
  $id = (string) ($_GET['id'] ?? '');
  $i = (int) ($_GET['i'] ?? -1);
  $n = (int) ($_GET['n'] ?? 0);
  if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id)) fail(400, 'Nieprawidłowe id wysyłki.');
  if ($n < 1 || $n > 10000 || $i < 0 || $i >= $n) fail(400, 'Nieprawidłowy numer kawałka.');
  $part = "$TMP/$id.part";
  $stateFile = "$TMP/$id.json";
  if ($i === 0 && !is_file($stateFile)) {
    $free = @disk_free_space($LIB);
    $need = (int) ($_GET['size'] ?? 0);
    if ($need > MAX_FILE) fail(413, 'Plik za duży (najwyżej 2 GB).');
    if ($free !== false && $need > 0 && $free < $need * 2) fail(507, 'Brak miejsca na serwerze.');
  }
  $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : ['done' => 0, 'size' => 0];
  if ($i < $state['done']) out(200, ['received' => $i, 'repeat' => true]);
  if ($i > $state['done']) fail(409, "Oczekiwany kawałek {$state['done']}.");
  $dst = fopen($part, 'c');
  ftruncate($dst, $state['size']); // resztka po przerwanym zapisie
  fseek($dst, $state['size']);
  $size = stream_copy_to_stream(fopen('php://input', 'rb'), $dst, CHUNK_MAX + 1);
  fclose($dst);
  if ($size === 0 || $size > CHUNK_MAX) fail(413, 'Pusty albo za duży kawałek.');
  if ($state['size'] + $size > MAX_FILE) { @unlink($part); @unlink($stateFile); fail(413, 'Plik za duży (najwyżej 2 GB).'); }
  file_put_contents($stateFile, json_encode(['done' => $i + 1, 'size' => $state['size'] + $size, 'n' => $n]));
  out(200, ['received' => $i]);
}

// --- plik z linku: tylko http(s) na porcie 80 / 443 i publiczne adresy IP (połączenie z adresem już sprawdzonym, także po przekierowaniu),
// żeby serwer nie sięgał do własnej sieci. LIB_FETCH_LOCAL=1: tylko testy na komputerze (serwer plików na 127.0.0.1).
const FETCH_S = 280;
function fetch_target(string $url): array {
  $local = getenv('LIB_FETCH_LOCAL') === '1';
  $u = parse_url($url);
  $scheme = strtolower((string) ($u['scheme'] ?? ''));
  $host = strtolower((string) ($u['host'] ?? ''));
  if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($u['user']) || preg_match('/[\x00-\x20\x7f]/', $url)) throw new InvalidArgumentException('Nieprawidłowy link.');
  $port = $u['port'] ?? ($scheme === 'https' ? 443 : 80);
  if (!$local && !in_array($port, [80, 443], true)) throw new InvalidArgumentException('Nieprawidłowy link: niedozwolony port.');
  $ips = gethostbynamel($host) ?: [];
  if (!$ips) throw new InvalidArgumentException("Nie znaleziono serwera: $host");
  foreach ($ips as $ip) {
    $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
      && (ip2long($ip) & 0xFFC00000) !== ip2long('100.64.0.0') && (ip2long($ip) >> 28) !== 14; // sieć operatora, multicast
    if (!$public && !$local) throw new InvalidArgumentException('Link prowadzi do sieci prywatnej.');
  }
  $path = ($u['path'] ?? '/') . (isset($u['query']) ? "?{$u['query']}" : '');
  return ['addr' => "$scheme://{$ips[0]}:$port$path", 'host' => $host, 'header' => $host . (isset($u['port']) ? ":$port" : ''), 'base' => "$scheme://$host" . (isset($u['port']) ? ":$port" : ''), 'path' => $u['path'] ?? '/'];
}
function fetch_open(string $url, int $until): array {
  for ($hop = 0; $hop < 6; $hop++) {
    $t = fetch_target($url);
    $ctx = stream_context_create([
      'http' => ['method' => 'GET', 'follow_location' => 0, 'ignore_errors' => true, 'protocol_version' => 1.1, 'timeout' => 30,
        'header' => ["Host: {$t['header']}", 'User-Agent: Mozilla/5.0', 'Accept: */*', 'Connection: close']],
      'ssl' => ['peer_name' => $t['host'], 'verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $fh = @fopen($t['addr'], 'rb', false, $ctx);
    if (!$fh) throw new InvalidArgumentException("Nie mogę połączyć się z: {$t['host']}");
    $code = 0; $h = [];
    foreach (stream_get_meta_data($fh)['wrapper_data'] ?? [] as $line) {
      if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $code = (int) $m[1]; $h = []; }
      elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
    }
    if ($code >= 300 && $code < 400 && !empty($h['location'])) {
      fclose($fh);
      $to = $h['location'];
      $url = preg_match('#^https?://#i', $to) ? $to : (str_starts_with($to, '//') ? strstr($t['base'], '//', true) . $to
        : $t['base'] . (str_starts_with($to, '/') ? $to : rtrim(substr($t['path'], 0, (int) strrpos($t['path'], '/')), '/') . "/$to"));
      if (time() > $until) break;
      continue;
    }
    if ($code !== 200) { fclose($fh); throw new InvalidArgumentException("Strona odpowiedziała błędem $code."); }
    return [$fh, $h, $t];
  }
  throw new InvalidArgumentException('Za dużo przekierowań.');
}
// nazwa z nagłówka albo z adresu; bez znanego rozszerzenia: z typu pliku
function fetch_name(array $h, string $path, string $host, string $mime): string {
  $d = $h['content-disposition'] ?? '';
  $name = preg_match("/filename\*\s*=\s*UTF-8''([^;]+)/i", $d, $m) ? rawurldecode(trim($m[1], " \"")) : (preg_match('/filename\s*=\s*(?:"([^"]*)"|([^;]+))/i', $d, $m) ? trim($m[1] ?: ($m[2] ?? '')) : '');
  if ($name === '') $name = rawurldecode(basename($path));
  if (!preg_match('//u', $name)) $name = ''; // nie UTF-8
  $name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '', $name) ?? '');
  if (preg_match('/^.*?(.{1,180})$/us', $name, $m)) $name = $m[1]; // koniec z rozszerzeniem
  if ($name === '') $name = $host;
  $ext = $mime === 'application/octet-stream' ? false : array_search($mime, MIME, true);
  if (!isset(MIME[strtolower(pathinfo($name, PATHINFO_EXTENSION))]) && $ext) $name .= ".$ext";
  return $name;
}
if ($a === 'fetch') {
  $id = (string) ($_GET['id'] ?? '');
  if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id)) fail(400, 'Nieprawidłowe id wysyłki.');
  if (!ini_get('allow_url_fopen')) fail(501, 'Serwer nie pozwala pobierać plików z sieci.');
  $b = json_decode((string) file_get_contents('php://input'), true) ?: [];
  @set_time_limit(FETCH_S + 20);
  $until = time() + FETCH_S;
  $part = "$TMP/$id.part";
  try {
    [$in, $h, $t] = fetch_open((string) ($b['url'] ?? ''), $until);
    $mime = strtolower(trim(explode(';', $h['content-type'] ?? '')[0]));
    if ($mime === 'text/html' || $mime === 'application/xhtml+xml') throw new InvalidArgumentException('Link prowadzi do strony, nie do pliku.');
    $len = isset($h['content-length']) && !isset($h['transfer-encoding']) ? (int) $h['content-length'] : 0;
    $free = @disk_free_space($LIB);
    if ($len > MAX_FILE) throw new InvalidArgumentException('Plik za duży (najwyżej 2 GB).');
    if ($free !== false && $free < $len * 2) throw new InvalidArgumentException('Brak miejsca na serwerze.');
    $dst = fopen($part, 'wb');
    for ($size = 0; !feof($in);) {
      $buf = fread($in, 1 << 18);
      if ($buf === false || stream_get_meta_data($in)['timed_out']) throw new InvalidArgumentException('Pobieranie przerwane.');
      if (time() > $until) throw new InvalidArgumentException('Pobieranie trwa za długo: pobierz plik i wgraj go z dysku.');
      $size += strlen($buf);
      if ($size > MAX_FILE) throw new InvalidArgumentException('Plik za duży (najwyżej 2 GB).');
      if (fwrite($dst, $buf) !== strlen($buf)) throw new InvalidArgumentException('Brak miejsca na serwerze.');
    }
    fclose($dst);
    if ($size === 0 || ($len && $size !== $len)) throw new InvalidArgumentException($size ? 'Pobieranie przerwane.' : 'Pusty plik.');
  } catch (InvalidArgumentException $e) { @unlink($part); fail(422, $e->getMessage()); }
  file_put_contents("$TMP/$id.json", json_encode(['done' => 1, 'size' => $size, 'n' => 1]));
  out(200, ['name' => fetch_name($h, $t['path'], $t['host'], $mime), 'mime' => $mime, 'size' => $size]);
}
if ($a === 'part') {
  $id = (string) ($_GET['id'] ?? '');
  if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id) || !is_file("$TMP/$id.json") || !is_file("$TMP/$id.part")) fail(404, 'Nie ma takiej wysyłki.');
  header('Content-Type: application/octet-stream');
  header('X-Content-Type-Options: nosniff');
  header('Cache-Control: no-store');
  header('Content-Length: ' . filesize("$TMP/$id.part"));
  @set_time_limit(0);
  while (ob_get_level()) ob_end_clean();
  readfile("$TMP/$id.part");
  exit;
}

// --- zatwierdzenie: hash treści, plik do blobs (raz), wpis w indeksie
if ($a === 'commit') {
  $id = (string) ($_GET['id'] ?? '');
  if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id)) fail(400, 'Nieprawidłowe id wysyłki.');
  $part = "$TMP/$id.part";
  $state = is_file("$TMP/$id.json") ? json_decode((string) file_get_contents("$TMP/$id.json"), true) : null;
  if (!$state || $state['done'] !== $state['n'] || !is_file($part)) fail(400, 'Wysyłka niepełna.');
  $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
  try { $name = clean_name($body['name'] ?? ''); } catch (Throwable $e) { fail(400, $e->getMessage()); }
  @set_time_limit(300);
  $hash = hash_file('sha256', $part);
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  if (!isset(MIME[$ext])) $ext = 'bin';
  $blob = "$hash.$ext";
  $dst = blob_path($LIB, $blob);
  if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0700, true);
  if (is_file($dst)) unlink($part); else rename($part, $dst);
  @unlink("$TMP/$id.json");
  $thumb = save_thumb($LIB, $body['thumb'] ?? null);
  $meta = is_array($body['meta'] ?? null) ? $body['meta'] : [];
  if (strlen(json_encode($meta)) > 16384) $meta = [];
  try {
    $res = with_index($LIB, function (array &$idx) use ($name, $body, $hash, $blob, $thumb, $meta, $state) {
      $folder = folder_ok($idx, $body['folder'] ?? null);
      foreach ($idx['files'] as $f) if ($f['hash'] === $hash && empty($f['trashed']) && empty($f['project'])) return ['file' => $f, 'dup' => true];
      $mime = (string) ($body['mime'] ?? '');
      $f = ['id' => new_id(), 'name' => $name, 'folder' => $folder, 'hash' => $hash, 'blob' => $blob, 'thumb' => $thumb,
        'mime' => preg_match('#^[a-z]+/[a-z0-9.+-]{1,80}$#i', $mime) ? $mime : '', 'size' => $state['size'], 'date' => time(), 'meta' => $meta, 'trashed' => 0];
      $idx['files'][] = $f;
      return ['file' => $f, 'dup' => false];
    });
  } catch (InvalidArgumentException $e) { fail(400, $e->getMessage()); }
  out(200, $res);
}

// --- projekt: wysłana treść jako nowa wersja. Serwer nie nadpisuje nowszej wersji niż ta, od której zaczął piszący (base), chyba że force
if ($a === 'project_save') {
  $id = (string) ($_GET['id'] ?? '');
  if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $id)) fail(400, 'Nieprawidłowe id wysyłki.');
  $part = "$TMP/$id.part";
  $state = is_file("$TMP/$id.json") ? json_decode((string) file_get_contents("$TMP/$id.json"), true) : null;
  if (!$state || $state['done'] !== $state['n'] || !is_file($part)) fail(400, 'Wysyłka niepełna.');
  $b = json_decode((string) file_get_contents('php://input'), true) ?: [];
  $bad = function (int $code, string $msg, array $more = []) use ($part, $TMP, $id): never { @unlink($part); @unlink("$TMP/$id.json"); out($code, ['error' => $msg] + $more); };
  if ($state['size'] > PROJECT_MAX) $bad(413, 'Projekt za duży (najwyżej 64 MB).');
  $raw = (string) file_get_contents($part);
  if (!str_contains(substr($raw, 0, 300), '"trasy-pro-project"') || !json_validate($raw)) $bad(400, 'To nie jest projekt Trasy Studio.');
  unset($raw);
  $pid = (string) ($b['pid'] ?? '');
  if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/', $pid)) $bad(400, 'Nieprawidłowe id projektu.');
  $hash = hash_file('sha256', $part);
  $blobs = blob_list($b['blobs'] ?? []);
  if (count($blobs) > 2000) $bad(400, 'Za dużo plików.');
  $thumb = save_thumb($LIB, $b['thumb'] ?? null);
  $meta = is_array($b['meta'] ?? null) && strlen(json_encode($b['meta'])) <= 4096 ? $b['meta'] : [];
  try {
    $name = isset($b['name']) ? project_name($b['name']) : null;
    $res = with_index($LIB, function (array &$idx) use ($LIB, $part, $b, $name, $pid, $hash, $blobs, $thumb, $meta, $state) {
      $fid = (string) ($b['file'] ?? '');
      $force = !empty($b['force']);
      if ($fid !== '') {
        $i = array_search($fid, array_column($idx['files'], 'id'), true);
        if ($i === false || empty($idx['files'][$i]['project']) || !empty($idx['files'][$i]['trashed'])) return ['gone' => true];
        if (!$force && $idx['files'][$i]['project']['rev'] !== (int) ($b['base'] ?? 0)) return ['conflict' => public_file($idx['files'][$i])];
      } else {
        $live = live_project($idx, $pid);
        if ($live) return ['conflict' => public_file($live)];
        $folder = folder_ok($idx, $b['folder'] ?? null);
        if ($folder === null && !empty($b['folder_name'])) { // domyślny folder projektów na głównym poziomie: istniejący albo nowy
          $want = clean_name($b['folder_name']);
          foreach ($idx['folders'] as $x) if ($x['name'] === $want && $x['parent'] === null && empty($x['trashed'])) $folder = $x['id'];
          if ($folder === null) { $folder = new_id(); $idx['folders'][] = ['id' => $folder, 'name' => $want, 'parent' => null, 'trashed' => 0]; }
        }
        $idx['files'][] = ['id' => new_id(), 'name' => $name ?? 'Projekt.json', 'folder' => $folder, 'hash' => $hash, 'blob' => '', 'thumb' => null, 'mime' => 'application/json',
          'size' => 0, 'date' => 0, 'meta' => [], 'trashed' => 0, 'project' => ['id' => $pid, 'rev' => 0, 'author' => '', 'versions' => []]];
        $i = count($idx['files']) - 1;
      }
      $dst = "$LIB/projects/$hash.json";
      if (!is_file($dst) && !copy($part, $dst)) throw new RuntimeException('Brak miejsca na serwerze.');
      $f = $idx['files'][$i];
      $p = $f['project'];
      $p['rev']++;
      $p['author'] = short_text($b['author'] ?? '', 60);
      $p['versions'][] = ['rev' => $p['rev'], 'date' => time(), 'author' => $p['author'], 'size' => $state['size'], 'hash' => $hash, 'blobs' => $blobs];
      $p['versions'] = array_slice($p['versions'], -PROJECT_VERSIONS);
      if ($name !== null) $f['name'] = $name;
      if ($thumb) $f['thumb'] = $thumb;
      $idx['files'][$i] = $f = array_merge($f, ['hash' => $hash, 'size' => $state['size'], 'date' => time(), 'meta' => $meta, 'project' => $p]);
      $idx['usage'][$f['project']['id']] = ['name' => preg_replace('/\.json$/i', '', $f['name']), 'date' => time(), 'blobs' => $blobs, 'lib' => true];
      clean_projects($idx, $LIB);
      return ['file' => public_file($f)];
    });
  } catch (InvalidArgumentException $e) { $bad(400, $e->getMessage()); } catch (RuntimeException $e) { $bad(507, $e->getMessage()); }
  if (isset($res['gone'])) $bad(410, 'Projektu nie ma już w Bibliotece (kosz albo usunięty).');
  if (isset($res['conflict'])) $bad(409, 'W Bibliotece jest nowsza wersja tego projektu.', $res);
  @unlink($part); @unlink("$TMP/$id.json");
  out(200, $res);
}

// --- rejestr użycia: projekt → pliki Biblioteki (pusta lista usuwa projekt z rejestru)
if ($a === 'usage') {
  $b = json_decode((string) file_get_contents('php://input'), true) ?: [];
  $pid = (string) ($b['project']['id'] ?? '');
  if (!preg_match('/^[A-Za-z0-9_-]{4,64}$/', $pid)) fail(400, 'Nieprawidłowe id projektu.');
  $blobs = blob_list($b['blobs'] ?? []);
  if (count($blobs) > 2000) fail(400, 'Za dużo plików.');
  $name = preg_match('/^.{1,120}/us', trim((string) ($b['project']['name'] ?? '')), $m) ? $m[0] : $pid;
  with_index($LIB, function (array &$idx) use ($pid, $name, $blobs) {
    if ($blobs) $idx['usage'][$pid] = ['name' => $name, 'date' => time(), 'blobs' => $blobs] + (live_project($idx, $pid) ? ['lib' => true] : []);
    else unset($idx['usage'][$pid]);
  });
  out(200, ['project' => $pid, 'blobs' => count($blobs)]);
}

// --- zmiany drzewa: zawsze cały indeks w odpowiedzi
if ($a === 'op') {
  $b = json_decode((string) file_get_contents('php://input'), true) ?: [];
  try {
    $created = null;
    $idx = with_index($LIB, function (array &$idx) use ($b, $LIB, &$created) {
      $ids = array_map('strval', (array) ($b['ids'] ?? []));
      $isFolder = fn($id) => in_array($id, array_column($idx['folders'], 'id'), true);
      switch ($b['op'] ?? '') {
        case 'mkdir':
          $created = new_id();
          $idx['folders'][] = ['id' => $created, 'name' => clean_name($b['name'] ?? ''), 'parent' => folder_ok($idx, $b['parent'] ?? null), 'trashed' => 0];
          break;
        case 'rename':
          $name = clean_name($b['name'] ?? '');
          foreach (['folders', 'files'] as $k) foreach ($idx[$k] as &$x) if ($x['id'] === ($b['id'] ?? '')) $x['name'] = isset($x['project']) ? project_name($name) : $name;
          unset($x);
          break;
        case 'move':
          $to = folder_ok($idx, $b['folder'] ?? null);
          $moving = array_values(array_filter($ids, $isFolder));
          if ($to !== null && in_array($to, subtree($idx, $moving), true)) throw new InvalidArgumentException('Folderu nie można przenieść do niego samego.');
          foreach ($idx['folders'] as &$x) if (in_array($x['id'], $ids, true)) $x['parent'] = $to;
          foreach ($idx['files'] as &$x) if (in_array($x['id'], $ids, true)) $x['folder'] = $to;
          unset($x);
          break;
        case 'trash':
        case 'restore':
          $t = $b['op'] === 'trash' ? time() : 0;
          foreach (['folders', 'files'] as $k) foreach ($idx[$k] as &$x) if (in_array($x['id'], $ids, true)) {
            $x['trashed'] = $t;
            if ($t === 0 && $k === 'files' && $x['folder'] !== null && !in_array($x['folder'], array_column($idx['folders'], 'id'), true)) $x['folder'] = null;
            if ($t === 0 && $k === 'folders' && $x['parent'] !== null && !in_array($x['parent'], array_column($idx['folders'], 'id'), true)) $x['parent'] = null;
          }
          unset($x);
          break;
        case 'purge':
          $folders = subtree($idx, array_values(array_filter($ids, $isFolder)));
          $files = array_column(array_filter($idx['files'], fn($f) => in_array($f['id'], $ids, true) || in_array($f['folder'], $folders, true)), 'id');
          drop($idx, $LIB, $files, $folders);
          break;
        case 'project_copy':
        case 'project_restore':
          $i = array_search((string) ($b['id'] ?? ''), array_column($idx['files'], 'id'), true);
          if ($i === false || empty($idx['files'][$i]['project'])) throw new InvalidArgumentException('Nie ma takiego projektu w Bibliotece.');
          $f = $idx['files'][$i];
          $rev = $b['op'] === 'project_copy' ? $f['project']['rev'] : (int) ($b['rev'] ?? 0);
          $v = array_values(array_filter($f['project']['versions'], fn($x) => $x['rev'] === $rev))[0] ?? null;
          if (!$v) throw new InvalidArgumentException('Nie ma już tej wersji projektu.');
          $v = ['rev' => $b['op'] === 'project_copy' ? 1 : $f['project']['rev'] + 1, 'date' => time(), 'author' => short_text($b['author'] ?? '', 60)] + $v;
          $f = array_merge($f, ['hash' => $v['hash'], 'size' => $v['size'], 'date' => time()]);
          if ($b['op'] === 'project_copy') { // kopia to osobny projekt: nowe id, własne wersje, bez komentarzy
            $created = $f['id'] = new_id();
            $f['name'] = project_name($b['name'] ?? $f['name']);
            $f['project'] = ['id' => 'p-' . new_id() . new_id(), 'rev' => 1, 'author' => $v['author'], 'versions' => [$v]];
            unset($f['comments']);
            $idx['files'][] = $f;
          } else {
            $f['project'] = ['id' => $f['project']['id'], 'rev' => $v['rev'], 'author' => $v['author'], 'versions' => array_slice([...$f['project']['versions'], $v], -PROJECT_VERSIONS)];
            $idx['files'][$i] = $f;
          }
          $idx['usage'][$f['project']['id']] = ['name' => preg_replace('/\.json$/i', '', $f['name']), 'date' => time(), 'blobs' => $v['blobs'], 'lib' => true];
          break;
        case 'comment':
        case 'comment_done':
        case 'comment_delete':
          $i = array_search((string) ($b['id'] ?? ''), array_column($idx['files'], 'id'), true);
          if ($i === false) throw new InvalidArgumentException('Nie ma takiego pliku.');
          $list = $idx['files'][$i]['comments'] ?? [];
          $cid = (string) ($b['comment'] ?? '');
          $n = $cid === '' ? false : array_search($cid, array_column($list, 'id'), true);
          if ($n === false && ($cid !== '' || $b['op'] !== 'comment')) throw new InvalidArgumentException('Nie ma już tego komentarza.');
          if ($b['op'] === 'comment_delete') array_splice($list, $n, 1);
          elseif ($b['op'] === 'comment_done') $list[$n]['done'] = !empty($b['done']);
          else {
            $text = trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u', '', (string) ($b['text'] ?? '')) ?? '');
            if (!preg_match('/^.{1,2000}$/us', $text)) throw new InvalidArgumentException('Komentarz: od 1 do 2000 znaków.');
            if ($n === false && count($list) >= 500) throw new InvalidArgumentException('Za dużo komentarzy przy tym pliku (najwyżej 500).');
            $author = preg_match('/^.{1,60}/us', trim(preg_replace('/[\x00-\x1f\x7f]/u', '', (string) ($b['author'] ?? '')) ?? ''), $m) ? $m[0] : '';
            $num = fn(string $k, float $max) => is_numeric($b[$k] ?? null) && is_finite((float) $b[$k]) ? round(min(max((float) $b[$k], 0), $max), 4) : null;
            $c = ['text' => $text, 'author' => $author, 'x' => $num('x', 1), 'y' => $num('y', 1), 't' => $num('t', 86400)];
            if ($n === false) $list[] = ['id' => new_id(), 'date' => time(), 'done' => false] + $c;
            else $list[$n] = $c + $list[$n];
          }
          $idx['files'][$i]['comments'] = $list;
          break;
        default:
          throw new InvalidArgumentException('Nieznana operacja.');
      }
      return $idx;
    });
  } catch (InvalidArgumentException $e) { fail(400, $e->getMessage()); }
  out(200, public_index($idx) + ($created ? ['created' => $created] : []));
}

fail(400, 'Nieznana akcja.');
