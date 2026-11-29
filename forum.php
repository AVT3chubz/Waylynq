<?php
/* ==========================================================================
   WayLynQ Forum API  ·  forum.php
   --------------------------------------------------------------------------
   Upload this file next to api.php (the site root, e.g. public_html/).
   Requirements: PHP 7.4+ with pdo_sqlite (on by default at Hostinger) and
   either the curl extension or allow_url_fopen.

   WHO CAN DO WHAT
     Anyone        read categories, threads, replies, search
     Signed in     ask, reply, vote, report, mark the answer on own question,
                   delete own posts
     Admins        everything above, plus Announcements, pin/lock, delete any
                   post, read and resolve reports  (see FORUM_ADMIN_EMAILS)

   HOW SIGN-IN IS CHECKED
     forum.php never sees passwords and keeps no sessions of its own. For a
     write it asks your account service "who is this?" by calling
     api.php?action=me with the visitor's own session cookie, and trusts the
     answer. If your api.php lives somewhere else, set FORUM_ACCOUNT_API.

   DATA
     One SQLite file. By default it is created in ./forum-data/ with an
     .htaccess that blocks web access. Moving it above public_html is better
     still: change FORUM_DB_PATH, e.g. dirname(__DIR__) . '/forum-data/forum.sqlite'
   ========================================================================== */
declare(strict_types=1);

/* ---------------- configuration ---------------- */
const FORUM_DB_PATH      = __DIR__ . '/forum-data/forum.sqlite';
const FORUM_ACCOUNT_API  = '';          // '' = this site's /api.php
const FORUM_ADMIN_EMAILS = [];          // e.g. ['you@yourdomain.com']
const FORUM_PAGE_SIZE    = 20;

const FORUM_CATS = [
    'news'   => ['name' => 'Announcements',    'staff' => true],
    'ask'    => ['name' => 'Questions',        'staff' => false],
    'guides' => ['name' => 'Guides & how-tos', 'staff' => false],
    'routes' => ['name' => 'Route recipes',    'staff' => false],
    'map'    => ['name' => 'Map issues',       'staff' => false],
    'ideas'  => ['name' => 'Ideas & feedback', 'staff' => false],
];
const FORUM_MODES = ['driving', 'cycling', 'foot', 'fly'];

/* ---------------- response helpers ---------------- */
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

