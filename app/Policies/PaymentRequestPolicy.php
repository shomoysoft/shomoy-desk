<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class PaymentRequestPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::PaymentRequests;
    }
}
