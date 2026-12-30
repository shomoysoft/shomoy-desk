<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Lead statuses, in the order a lead normally moves through them. */
enum LeadStage: string implements HasColor, HasLabel
{
    case New = 'new';
    case NoResponse = 'no_response';
    case Contacted = 'contacted';
    case Interested = 'interested';
    case MeetingScheduled = 'meeting_scheduled';
    case RequirementsCollected = 'requirements_collected';
    case ProposalSent = 'proposal_sent';
    case Negotiation = 'negotiation';
    case Won = 'won';
    case Lost = 'lost';
    case FollowUpLater = 'follow_up_later';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'Not Contacted',
            self::NoResponse => 'Did Not Respond',
            self::Contacted => 'Contacted',
            self::Interested => 'Interested',
            self::MeetingScheduled => 'Meeting Scheduled',
            self::RequirementsCollected => 'Requirements Collected',
            self::ProposalSent => 'Proposal Sent',
            self::Negotiation => 'Negotiation',
            self::Won => 'Won',
            self::Lost => 'Lost',
            self::FollowUpLater => 'Follow-up Later',
        };
    }

    /** Every status has its own colour, so it can be recognised without reading. The names are registered on the panel. */
    public function getColor(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::NoResponse => 'orange',
            self::Contacted => 'info',
            self::Interested => 'cyan',
            self::MeetingScheduled => 'violet',
            self::RequirementsCollected => 'pink',
            self::ProposalSent => 'yellow',
            self::Negotiation => 'brown',
            self::Won => 'success',
            self::Lost => 'danger',
            self::FollowUpLater => 'zinc',
        };
    }

    /** Statuses that still need follow-up. */
    public static function open(): array
    {
        return array_values(array_filter(self::cases(), fn (self $stage) => $stage->isOpen()));
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Won, self::Lost], true);
    }

    /** The status after a conversation, unless another one is chosen. */
    public function afterTalking(): self
    {
        return in_array($this, [self::New, self::NoResponse, self::Lost], true) ? self::Contacted : $this;
    }

    public function isBefore(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }

    /** The status a converted lead takes from its project, or null when the project says nothing new. */
    public static function fromProjectStatus(ProjectStatus $status): ?self
    {
        return match ($status) {
            ProjectStatus::Lead => null,
            ProjectStatus::ProposalSent => self::ProposalSent,
            ProjectStatus::Cancelled => self::Lost,
            default => self::Won,
        };
    }

    /** The status a project starts with when a lead in this status is converted. */
    public function toProjectStatus(): ProjectStatus
    {
        return match ($this) {
            self::ProposalSent, self::Negotiation => ProjectStatus::ProposalSent,
            self::Won => ProjectStatus::Approved,
            default => ProjectStatus::Lead,
        };
    }
}
