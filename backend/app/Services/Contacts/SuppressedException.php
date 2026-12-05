<?php

namespace App\Services\Contacts;

use RuntimeException;

class SuppressedException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("This number is on the suppression list ({$reason}). Remove it from the suppression list before recording an opt-in.");
    }
}