function out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data + ['ok' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------------- database ---------------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!extension_loaded('pdo_sqlite')) fail('The forum needs the pdo_sqlite PHP extension. Turn it on in your hosting panel.', 500);
    $dir = dirname(FORUM_DB_PATH);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0750, true)) fail('The forum could not create its data folder. Check folder permissions.', 500);
    }
    if (!file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    $fresh = !file_exists(FORUM_DB_PATH);
    $pdo = new PDO('sqlite:' . FORUM_DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 4000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS threads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cat TEXT NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL,
        tags TEXT NOT NULL DEFAULT '', stops TEXT NOT NULL DEFAULT '', mode TEXT NOT NULL DEFAULT '',
        user_id TEXT NOT NULL, user_name TEXT NOT NULL, official INTEGER NOT NULL DEFAULT 0,
        pinned INTEGER NOT NULL DEFAULT 0, locked INTEGER NOT NULL DEFAULT 0,
        votes INTEGER NOT NULL DEFAULT 0, replies INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
        solved_reply INTEGER, created INTEGER NOT NULL, updated INTEGER NOT NULL,
        last_activity INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0
      );
      CREATE INDEX IF NOT EXISTS t_cat ON threads(cat, deleted, last_activity);
      CREATE INDEX IF NOT EXISTS t_act ON threads(deleted, last_activity);
      CREATE TABLE IF NOT EXISTS replies (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        thread_id INTEGER NOT NULL, body TEXT NOT NULL,
        user_id TEXT NOT NULL, user_name TEXT NOT NULL, official INTEGER NOT NULL DEFAULT 0,
        votes INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0
      );
      CREATE INDEX IF NOT EXISTS r_thread ON replies(thread_id, deleted, created);
      CREATE TABLE IF NOT EXISTS votes (
        user_id TEXT NOT NULL, kind TEXT NOT NULL, item_id INTEGER NOT NULL, created INTEGER NOT NULL,
        PRIMARY KEY (user_id, kind, item_id)
      );
      CREATE TABLE IF NOT EXISTS reports (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id TEXT NOT NULL, user_name TEXT NOT NULL, kind TEXT NOT NULL, item_id INTEGER NOT NULL,
        reason TEXT NOT NULL, created INTEGER NOT NULL, resolved INTEGER NOT NULL DEFAULT 0
      );
      CREATE TABLE IF NOT EXISTS ratelog (user_id TEXT NOT NULL, act TEXT NOT NULL, at INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS rl ON ratelog(user_id, act, at);
    ");
    if ($fresh) seed($pdo);
    return $pdo;
}

/* The forum opens with a few posts from the team, so the first visitor finds
   instructions rather than an empty room. Nothing here pretends to be a user. */
function seed(PDO $pdo): void
{
    $now = time();
    $posts = [
        ['news', 'Welcome to the WayLynQ Forum', "This is the place to ask questions, share what you have learned and trade route recipes with other drivers.\n\n**Where to post**\n- **Questions**: something is not working, or you are not sure how to do it\n- **Guides & how-tos**: step-by-step instructions you want to share\n- **Route recipes**: multi-stop trips other people can open in the Trip Planner\n- **Map issues**: wrong roads, turn restrictions, closures, bad addresses\n- **Ideas & feedback**: what would make WayLynQ better\n\n**House rules**\n1. Be kind. Everyone was new once.\n2. Search before you ask. Your answer may already be here, or in the FAQ.\n3. Never post your password, home address or anything you would not say out loud.\n4. Mark the reply that solved your question, so the next person finds it fast.", 'welcome,rules', 1],
        ['ask', 'How to ask a question that gets answered', "Good questions get answered quickly. Include:\n\n1. **What you were trying to do**: \"Plan a trip from Boston to Portland with a charging stop\"\n2. **What happened instead**: the exact message, or what the map showed\n3. **Your setup**: phone or car browser, 2D or 3D map, signed in or not\n\nWhen someone solves it, open their reply and choose **Mark as answer**. The thread then shows as solved for everyone.", 'how-to,start-here', 1],
        ['routes', 'How to share a route recipe', "A route recipe is a multi-stop trip anyone can open in the Trip Planner with one tap.\n\n1. Choose **Ask or share**, then **Route recipe**\n2. Add the stops in order. Town names, addresses and landmarks all work\n3. Pick how you travel: car, cycle, walk or flight\n4. In the details, say **why** the route works: the charger that is always free, the scenic detour, the exit to avoid at rush hour\n\nPeople can vote recipes up, so the best ones rise to the top.", 'how-to,trip-planner', 1],
    ];
    $st = $pdo->prepare('INSERT INTO threads (cat,title,body,tags,user_id,user_name,official,pinned,created,updated,last_activity) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($posts as $i => $p) {
        $t = $now - (count($posts) - $i) * 60;
        $st->execute([$p[0], $p[1], $p[2], $p[3], 'team', 'WayLynQ Team', 1, $p[4], $t, $t, $t]);
    }
}

/* ---------------- who is calling ---------------- */
function account_api_url(): string
{
    if (FORUM_ACCOUNT_API !== '') return FORUM_ACCOUNT_API;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    /* SERVER_NAME comes from the server config, not the visitor, so a forged
       Host header cannot point this request somewhere else. */
    $host = (string)($_SERVER['SERVER_NAME'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.\-]+$/', $host)) $host = 'localhost';
    $port = (int)($_SERVER['SERVER_PORT'] ?? 0);
    $hostPort = $host . (($port && $port !== 80 && $port !== 443) ? ':' . $port : '');
    return ($https ? 'https' : 'http') . '://' . $hostPort . '/api.php';
}

function http_get_json(string $url, array $headers): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) return null;
        $j = json_decode((string)$body, true);
        if (!is_array($j)) return null;
        $j['__status'] = $code;
        return $j;
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'GET', 'timeout' => 6, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => implode("\r\n", $headers),
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) return null;
    $j = json_decode($body, true);
    if (!is_array($j)) return null;
    $code = 200;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    }
    $j['__status'] = $code;
    return $j;
}

