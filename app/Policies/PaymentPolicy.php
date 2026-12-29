<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class PaymentPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Payments;
    }
}
