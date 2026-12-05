<?php

namespace App\Services\Campaigns;

use RuntimeException;

/** A lifecycle action that isn't allowed in the campaign's current state. Rendered as JSON by the controller. */
class CampaignStateException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409, public readonly ?array $report = null)
    {
        parent::__construct($message);
    }
}
