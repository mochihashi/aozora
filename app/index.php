<?php
declare(strict_types=1);

// 青空文庫ビューアー (PHP版)
// Catalog: official Aozora Bunko CSV (zip), cached under data/.
// Texts: XHTML from aozora.gr.jp, fetched on demand and cached under data/texts/.
// Reading position / settings / bookmarks live in the visitor's localStorage.

const CATALOG_URL = 'https://www.aozora.gr.jp/index_pages/list_person_all_extended_utf8.zip';
const CATALOG_MAX_AGE = 7 * 24 * 3600; // refresh weekly

$dataDir = __DIR__ . '/data';
$catalogFile = $dataDir . '/catalog.php';

$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($basePath !== '' && str_starts_with($path, $basePath)) {
    $path = substr($path, strlen($basePath)) ?: '/';
}
$path = '/' . trim($path, '/');
if ($path !== '/') {
    $path = rtrim($path, '/');
}

function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function url(string $p): string
{
    global $basePath;
    return $basePath . '/' . ltrim($p, '/');
}


// ---------------------------------------------------------------- http/zip
$GLOBALS['http_last_error'] = '';
function http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'aozora-viewer (personal site)',
        ]);
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $GLOBALS['http_last_error'] = 'curl code=' . $code . ' err=' . curl_error($ch);
        curl_close($ch);
        return ($data !== false && $code === 200) ? $data : null;
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 30,
        'header' => "User-Agent: aozora-viewer (personal site)\r\n",
    ]]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false) {
        $err = error_get_last();
        $GLOBALS['http_last_error'] = 'file_get_contents: ' . ($err['message'] ?? 'unknown');
        return null;
    }
    return $data;
}

/** Extract the first file from a zip archive held in memory. */
function zip_first_file(string $zipData): ?string
{
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'aozora');
        file_put_contents($tmp, $zipData);
        $zip = new ZipArchive();
        if ($zip->open($tmp) === true) {
            $data = $zip->getFromIndex(0);
            $zip->close();
            @unlink($tmp);
            return $data === false ? null : $data;
        }
        @unlink($tmp);
    }
    // Minimal fallback: parse the first local file header (stored/deflate).
    if (substr($zipData, 0, 4) !== "PK\x03\x04") {
        return null;
    }
    $head = unpack('Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen',
        substr($zipData, 0, 30));
    $offset = 30 + $head['namelen'] + $head['extralen'];
    $compressed = substr($zipData, $offset, $head['csize']);
    if ($head['method'] === 0) {
        return $compressed;
    }
    if ($head['method'] === 8) {
        $data = @gzinflate($compressed);
        return $data === false ? null : $data;
    }
    return null;
}

// ---------------------------------------------------------------- catalog
function fetch_catalog(string $catalogFile): ?array
{
    $zipData = http_get(CATALOG_URL);
    if ($zipData === null) {
        return null;
    }
    $csv = zip_first_file($zipData);
    if ($csv === null) {
        return null;
    }
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

    $works = [];
    $authors = [];
    $lines = preg_split('/\r\n|\n|\r/', $csv);
    $header = str_getcsv(array_shift($lines), ',', '"', '');
    $col = array_flip($header);
    foreach ($lines as $line) {
        if (trim($line) === '') {
            continue;
        }
        $r = str_getcsv($line, ',', '"', '');
        $get = static fn(string $k): string => trim($r[$col[$k]] ?? '');
        $workId = $get('作品ID');
        $personId = $get('人物ID');
        if ($workId === '') {
            continue;
        }
        if (!isset($works[$workId])) {
            $works[$workId] = [
                'id' => $workId,
                'title' => $get('作品名'),
                'title_reading' => $get('作品名読み'),
                'subtitle' => $get('副題'),
                'kana_type' => $get('文字遣い種別'),
                'copyright' => $get('作品著作権フラグ') === 'あり',
                'published' => $get('公開日'),
                'card_url' => $get('図書カードURL'),
                'xhtml_url' => $get('XHTML/HTMLファイルURL'),
                'authors' => [],
            ];
        }
        $name = trim($get('姓') . $get('名'));
        $role = $get('役割フラグ');
        if ($name !== '' && !in_array($name, array_column($works[$workId]['authors'], 'name'), true)) {
            $works[$workId]['authors'][] = ['id' => $personId, 'name' => $name, 'role' => $role];
        }
        if ($personId !== '' && !isset($authors[$personId])) {
            $authors[$personId] = [
                'id' => $personId,
                'name' => $name,
                'reading' => trim($get('姓読みソート用') . $get('名読みソート用')),
                'works' => [],
            ];
        }
        if ($personId !== '' && !in_array($workId, $authors[$personId]['works'], true)) {
            $authors[$personId]['works'][] = $workId;
        }
    }
    $catalog = ['fetched_at' => time(), 'works' => $works, 'authors' => $authors];
    @mkdir(dirname($catalogFile), 0775, true);
    file_put_contents(
        $catalogFile,
        "<?php\nreturn " . var_export($catalog, true) . ";\n",
        LOCK_EX
    );
    return $catalog;
}