/** @return array|null  ['id','name','email','admin'] or null for a guest */
function current_user(): ?array
{
    static $done = false, $user = null;
    if ($done) return $user;
    $done = true;
    $cookie = (string)($_SERVER['HTTP_COOKIE'] ?? '');
    if ($cookie === '') return null;
    $headers = [
        'Accept: application/json',
        'Cookie: ' . str_replace(["\r", "\n"], '', $cookie),
        'User-Agent: ' . str_replace(["\r", "\n"], '', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'WayLynQ-Forum')),
        'X-Forwarded-For: ' . str_replace(["\r", "\n"], '', (string)($_SERVER['REMOTE_ADDR'] ?? '')),
        'X-WayLynQ-Forum: 1',
    ];
    $sep = strpos(account_api_url(), '?') === false ? '?' : '&';
    $r = http_get_json(account_api_url() . $sep . 'action=me&_=' . time(), $headers);
    if (!$r || empty($r['ok']) || empty($r['user']) || !isset($r['user']['id'])) return null;
    $u = $r['user'];
    $email = strtolower(trim((string)($u['email'] ?? '')));
    $name = trim(preg_replace('/\s+/u', ' ', (string)($u['name'] ?? '')));
    if ($name === '') $name = 'Driver';
    $user = [
        'id' => 'u' . preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$u['id']),
        'name' => mb_substr($name, 0, 60),
        'email' => $email,
        'admin' => $email !== '' && in_array($email, array_map('strtolower', FORUM_ADMIN_EMAILS), true),
    ];
    return $user;
}

function require_user(): array
{
    $u = current_user();
    if (!$u) fail('Sign in to do that.', 401, ['signin' => true]);
    return $u;
}

/* ---------------- request helpers ---------------- */
function require_post(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') fail('Use POST for this action.', 405);
    /* A cross-site page cannot send JSON here without the browser asking
       first, and an Origin from another site is refused outright. */
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && $origin !== 'null') {
        $oh = parse_url($origin, PHP_URL_HOST);
        $hh = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
        if (!$oh || strcasecmp((string)$oh, (string)$hh) !== 0) fail('Requests from other sites are not accepted.', 403);
    }
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) fail('Send JSON.', 415);
    $raw = file_get_contents('php://input', false, null, 0, 65536);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) fail('That request was not valid JSON.');
    return $j;
}

function clean_text($s, int $max): string
{
    $s = (string)$s;
    if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    $s = preg_replace("/\n{4,}/", "\n\n\n", $s);
    return mb_substr(trim($s), 0, $max);
}

function clean_tags($tags): string
{
    if (is_string($tags)) $tags = preg_split('/[,\s]+/', $tags);
    if (!is_array($tags)) return '';
    $outTags = [];
    foreach ($tags as $t) {
        $t = strtolower(trim((string)$t, " #\t"));
        $t = preg_replace('/[^a-z0-9\-]/', '', str_replace(' ', '-', $t));
        $t = trim(substr($t, 0, 24), '-');
        if ($t !== '' && !in_array($t, $outTags, true)) $outTags[] = $t;
        if (count($outTags) >= 5) break;
    }
    return implode(',', $outTags);
}

function rate_limit(string $userId, string $act, int $max, int $windowSec): void
{
    $pdo = db();
    $since = time() - $windowSec;
    $st = $pdo->prepare('SELECT COUNT(*) FROM ratelog WHERE user_id = ? AND act = ? AND at > ?');
    $st->execute([$userId, $act, $since]);
    if ((int)$st->fetchColumn() >= $max) {
        $mins = max(1, (int)ceil($windowSec / 60));
        fail("You're doing that a lot. Please wait a few minutes and try again (limit $max per $mins min).", 429);
    }
    $pdo->prepare('INSERT INTO ratelog (user_id, act, at) VALUES (?,?,?)')->execute([$userId, $act, time()]);
    if (mt_rand(1, 50) === 1) $pdo->prepare('DELETE FROM ratelog WHERE at < ?')->execute([time() - 86400 * 2]);
}

function excerpt(string $body, int $len = 200): string
{
    $s = preg_replace('/[*`>#]+/', '', $body);
    $s = preg_replace('/^\s*(\d+\.|-)\s+/m', '', $s);
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $len ? rtrim(mb_substr($s, 0, $len - 1)) . '…' : $s;
}

