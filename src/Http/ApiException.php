<?php

declare(strict_types=1);

namespace OpenList\Http;

/** An API-level failure: becomes {code, message, data:null} with HTTP 200. */
final class ApiException extends \RuntimeException
{
    public int $apiCode;
    public mixed $data;

    public function __construct(string $message, int $apiCode = 500, mixed $data = null)
    {
        parent::__construct($message);
        $this->apiCode = $apiCode;
        $this->data = $data;
    }
}