function catalog(): array
{
    global $catalogFile;
    $fresh = is_file($catalogFile) && (time() - filemtime($catalogFile) < CATALOG_MAX_AGE);
    if ($fresh) {
        return require $catalogFile;
    }
    $fetched = fetch_catalog($catalogFile);
    if ($fetched !== null) {
        return $fetched;
    }
    if (is_file($catalogFile)) {
        return require $catalogFile; // stale is better than nothing
    }
    http_response_code(503);
    exit('カタログを取得できませんでした。しばらくしてから再読み込みしてください。');
}

function author_links(array $work): string
{
    $links = [];
    foreach ($work['authors'] as $a) {
        $links[] = '<a href="' . e(url('/author/' . $a['id'])) . '">'
            . e($a['name']) . '</a>';
    }
    return implode('、', $links);
}

function author_names(array $work): string
{
    return implode('、', array_column($work['authors'], 'name'));
}

// ---------------------------------------------------------------- text
// Extracted text may carry stray closing </div> tags (from the regex
// fallback capturing past .main_text). Left alone they close .reader-body
// early, pushing the bibliographical block outside the scroll area where
// it renders as fixed horizontal text. Drop unbalanced closers, and drop
// the notation notes block for consistency with the DOM extraction path.
function sanitize_text_html(string $out): string
{
    $out = preg_replace('#<div class="notation_notes">.*?</div>#s', '', $out);
    $depth = 0;
    $out = preg_replace_callback('#<div\b[^>]*>|</div>#i', static function ($m) use (&$depth) {
        if (str_starts_with(strtolower($m[0]), '</')) {
            if ($depth === 0) return '';
            $depth--;
        } else {
            $depth++;
        }
        return $m[0];
    }, $out);
    return $out . str_repeat('</div>', $depth);
}

