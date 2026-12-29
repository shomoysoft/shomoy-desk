<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Sales stages in the order a lead normally moves through them. */
enum LeadStage: string implements HasColor, HasLabel
{
    case New = 'new';
    case Contacted = 'contacted';
    case RequirementsCollected = 'requirements_collected';
    case DocumentsReceived = 'documents_received';
    case ProposalSent = 'proposal_sent';
    case Won = 'won';
    case Lost = 'lost';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Contacted => 'Contacted',
            self::RequirementsCollected => 'Requirements Collected',
            self::DocumentsReceived => 'Documents Received',
            self::ProposalSent => 'Proposal Sent',
            self::Won => 'Won',
            self::Lost => 'Lost',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::Contacted => 'info',
            self::RequirementsCollected, self::DocumentsReceived => 'primary',
            self::ProposalSent => 'warning',
            self::Won => 'success',
            self::Lost => 'danger',
        };
    }

    /** Stages that still need follow-up. */
    public static function open(): array
    {
        return [self::New, self::Contacted, self::RequirementsCollected, self::DocumentsReceived, self::ProposalSent];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    public function isBefore(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }

    /** The stage a converted lead takes from its project, or null when the project says nothing new. */
    public static function fromProjectStatus(ProjectStatus $status): ?self
    {
        return match ($status) {
            ProjectStatus::Lead => null,
            ProjectStatus::ProposalSent => self::ProposalSent,
            ProjectStatus::Cancelled => self::Lost,
            default => self::Won,
        };
    }

    /** The status a project starts with when a lead in this stage is converted. */
    public function toProjectStatus(): ProjectStatus
    {
        return match ($this) {
            self::ProposalSent => ProjectStatus::ProposalSent,
            self::Won => ProjectStatus::Approved,
            default => ProjectStatus::Lead,
        };
    }
}
