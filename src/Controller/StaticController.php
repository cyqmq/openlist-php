<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Http\Request;
use OpenList\Http\Response;

/**
 * Serves the official OpenList frontend (dist) and the dynamically patched
 * index.html, ported from server/static/static.go.
 */
final class StaticController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function serve(Request $request, string $path): Response
    {
        foreach (['assets', 'images', 'streamer', 'static'] as $folder) {
            if (str_starts_with($path, '/' . $folder . '/')) {
                return $this->serveStatic(substr($path, 1), $request->method === 'HEAD');
            }
        }
        $html = $this->indexHtml();
        $resp = Response::raw($request->method === 'HEAD' ? '' : $html, 'text/html; charset=utf-8');
        return $resp;
    }

    private function serveStatic(string $relative, bool $headOnly): Response
    {
        $base = realpath($this->app->config->distDir);
        if ($base === false) {
            return Response::raw('Not Found', 'text/plain', 404);
        }
        $full = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($full === false || !is_file($full) || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            return Response::raw('Not Found', 'text/plain', 404);
        }
        $resp = new Response();
        $resp->headers['Content-Type'] = self::mimeType($full);
        $resp->headers['Content-Length'] = (string) filesize($full);
        $resp->headers['Cache-Control'] = 'public, max-age=15552000';
        if ($headOnly) {
            return $resp;
        }
        $fh = fopen($full, 'rb');
        if ($fh === false) {
            return Response::raw('Not Found', 'text/plain', 404);
        }
        $resp->fileHandle = $fh;
        return $resp;
    }

    private function indexHtml(): string
    {
        $dist = $this->app->config->distDir;
        $index = $dist . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            return '<!doctype html><html><head><meta charset="utf-8"><title>OpenList PHP</title></head><body>'
                . '<h1>OpenList PHP port</h1><p>Frontend dist is missing. Put the OpenList frontend build into <code>public/dist</code> '
                . '(index.html, assets/, images/, static/, streamer/), or set <code>dist_dir</code> in config.json.</p>'
                . '<p>API is available under <code>/api</code> and <code>/ping</code>.</p></body></html>';
        }
        $html = (string) file_get_contents($index);
        $settings = $this->app->settings;
        $basePath = $this->app->basePath === '' ? '/' : $this->app->basePath;
        $manifestPath = $basePath === '/' ? '/manifest.json' : $basePath . '/manifest.json';
        $html = self::replaceFirst($html, 'cdn: undefined', "cdn: '" . $this->app->config->cdn() . "'");
        $html = self::replaceFirst($html, 'base_path: undefined', "base_path: '" . ($this->app->basePath === '' ? '/' : $this->app->basePath) . "'");
        $html = self::replaceFirst($html, 'href="/manifest.json"', 'href="' . $manifestPath . '"');
        $logo = explode("\n", $settings->get('logo'))[0];
        $html = self::replaceFirst($html, 'https://res.oplist.org/logo/logo.svg', $settings->get('favicon'));
        $html = self::replaceFirst($html, 'https://res.oplist.org/logo/logo.png', $logo);
        $html = self::replaceFirst($html, 'Loading...', $settings->get('site_title'));
        $html = self::replaceFirst($html, 'main_color: undefined', "main_color: '" . $settings->get('main_color') . "'");
        $html = self::replaceFirst($html, '<!-- customize head -->', $settings->get('customize_head'));
        $html = self::replaceFirst($html, '<!-- customize body -->', $settings->get('customize_body'));
        return $html;
    }

    private static function replaceFirst(string $subject, string $search, string $replace): string
    {
        if ($search === '') {
            return $subject;
        }
        $pos = strpos($subject, $search);
        if ($pos === false) {
            return $subject;
        }
        return substr_replace($subject, $replace, $pos, strlen($search));
    }

    public static function mimeType(string $file): string
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $map = [
            'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8', 'mjs' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8', 'json' => 'application/json', 'map' => 'application/json',
            'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'avif' => 'image/avif',
            'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
            'eot' => 'application/vnd.ms-fontobject', 'wasm' => 'application/wasm',
            'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml', 'mp4' => 'video/mp4',
            'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'pdf' => 'application/pdf', 'zip' => 'application/zip',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }
}
