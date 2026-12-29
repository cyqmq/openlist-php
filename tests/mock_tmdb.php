<?php
declare(strict_types=1);
header('Content-Type: application/json');
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if ($path === '/3/search/movie' && ($_GET['api_key'] ?? '') === 'tmdb-key') {
    echo json_encode(['results' => [[
        'title' => 'TMDB Title', 'overview' => 'TMDB overview', 'release_date' => '2021-05-01',
        'vote_average' => 8.2, 'poster_path' => '/abc.jpg',
    ]]]);
    exit;
}
http_response_code(401);
echo json_encode(['status_message' => 'invalid api key']);