function fetch_text(array $work): ?string
{
    global $dataDir;
    $cache = $dataDir . '/texts/' . $work['id'] . '.html';
    $cacheTtl = 180 * 86400;
    $cacheFresh = is_file($cache) && (time() - (int)@filemtime($cache)) < $cacheTtl;
    if ($cacheFresh) {
        return sanitize_text_html((string)file_get_contents($cache));
    }
    if (($work['xhtml_url'] ?? '') === '') {
        return is_file($cache) ? sanitize_text_html((string)file_get_contents($cache)) : null;
    }
    $raw = http_get($work['xhtml_url']);
    if ($raw === null) {
        $GLOBALS['text_last_error'] = 'fetch failed: ' . $GLOBALS['http_last_error']
            . ' url=' . $work['xhtml_url'];
        // Fall back to the stale cache when refetching fails.
        return is_file($cache) ? sanitize_text_html((string)file_get_contents($cache)) : null;
    }
    $GLOBALS['text_last_error'] = 'fetched ' . strlen($raw) . ' bytes';
    $html = function_exists('mb_convert_encoding')
        ? mb_convert_encoding($raw, 'UTF-8', 'SJIS-win')
        : iconv('SJIS-win', 'UTF-8//IGNORE', $raw);

    // Extract .main_text, sanitize, absolutize image URLs.
    $base = preg_replace('#/[^/]*$#', '/', $work['xhtml_url']);
    $out = null;
    if (class_exists('DOMDocument')) {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . preg_replace('/\sxmlns="[^"]*"/', '', $html));
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);
        $nodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " main_text ")]');
        $main = ($nodes !== false && $nodes->length > 0) ? $nodes->item(0) : null;
        if ($main !== null) {
        foreach (iterator_to_array($xpath->query('.//script|.//style', $main)) as $bad) {
            $bad->parentNode->removeChild($bad);
        }
        foreach ($xpath->query('.//img', $main) as $img) {
            $src = $img->getAttribute('src');
            if ($src !== '' && !preg_match('#^https?://#', $src)) {
                $img->setAttribute('src', $base . $src);
            }
            $img->setAttribute('loading', 'lazy');
        }
        foreach ($xpath->query('.//*', $main) as $el) {
            foreach (iterator_to_array($el->attributes ?? []) as $attr) {
                if (str_starts_with(strtolower($attr->name), 'on')) {
                    $el->removeAttribute($attr->name);
                }
            }
        }
        $out = '';
        foreach ($main->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        $bib = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " bibliographical_information ")]');
        if ($bib !== false && $bib->length > 0) {
            $out .= '<div class="bibliographical_information">';
            foreach ($bib->item(0)->childNodes as $child) {
                $out .= $doc->saveHTML($child);
            }
            $out .= '</div>';
        }
        }
    }
    if ($out === null || $out === '') {
        // Fallback without ext-dom: main_text runs until bibliographical info.
        if (preg_match('#<div[^>]*class="[^"]*main_text[^"]*"[^>]*>(.*?)</div>\s*(<div[^>]*class="[^"]*bibliographical_information[^"]*"[^>]*>.*?</div>)\s*</body>#s', $html, $mm)) {
            $out = $mm[1] . $mm[2];
        } elseif (preg_match('#<div[^>]*class="[^"]*main_text[^"]*"[^>]*>(.*)</body>#s', $html, $mm)) {
            $out = $mm[1];
        } elseif (preg_match('#<body[^>]*>(.*)</body>#si', $html, $mm)) {
            // Older Aozora files have no .main_text wrapper; take the body
            // and drop the title/author headings and notation notes.
            $out = $mm[1];
            $out = preg_replace('#<h1[^>]*>.*?</h1>#si', '', $out);
            $out = preg_replace('#<div[^>]*class="[^"]*(title|author|notation_notes)[^"]*"[^>]*>.*?</div>#si', '', $out);
        } else {
            $GLOBALS['text_last_error'] .= '; main_text not found (regex)';
            return null;
        }
        $out = preg_replace('#<(script|style)\b.*?</\1>#si', '', $out);
        $out = preg_replace('/\son\w+="[^"]*"/i', '', $out);
        $out = preg_replace_callback('/(<img[^>]+src=")(?!https?:\/\/)([^"]+)"/i',
            static fn($m) => $m[1] . $base . $m[2] . '" loading="lazy"', $out);
    }
    @mkdir(dirname($cache), 0775, true);
    $out = sanitize_text_html($out);
    file_put_contents($cache, $out, LOCK_EX);
    return $out;
}

