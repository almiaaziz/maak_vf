<?php

namespace App\Enum;

enum VerificationStatus : string{
     case NOT_SUBMITTED = 'NOT_SUBMITTED';
     case PENDING = 'PENDING';
     case VERIFIED = 'VERIFIED';
     case REJECTED = 'REJECTED';
}