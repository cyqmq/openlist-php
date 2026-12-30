<?php

declare(strict_types=1);

/** Mock Google Books + cover image endpoint for tests/media_thumb_smoke.php. */
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$imagePath = (string) (getenv('MOCK_MEDIA_COVER_IMAGE') ?: '');
$host = (string) ($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
if ($path === '/books/v1/volumes') {
    header('Content-Type: application/json');
    echo json_encode(['items' => [['volumeInfo' => [
        'title' => 'Google Mock Book',
        'description' => 'Mock book for cover download',
        'publishedDate' => '2021-01-02',
        'averageRating' => 4.2,
        'authors' => ['Mock Author'],
        'imageLinks' => ['thumbnail' => 'http://' . $host . '/cover.jpg'],
    ]]]], JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path === '/cover.jpg' && $imagePath !== '' && is_file($imagePath)) {
    $data = (string) file_get_contents($imagePath);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($data));
    echo $data;
    exit;
}
if ($path === '/not-image') {
    header('Content-Type: text/plain');
    echo 'not an image';
    exit;
}
http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => 'not_found']);