// ---------------------------------------------------------------- layout
function layout(string $title, string $content, string $bodyClass = '', string $headerExtra = '', ?string $headerTitle = null): void
{
    $site = '青空文庫ビューアー';
    $description = $title === $site
        ? '青空文庫の作品を縦書き・横書きで読めるビューアー。続きから読む、しおり、文字サイズ調整に対応。'
        : $title . 'を青空文庫ビューアーで読む。縦書き・横書き、続きから読む、しおりに対応。';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $absolute = preg_match('/^[A-Za-z0-9.-]+(?::\d+)?$/', $host)
        ? $scheme . '://' . $host : '';
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8">'
        . '<script async src="https://www.googletagmanager.com/gtag/js?id=G-0GSQQXT4XV"></script>'
        . '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
        . "gtag('js',new Date());gtag('config','G-0GSQQXT4XV');</script>"
        . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<title>' . ($title === $site ? e($site) : e($title) . ' | ' . e($site)) . '</title>'
        . '<meta name="description" content="' . e($description) . '">'
        . '<meta property="og:title" content="' . e($title) . '">'
        . '<meta property="og:description" content="' . e($description) . '">'
        . '<meta property="og:type" content="website">'
        . '<meta property="og:site_name" content="' . e($site) . '">'
        . ($absolute !== ''
            ? '<link rel="canonical" href="' . e($absolute . $requestPath) . '">'
              . '<meta property="og:url" content="' . e($absolute . $requestPath) . '">'
              . '<meta property="og:image" content="' . e($absolute . url('/assets/og-image.png')) . '">'
              . '<meta property="og:image:width" content="1200">'
              . '<meta property="og:image:height" content="630">'
              . '<meta name="twitter:card" content="summary_large_image">'
              . '<meta name="twitter:image" content="' . e($absolute . url('/assets/og-image.png')) . '">'
            : '')
        . '<link rel="icon" type="image/png" href="' . e(url('/assets/favicon.png')) . '">'
        . '<link rel="apple-touch-icon" href="' . e(url('/assets/apple-touch-icon.png')) . '">'
        . '<link rel="stylesheet" href="' . e(url('/assets/style.css?v='
            . (string)@filemtime(__DIR__ . '/assets/style.css'))) . '">'
        . '</head><body class="' . e($bodyClass) . '">'
        . '<header class="site-header"><div class="wrap">'
        . ($headerTitle !== null
            ? $headerTitle
            : '<a class="site-title" href="' . e(url('/')) . '">'
              . '<img class="site-title-icon" src="' . e(url('/assets/favicon.png')) . '" alt="">'
              . e($site) . '</a>'
              . '<form class="search" action="' . e(url('/search')) . '" method="get">'
              . '<input type="search" name="q" placeholder="作品名・著者名で検索" value="'
              . e($_GET['q'] ?? '') . '"><button type="submit">検索</button></form>')
        . $headerExtra
        . '</div></header>'
        . '<main class="wrap">' . $content . '</main>'
        . '<footer class="site-footer"><div class="wrap">'
        . '本文・書架データは<a href="https://www.aozora.gr.jp/">青空文庫</a>の公開データ（書架CSVはCC BY 4.0）を利用しています。'
        . '</div></footer>'
        . '<script src="' . e(url('/assets/app.js?v='
            . (string)@filemtime(__DIR__ . '/assets/app.js'))) . '"></script>'
        . '</body></html>';
}

function work_list_item(array $work): string
{
    return '<li class="work-item"><a href="' . e(url('/work/' . $work['id'])) . '">'
        . '<span class="work-title">' . e($work['title']) . '</span>'
        . ($work['subtitle'] !== '' ? '<span class="work-subtitle">' . e($work['subtitle']) . '</span>' : '')
        . '<span class="work-author">' . e(author_names($work)) . '</span>'
        . ($work['kana_type'] !== '' ? '<span class="work-kana">' . e($work['kana_type']) . '</span>' : '')
        . '</a></li>';
}

// ---------------------------------------------------------------- routes
$cat = catalog();
$works = $cat['works'];
$authors = $cat['authors'];

