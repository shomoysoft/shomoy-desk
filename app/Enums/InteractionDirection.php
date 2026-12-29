<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Who started the conversation. */
enum InteractionDirection: string implements HasLabel
{
    case Incoming = 'incoming';
    case Outgoing = 'outgoing';

    public function getLabel(): string
    {
        return match ($this) {
            self::Incoming => 'Incoming',
            self::Outgoing => 'Outgoing',
        };
    }
}