function thread_row(array $t, bool $full = false): array
{
    $r = [
        'id' => (int)$t['id'], 'cat' => $t['cat'], 'title' => $t['title'],
        'tags' => $t['tags'] === '' ? [] : explode(',', $t['tags']),
        'user_id' => $t['user_id'], 'user_name' => $t['user_name'], 'official' => (bool)$t['official'],
        'pinned' => (bool)$t['pinned'], 'locked' => (bool)$t['locked'],
        'votes' => (int)$t['votes'], 'replies' => (int)$t['replies'], 'views' => (int)$t['views'],
        'solved' => $t['solved_reply'] !== null, 'created' => (int)$t['created'], 'last_activity' => (int)$t['last_activity'],
        'has_route' => $t['stops'] !== '',
    ];
    if ($full) {
        $r['body'] = $t['body'];
        $r['stops'] = $t['stops'] === '' ? [] : (json_decode($t['stops'], true) ?: []);
        $r['mode'] = $t['mode'];
        $r['solved_reply'] = $t['solved_reply'] === null ? null : (int)$t['solved_reply'];
    } else {
        $r['excerpt'] = excerpt($t['body']);
    }
    return $r;
}

function get_thread(int $id): array
{
    $st = db()->prepare('SELECT * FROM threads WHERE id = ? AND deleted = 0');
    $st->execute([$id]);
    $t = $st->fetch();
    if (!$t) fail('That thread was not found. It may have been deleted.', 404);
    return $t;
}

/* ---------------- actions ---------------- */
$action = (string)($_GET['action'] ?? '');

