<?php

declare(strict_types=1);

namespace OpenList\Http;

use OpenList\Support\Util;

final class Response
{
    public int $status = 200;
    /** @var array<string,string> */
    public array $headers = [];
    public string $body = '';
    /** @var callable|null Streaming body writer (receives this response) */
    public $stream = null;
    /** @var resource|null */
    public $fileHandle = null;

    public static function json(mixed $data = null, string $message = 'success'): self
    {
        $r = new self();
        $r->headers['Content-Type'] = 'application/json; charset=utf-8';
        $r->body = Util::jsonEncode(['code' => 200, 'message' => $message, 'data' => $data]);
        return $r;
    }

    /** OpenList always returns HTTP 200 for API errors, with the error in "code". */
    public static function error(string $message, int $code = 500, mixed $data = null): self
    {
        $r = new self();
        $r->headers['Content-Type'] = 'application/json; charset=utf-8';
        $r->body = Util::jsonEncode(['code' => $code, 'message' => $message, 'data' => $data]);
        return $r;
    }

    public static function raw(string $body, string $contentType = 'text/plain; charset=utf-8', int $status = 200): self
    {
        $r = new self();
        $r->status = $status;
        $r->headers['Content-Type'] = $contentType;
        $r->body = $body;
        return $r;
    }

    public static function redirect(string $url, int $status = 302): self
    {
        $r = new self();
        $r->status = $status;
        $r->headers['Location'] = $url;
        return $r;
    }

    /** HTML error page, port of common.ErrorPage (used by download endpoints). */
    public static function htmlError(string $message, int $status): self
    {
        $title = $status . ' ' . self::statusText($status);
        $escaped = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = "<!DOCTYPE html>\n<html lang=\"en\">\n\t<head>\n\t\t<meta charset=\"utf-8\" />\n\t\t<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n\t\t<meta name=\"color-scheme\" content=\"dark light\" />\n\t\t<meta name=\"robots\" content=\"noindex\" />\n\t\t<title>{$title}</title>\n\t</head>\n\t<body>\n\t\t<h1>{$title}</h1>\n\t\t<hr>\n\t\t<p>{$escaped}</p>\n\t</body>\n</html>";
        return self::raw($html, 'text/html; charset=utf-8', $status);
    }

    public static function statusText(int $code): string
    {
        return match ($code) {
            200 => 'OK', 201 => 'Created', 204 => 'No Content', 206 => 'Partial Content',
            301 => 'Moved Permanently', 302 => 'Found', 304 => 'Not Modified', 400 => 'Bad Request',
            401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found',
            405 => 'Method Not Allowed', 409 => 'Conflict', 416 => 'Range Not Satisfiable',
            429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway',
            503 => 'Service Unavailable', 504 => 'Gateway Timeout',
            default => 'Error',
        };
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        if ($this->fileHandle !== null) {
            $meta = stream_get_meta_data($this->fileHandle);
            $chunkSize = 65536;
            while (!feof($this->fileHandle)) {
                echo fread($this->fileHandle, $chunkSize);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
                if (connection_aborted()) {
                    break;
                }
            }
            fclose($this->fileHandle);
            return;
        }
        if ($this->stream !== null) {
            ($this->stream)($this);
            return;
        }
        echo $this->body;
    }
}
