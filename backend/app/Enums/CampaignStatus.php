<?php

namespace App\Enums;

enum CampaignStatus: string
{
    case Draft = 'DRAFT';
    case Validating = 'VALIDATING';
    case ReadyForReview = 'READY_FOR_REVIEW';
    case Approved = 'APPROVED';
    case Queued = 'QUEUED';
    case Sending = 'SENDING';
    case Paused = 'PAUSED';
    case Completed = 'COMPLETED';
    case PartiallyCompleted = 'PARTIALLY_COMPLETED';
    case Failed = 'FAILED';
    case Cancelled = 'CANCELLED';

    /** Allowed transitions; anything else is rejected by the campaign state machine. */
    public function canTransitionTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Draft => [self::Validating, self::Cancelled],
            self::Validating => [self::ReadyForReview, self::Draft, self::Failed],
            self::ReadyForReview => [self::Approved, self::Draft, self::Validating, self::Cancelled],
            self::Approved => [self::Queued, self::Draft, self::Cancelled],
            self::Queued => [self::Sending, self::Paused, self::Cancelled, self::Failed],
            self::Sending => [self::Paused, self::Completed, self::PartiallyCompleted, self::Failed, self::Cancelled],
            self::Paused => [self::Queued, self::Sending, self::Cancelled],
            default => [],
        }, true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::PartiallyCompleted, self::Failed, self::Cancelled], true);
    }

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::ReadyForReview], true);
    }
}
