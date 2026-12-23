<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Authentication;

/** The installation currently keeps this user out of the backend; the message is safe to show to the client. */
class BackendAccessDeniedException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message, 1712000020);
    }
}
