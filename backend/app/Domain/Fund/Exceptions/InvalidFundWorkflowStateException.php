<?php

namespace App\Domain\Fund\Exceptions;

use Exception;

class InvalidFundWorkflowStateException extends Exception
{
    public function __construct(
        string $message = 'Transisi status Fund tidak valid.'
    ) {
        parent::__construct($message);
    }
}
