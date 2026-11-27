<?php

namespace Icinga\Module\Airwave\Api;

use RuntimeException;

class ApiException extends RuntimeException
{
    /** @var int HTTP status, 0 for transport errors */
    public $httpCode;

    /** @var string redacted, truncated response body */
    public $body;

    public function __construct(string $message, int $httpCode = 0, string $body = '')
    {
        parent::__construct($message, $httpCode);
        $this->httpCode = $httpCode;
        $this->body = $body;
    }
}