if ($path === '/sitemap.xml') {
    $host = $_SERVER['HTTP_HOST'] ?? 'mochihashi.com';
    if (!preg_match('/^[A-Za-z0-9.-]+(?::\d+)?$/', $host)) {
        $host = 'mochihashi.com';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    $origin = $scheme . '://' . $host;
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    echo '<url><loc>' . e($origin . url('/')) . '</loc></url>' . "\n";
    foreach ($authors as $a) {
        echo '<url><loc>' . e($origin . url('/author/' . $a['id'])) . '</loc></url>' . "\n";
    }
    foreach ($works as $w) {
        if (!empty($w['copyright'])) {
            continue; // stub page only; keep it out of the sitemap
        }
        echo '<url><loc>' . e($origin . url('/work/' . $w['id'])) . '</loc></url>' . "\n";
    }
    echo '</urlset>' . "\n";
    exit;
}

if ($path === '/') {
    $recent = array_values($works);
    usort($recent, static fn($a, $b) => strcmp($b['published'], $a['published']));
    $recent = array_slice($recent, 0, 20);
    $sorted = array_values($authors);
    usort($sorted, static fn($a, $b) => count($b['works']) <=> count($a['works'])
        ?: strcmp($a['reading'], $b['reading']));
    $html = '<section id="continue-section" hidden><h2>続きから読む</h2>'
        . '<ul class="work-list" id="continue-list"></ul></section>'
        . '<section><h2>著者から探す</h2><p class="author-index">';
    foreach ($sorted as $a) {
        $html .= '<a href="' . e(url('/author/' . $a['id'])) . '">' . e($a['name'])
            . '<span class="count">' . count($a['works']) . '</span></a>';
    }
    $html .= '</p></section>'
        . '<section><h2>最近公開された作品</h2><ul class="work-list">';
    foreach ($recent as $w) {
        $html .= work_list_item($w);
    }
    $html .= '</ul></section>';
    layout('青空文庫ビューアー', $html);
    exit;
}

if ($path === '/search') {
    $q = trim($_GET['q'] ?? '');
    $hits = [];
    if ($q !== '') {
        foreach ($works as $w) {
            if (stripos($w['title'], $q) !== false
                || stripos($w['title_reading'], $q) !== false
                || stripos(author_names($w), $q) !== false) {
                $hits[] = $w;
            }
        }
        usort($hits, static fn($a, $b) => strcmp($a['title_reading'], $b['title_reading']));
    }
    $html = '<h1 class="page-title">「' . e($q) . '」の検索結果（' . count($hits) . '件）</h1>';
    if ($hits) {
        $html .= '<ul class="work-list">';
        foreach (array_slice($hits, 0, 200) as $w) {
            $html .= work_list_item($w);
        }
        $html .= '</ul>';
        if (count($hits) > 200) {
            $html .= '<p class="note">先頭200件を表示しています。検索語を絞ってください。</p>';
        }
    } else {
        $html .= '<p>見つかりませんでした。</p>';
    }
    layout('検索: ' . $q, $html);
    exit;
}

if (preg_match('#^/author/(\d+)$#', $path, $m)) {
    $author = $authors[$m[1]] ?? null;
    if (!$author) {
        http_response_code(404);
        layout('404', '<h1 class="page-title">著者が見つかりません</h1>');
        exit;
    }
    $list = [];
    foreach ($author['works'] as $wid) {
        if (isset($works[$wid])) {
            $list[] = $works[$wid];
        }
    }
    usort($list, static fn($a, $b) => strcmp($a['title_reading'], $b['title_reading']));
    $html = '<h1 class="page-title">' . e($author['name']) . '（' . count($list) . '作品）</h1>'
        . '<ul class="work-list">';
    foreach ($list as $w) {
        $html .= work_list_item($w);
    }
    $html .= '</ul>';
    layout($author['name'], $html);
    exit;
}

if (preg_match('#^/work/(\d+)$#', $path, $m)) {
    $work = $works[$m[1]] ?? null;
    if (!$work) {
        http_response_code(404);
        layout('404', '<h1 class="page-title">作品が見つかりません</h1>');
        exit;
    }
    if (!empty($work['copyright'])) {
        // Copyrighted works are published on Aozora by permission;
        // do not redistribute the text here.
        layout($work['title'], '<h1 class="page-title">' . e($work['title']) . '</h1>'
            . '<p class="reader-author">' . e(author_names($work)) . '</p>'
            . '<p>この作品は著作権が存続しているため、本文はここでは表示できません。'
            . '<a href="' . e($work['card_url']) . '">青空文庫の図書カード</a>からお読みください。</p>');
        exit;
    }
    $text = fetch_text($work);
    if ($text === null) {
        http_response_code(502);
        layout($work['title'], '<h1 class="page-title">' . e($work['title']) . '</h1>'
            . '<p>本文を取得できませんでした。'
            . '<a href="' . e($work['card_url']) . '">青空文庫の図書カード</a>からお試しください。</p>'
            . (isset($_GET['debug'])
                ? '<pre>' . e($GLOBALS['text_last_error'] ?? 'no info')
                  . "\nphp=" . PHP_VERSION
                  . ' curl=' . (function_exists('curl_init') ? 'yes' : 'no')
                  . ' dom=' . (class_exists('DOMDocument') ? 'yes' : 'no')
                  . ' mbstring=' . (function_exists('mb_convert_encoding') ? 'yes' : 'no')
                  . ' zip=' . (class_exists('ZipArchive') ? 'yes' : 'no')
                  . "</pre>"
                : ''));
        exit;
    }
    $controls = '<div class="reader-controls">'
        . '<button type="button" id="btn-vertical">縦書き</button>'
        . '<button type="button" id="btn-horizontal">横書き</button>'
        . '<label>文字 <input type="range" id="font-size" min="14" max="28" step="1"></label>'
        . '<label>行間 <input type="range" id="line-height" min="1.4" max="2.4" step="0.1"></label>'
        . '<button type="button" id="btn-ruby">ルビ</button>'
        . '<button type="button" id="btn-bg">背景</button>'
        . '<button type="button" id="btn-bookmark">しおり</button>'
        . '<button type="button" id="btn-toc" hidden>目次</button>'
        . '</div>';
    $headerTitle = '<a class="site-icon" href="' . e(url('/')) . '" title="青空文庫ビューアー">'
        . '<img src="' . e(url('/assets/favicon.png')) . '" alt="青空文庫ビューアー"></a>'
        . '<span class="header-work"><span class="header-work-title">' . e($work['title']) . '</span>'
        . '<span class="header-work-author">' . author_links($work) . '</span>'
        . '<a class="header-source" href="' . e($work['card_url']) . '">出典：青空文庫 図書カード</a></span>';
    $html = '<article class="reader" id="reader" data-work-id="' . e($work['id']) . '"'
        . ' data-title="' . e($work['title']) . '" data-author="' . e(author_names($work)) . '">'
        . '<div class="reader-body" id="reader-body">' . $text . '</div>'
        . '</article>'
        . '<div class="page-turn">'
        . '<button type="button" id="page-prev">← 前へ</button>'
        . '<div class="drag-bar" id="drag-bar" role="slider" tabindex="0"'
        . ' aria-label="読書位置" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">'
        . '<div class="drag-track"><div class="drag-fill" id="drag-fill"></div>'
        . '<div class="drag-thumb" id="drag-thumb"></div></div>'
        . '<span id="progress"></span></div>'
        . '<button type="button" id="page-next">次へ →</button>'
        . '</div>'
        . '<nav class="toc-panel" id="toc-panel" hidden aria-label="目次">'
        . '<div class="toc-head"><span>目次</span>'
        . '<button type="button" id="toc-close" aria-label="目次を閉じる">×</button></div>'
        . '<div class="toc-list" id="toc-list"></div></nav>';
    layout($work['title'] . '（' . author_names($work) . '）', $html, 'reader-page', $controls, $headerTitle);
    exit;
}

http_response_code(404);
layout('404', '<h1 class="page-title">ページが見つかりません</h1>');
