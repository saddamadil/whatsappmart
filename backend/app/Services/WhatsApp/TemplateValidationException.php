<?php

namespace App\Services\WhatsApp;

use RuntimeException;

class TemplateValidationException extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
