<?php

namespace App\Enums;

/** Follows from the way of contact. Users only plan a "next contact" and never choose this. */
enum ScheduleKind: string
{
    case Meeting = 'meeting';
    case FollowUp = 'follow_up';

    public static function forMethod(ActivityType $method): self
    {
        return in_array($method, [ActivityType::Meeting, ActivityType::OnlineMeeting], true) ? self::Meeting : self::FollowUp;
    }
}
