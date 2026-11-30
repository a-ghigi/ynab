<?php

namespace App\Libraries\Ynab;

use RuntimeException;

class YnabException extends RuntimeException
{
    public function __construct(string $message, private readonly int $httpStatus = 0, private readonly ?string $errorName = null)
    {
        parent::__construct($message, $httpStatus);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorName(): ?string
    {
        return $this->errorName;
    }
}
