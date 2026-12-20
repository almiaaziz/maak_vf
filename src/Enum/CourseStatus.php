<?php

namespace App\Enum;

enum CourseStatus: string
{
    case DRAFT = 'DRAFT';
    case PENDING_REVIEW = 'PENDING_REVIEW';
    case CHANGES_REQUESTED = 'CHANGES_REQUESTED';
    case APPROVED = 'APPROVED';
    case PUBLISHED = 'PUBLISHED';
    case UNPUBLISHED = 'UNPUBLISHED';
    case SUSPENDED = 'SUSPENDED';
    case ARCHIVED = 'ARCHIVED';
}
