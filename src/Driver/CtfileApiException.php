<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Structured API error for the CtFile driver (carries raw response fields for
 * retry/fallback decisions such as 403 mkdir folder_id).
 */
final class CtfileApiException extends \RuntimeException
{
    /** @param array<string,mixed> $raw */
    public function __construct(
        public int $apiCode,
        public string $apiMessage,
        public array $raw
    ) {
        parent::__construct(sprintf('[CtFile] API error (code=%d): %s', $apiCode, $apiMessage));
    }
}
