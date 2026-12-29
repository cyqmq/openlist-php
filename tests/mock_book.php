<?php

declare(strict_types=1);

/** Mock Douban / Google Books / Open Library endpoints for book scraping tests. */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
header('Content-Type: application/json');
if ($path === '/search' && isset($_GET['cat'])) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<html><body><div class="result"><h3><a href="/subject/12345/">Douban Book</a></h3></div></body></html>';
    exit;
}
if ($path === '/subject/12345/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<html><head><meta property="og:title" content="Douban Book"><meta property="og:image" content="https://img1.doubanio.com/view/subject/l/public/s123.jpg"><meta property="og:description" content="Old meta desc"></head><body>'
        . '<span property="v:itemreviewed">Douban Book</span>'
        . '<strong class="rating_num" property="v:average">8.7</strong>'
        . '<span class="year">(2020)</span>'
        . '<div class="intro">A book found on Douban.</div>'
        . '<span class="pl">作者</span>: <a href="/author/1">Douban Author</a>'
        . '</body></html>';
    exit;
}
if ($path === '/books/v1/volumes') {
    if (($_GET['q'] ?? '') === '' || ($_GET['key'] ?? '') !== 'google-key') {
        http_response_code(400);
        echo json_encode(['error' => ['message' => 'bad key']]);
        exit;
    }
    echo json_encode(['items' => [['volumeInfo' => [
        'title' => 'Google Book', 'description' => 'Google Books description', 'publishedDate' => '2019-05-01',
        'averageRating' => 4.5, 'authors' => ['Google Author'], 'imageLinks' => ['thumbnail' => 'https://books.google.com/cover.jpg'],
    ]]]], JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path === '/search.json') {
    echo json_encode(['docs' => [[
        'title' => 'OpenLibrary Book', 'first_publish_year' => 1999, 'cover_i' => 777,
        'author_name' => ['OL Author'],
    ]]], JSON_UNESCAPED_SLASHES);
    exit;
}
http_response_code(404);
echo json_encode(['error' => 'not_found']);
