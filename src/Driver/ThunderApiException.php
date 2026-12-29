<?php

declare(strict_types=1);

namespace OpenList\Driver;

/** Error response from Xunlei / Thunder APIs. */
final class ThunderApiException extends \RuntimeException
{
    public int $errorCode;
    public string $errorMsg;
    public string $errorDescription;

    public function __construct(int $errorCode, string $errorMsg, string $errorDescription = '')
    {
        $this->errorCode = $errorCode;
        $this->errorMsg = $errorMsg;
        $this->errorDescription = $errorDescription;
        parent::__construct(sprintf('ErrorCode: %d ,Error: %s ,ErrorDescription: %s ', $errorCode, $errorMsg, $errorDescription));
    }
}