try {
    switch ($action) {

    case 'ping':
        db();
        out(['service' => 'waylynq-forum', 'version' => 1]);

    case 'whoami':
        $u = current_user();
        out(['user' => $u ? ['id' => $u['id'], 'name' => $u['name'], 'admin' => $u['admin']] : null]);

    case 'stats': {
        $pdo = db();
        $cats = [];
        foreach (FORUM_CATS as $id => $c) $cats[$id] = ['threads' => 0, 'replies' => 0, 'latest' => null];
        foreach ($pdo->query('SELECT cat, COUNT(*) n, SUM(replies) r, MAX(last_activity) a FROM threads WHERE deleted = 0 GROUP BY cat') as $row) {
            if (!isset($cats[$row['cat']])) continue;
            $cats[$row['cat']]['threads'] = (int)$row['n'];
            $cats[$row['cat']]['replies'] = (int)$row['r'];
        }
        $st = $pdo->prepare('SELECT id, title, last_activity FROM threads WHERE deleted = 0 AND cat = ? ORDER BY last_activity DESC LIMIT 1');
        foreach (array_keys($cats) as $id) {
            $st->execute([$id]);
            $l = $st->fetch();
            if ($l) $cats[$id]['latest'] = ['id' => (int)$l['id'], 'title' => $l['title'], 'at' => (int)$l['last_activity']];
        }
        $tags = [];
        foreach ($pdo->query("SELECT tags FROM threads WHERE deleted = 0 AND tags <> '' ORDER BY last_activity DESC LIMIT 400") as $row) {
            foreach (explode(',', $row['tags']) as $t) $tags[$t] = ($tags[$t] ?? 0) + 1;
        }
        arsort($tags);
        $tot = $pdo->query('SELECT COUNT(*) n, COALESCE(SUM(replies),0) r, SUM(CASE WHEN solved_reply IS NOT NULL THEN 1 ELSE 0 END) s FROM threads WHERE deleted = 0')->fetch();
        out([
            'cats' => $cats,
            'tags' => array_slice(array_map(fn($k, $v) => ['tag' => $k, 'n' => $v], array_keys($tags), $tags), 0, 14),
            'totals' => ['threads' => (int)$tot['n'], 'replies' => (int)$tot['r'], 'solved' => (int)$tot['s']],
        ]);
    }

    case 'list': {
        $pdo = db();
        $cat = (string)($_GET['cat'] ?? '');
        $sort = (string)($_GET['sort'] ?? 'latest');
        $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 80));
        $tag = clean_tags((string)($_GET['tag'] ?? ''));
        $page = max(1, min(500, (int)($_GET['page'] ?? 1)));
        $where = ['deleted = 0'];
        $args = [];
        if ($cat !== '') {
            if (!isset(FORUM_CATS[$cat])) fail('Unknown category.');
            $where[] = 'cat = ?'; $args[] = $cat;
        }
        if ($tag !== '') {
            $where[] = "(',' || tags || ',') LIKE ?"; $args[] = '%,' . explode(',', $tag)[0] . ',%';
        }
        if ($q !== '') {
            $words = array_slice(array_filter(preg_split('/\s+/u', $q)), 0, 6);
            foreach ($words as $w) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
                $where[] = "(title LIKE ? ESCAPE '\\' OR body LIKE ? ESCAPE '\\' OR tags LIKE ? ESCAPE '\\')";
                array_push($args, $like, $like, $like);
            }
        }
        if ($sort === 'unanswered') {
            $where[] = 'replies = 0'; $where[] = "cat IN ('ask','map')";
        }
        $pinFirst = ($q === '' && $tag === '' && $sort === 'latest' && $page === 1) ? 'pinned DESC, ' : '';
        $order = [
            'latest' => $pinFirst . 'last_activity DESC',
            'new' => 'created DESC',
            'top' => 'votes DESC, replies DESC, last_activity DESC',
            'unanswered' => 'created DESC',
        ][$sort] ?? ($pinFirst . 'last_activity DESC');
        $w = implode(' AND ', $where);
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM threads WHERE $w");
        $cnt->execute($args);
        $total = (int)$cnt->fetchColumn();
        $off = ($page - 1) * FORUM_PAGE_SIZE;
        $st = $pdo->prepare("SELECT * FROM threads WHERE $w ORDER BY $order LIMIT " . FORUM_PAGE_SIZE . " OFFSET $off");
        $st->execute($args);
        $rows = array_map(fn($t) => thread_row($t), $st->fetchAll());
        out(['threads' => $rows, 'total' => $total, 'page' => $page, 'has_more' => $off + count($rows) < $total]);
    }

    case 'thread': {
        $pdo = db();
        $id = (int)($_GET['id'] ?? 0);
        $t = get_thread($id);
        if (empty($_GET['noview'])) $pdo->prepare('UPDATE threads SET views = views + 1 WHERE id = ?')->execute([$id]);
        $t['views'] = (int)$t['views'] + 1;
        $st = $pdo->prepare('SELECT * FROM replies WHERE thread_id = ? AND deleted = 0 ORDER BY created ASC LIMIT 500');
        $st->execute([$id]);
        $replies = array_map(fn($r) => [
            'id' => (int)$r['id'], 'body' => $r['body'], 'user_id' => $r['user_id'], 'user_name' => $r['user_name'],
            'official' => (bool)$r['official'], 'votes' => (int)$r['votes'], 'created' => (int)$r['created'],
        ], $st->fetchAll());
        $me = current_user();
        $voted = ['thread' => false, 'replies' => []];
        if ($me) {
            $v = $pdo->prepare("SELECT kind, item_id FROM votes WHERE user_id = ? AND ((kind = 'thread' AND item_id = ?) OR (kind = 'reply' AND item_id IN (SELECT id FROM replies WHERE thread_id = ?)))");
            $v->execute([$me['id'], $id, $id]);
            foreach ($v->fetchAll() as $row) {
                if ($row['kind'] === 'thread') $voted['thread'] = true;
                else $voted['replies'][] = (int)$row['item_id'];
            }
        }
        out([
            'thread' => thread_row($t, true),
            'replies' => $replies,
            'me' => $me ? ['id' => $me['id'], 'name' => $me['name'], 'admin' => $me['admin']] : null,
            'voted' => $voted,
        ]);
    }

    case 'create': {
        $in = require_post();
        $me = require_user();
        $cat = (string)($in['cat'] ?? '');
        if (!isset(FORUM_CATS[$cat])) fail('Choose where this belongs.');
        if (FORUM_CATS[$cat]['staff'] && !$me['admin']) fail('Only the WayLynQ team can post Announcements.', 403);
        $title = clean_text($in['title'] ?? '', 140);
        $body = clean_text($in['body'] ?? '', 10000);
        if (mb_strlen($title) < 8) fail('Give it a title of at least 8 characters, so people know what it is about.');
        if (mb_strlen($body) < 20) fail('Add a little more detail: at least 20 characters.');
        $stops = '';
        $mode = '';
        if ($cat === 'routes') {
            $list = is_array($in['stops'] ?? null) ? $in['stops'] : [];
            $clean = [];
            foreach ($list as $s) {
                $s = clean_text($s, 120);
                if (mb_strlen($s) >= 2) $clean[] = $s;
                if (count($clean) >= 12) break;
            }
            if (count($clean) < 2) fail('A route recipe needs at least a start and a destination.');
            $stops = json_encode($clean, JSON_UNESCAPED_UNICODE);
            $mode = in_array($in['mode'] ?? '', FORUM_MODES, true) ? $in['mode'] : 'driving';
        }
        rate_limit($me['id'], 'thread', 5, 600);
        rate_limit($me['id'], 'thread-day', 25, 86400);
        $now = time();
        $pdo = db();
        $pdo->prepare('INSERT INTO threads (cat,title,body,tags,stops,mode,user_id,user_name,official,created,updated,last_activity) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$cat, $title, $body, clean_tags($in['tags'] ?? ''), $stops, $mode, $me['id'], $me['name'], $me['admin'] ? 1 : 0, $now, $now, $now]);
        out(['id' => (int)$pdo->lastInsertId()], 201);
    }

    case 'reply': {
        $in = require_post();
        $me = require_user();
        $t = get_thread((int)($in['thread_id'] ?? 0));
        if ($t['locked'] && !$me['admin']) fail('This thread is locked, so it cannot take new replies.', 403);
        $body = clean_text($in['body'] ?? '', 6000);
        if (mb_strlen($body) < 2) fail('Write a reply first.');
        rate_limit($me['id'], 'reply', 12, 300);
        $now = time();
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO replies (thread_id, body, user_id, user_name, official, created) VALUES (?,?,?,?,?,?)')
            ->execute([(int)$t['id'], $body, $me['id'], $me['name'], $me['admin'] ? 1 : 0, $now]);
        $rid = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE threads SET replies = replies + 1, last_activity = ? WHERE id = ?')->execute([$now, (int)$t['id']]);
        $pdo->commit();
        out(['id' => $rid], 201);
    }

    case 'vote': {
        $in = require_post();
        $me = require_user();
        $kind = ($in['kind'] ?? '') === 'reply' ? 'reply' : 'thread';
        $id = (int)($in['id'] ?? 0);
        $pdo = db();
        $table = $kind === 'reply' ? 'replies' : 'threads';
        $st = $pdo->prepare("SELECT user_id, votes FROM $table WHERE id = ? AND deleted = 0");
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) fail('That post was not found.', 404);
        if ($row['user_id'] === $me['id']) fail('You cannot vote for your own post.', 403);
        rate_limit($me['id'], 'vote', 120, 3600);
        $pdo->beginTransaction();
        $has = $pdo->prepare('SELECT 1 FROM votes WHERE user_id = ? AND kind = ? AND item_id = ?');
        $has->execute([$me['id'], $kind, $id]);
        if ($has->fetchColumn()) {
            $pdo->prepare('DELETE FROM votes WHERE user_id = ? AND kind = ? AND item_id = ?')->execute([$me['id'], $kind, $id]);
            $pdo->prepare("UPDATE $table SET votes = MAX(0, votes - 1) WHERE id = ?")->execute([$id]);
            $voted = false;
        } else {
            $pdo->prepare('INSERT INTO votes (user_id, kind, item_id, created) VALUES (?,?,?,?)')->execute([$me['id'], $kind, $id, time()]);
            $pdo->prepare("UPDATE $table SET votes = votes + 1 WHERE id = ?")->execute([$id]);
            $voted = true;
        }
        $pdo->commit();
        $st->execute([$id]);
        out(['voted' => $voted, 'votes' => (int)$st->fetch()['votes']]);
    }

    case 'solve': {
        $in = require_post();
        $me = require_user();
        $t = get_thread((int)($in['thread_id'] ?? 0));
        if ($t['user_id'] !== $me['id'] && !$me['admin']) fail('Only the person who asked can choose the answer.', 403);
        $rid = (int)($in['reply_id'] ?? 0);
        $st = db()->prepare('SELECT id FROM replies WHERE id = ? AND thread_id = ? AND deleted = 0');
        $st->execute([$rid, (int)$t['id']]);
        if (!$st->fetch()) fail('That reply was not found in this thread.', 404);
        $new = ((int)$t['solved_reply'] === $rid) ? null : $rid;
        db()->prepare('UPDATE threads SET solved_reply = ? WHERE id = ?')->execute([$new, (int)$t['id']]);
        out(['solved_reply' => $new]);
    }

    case 'delete': {
        $in = require_post();
        $me = require_user();
        $kind = ($in['kind'] ?? '') === 'reply' ? 'reply' : 'thread';
        $id = (int)($in['id'] ?? 0);
        $pdo = db();
        if ($kind === 'thread') {
            $t = get_thread($id);
            if ($t['user_id'] !== $me['id'] && !$me['admin']) fail('You can only delete your own posts.', 403);
            $pdo->prepare('UPDATE threads SET deleted = 1 WHERE id = ?')->execute([$id]);
        } else {
            $st = $pdo->prepare('SELECT * FROM replies WHERE id = ? AND deleted = 0');
            $st->execute([$id]);
            $r = $st->fetch();
            if (!$r) fail('That reply was not found.', 404);
            if ($r['user_id'] !== $me['id'] && !$me['admin']) fail('You can only delete your own posts.', 403);
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE replies SET deleted = 1 WHERE id = ?')->execute([$id]);
            $pdo->prepare('UPDATE threads SET replies = MAX(0, replies - 1), solved_reply = CASE WHEN solved_reply = ? THEN NULL ELSE solved_reply END WHERE id = ?')
                ->execute([$id, (int)$r['thread_id']]);
            $pdo->commit();
        }
        out(['deleted' => true]);
    }

    case 'report': {
        $in = require_post();
        $me = require_user();
        $kind = ($in['kind'] ?? '') === 'reply' ? 'reply' : 'thread';
        $reason = clean_text($in['reason'] ?? '', 300);
        if (mb_strlen($reason) < 3) fail('Say briefly what is wrong with this post.');
        rate_limit($me['id'], 'report', 10, 3600);
        db()->prepare('INSERT INTO reports (user_id, user_name, kind, item_id, reason, created) VALUES (?,?,?,?,?,?)')
            ->execute([$me['id'], $me['name'], $kind, (int)($in['id'] ?? 0), $reason, time()]);
        out(['reported' => true]);
    }

    case 'reports': {
        $me = require_user();
        if (!$me['admin']) fail('Only admins can see reports.', 403);
        $rows = db()->query("
          SELECT r.*, COALESCE(t.id, rp.thread_id) AS thread_id,
                 COALESCE(t.title, (SELECT title FROM threads WHERE id = rp.thread_id)) AS title
          FROM reports r
          LEFT JOIN threads t ON r.kind = 'thread' AND t.id = r.item_id
          LEFT JOIN replies rp ON r.kind = 'reply' AND rp.id = r.item_id
          WHERE r.resolved = 0 ORDER BY r.created DESC LIMIT 100")->fetchAll();
        out(['reports' => array_map(fn($r) => [
            'id' => (int)$r['id'], 'kind' => $r['kind'], 'item_id' => (int)$r['item_id'], 'reason' => $r['reason'],
            'by' => $r['user_name'], 'created' => (int)$r['created'],
            'thread_id' => $r['thread_id'] === null ? null : (int)$r['thread_id'], 'title' => $r['title'],
        ], $rows)]);
    }

    case 'resolve': {
        $in = require_post();
        $me = require_user();
        if (!$me['admin']) fail('Only admins can resolve reports.', 403);
        db()->prepare('UPDATE reports SET resolved = 1 WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
        out(['resolved' => true]);
    }

    case 'moderate': {
        $in = require_post();
        $me = require_user();
        if (!$me['admin']) fail('Only admins can pin or lock threads.', 403);
        $t = get_thread((int)($in['id'] ?? 0));
        $pinned = array_key_exists('pinned', $in) ? (int)(bool)$in['pinned'] : (int)$t['pinned'];
        $locked = array_key_exists('locked', $in) ? (int)(bool)$in['locked'] : (int)$t['locked'];
        db()->prepare('UPDATE threads SET pinned = ?, locked = ? WHERE id = ?')->execute([$pinned, $locked, (int)$t['id']]);
        out(['pinned' => (bool)$pinned, 'locked' => (bool)$locked]);
    }

    default:
        fail('Unknown forum action.', 400);
    }
} catch (Throwable $e) {
    if (db_in_tx()) { try { db()->rollBack(); } catch (Throwable $ignored) {} }
    error_log('WayLynQ forum: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    fail('The forum hit a server error. Please try again in a moment.', 500);
}

function db_in_tx(): bool
{
    try { return db()->inTransaction(); } catch (Throwable $e) { return false; }
}
