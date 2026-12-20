<?php

namespace App\Enum;

enum AccountStatus : string{
     case STATUS_PENDING_VERIFICATION = 'PENDING_VERIFICATION';
     case STATUS_ACTIVE = 'ACTIVE';
     case STATUS_SUSPENDED = 'SUSPENDED';
     case STATUS_DISABLED = 'DISABLED';
     case STATUS_DELETED = 'DELETED';
}