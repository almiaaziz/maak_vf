<?php

namespace App\Enum;

enum UserRole : string {
    case ROLE_PARENT = 'ROLE_PARENT';
    case ROLE_TEACHER = 'ROLE_TEACHER';
    case ROLE_ADMIN = 'ROLE_ADMIN';
}
