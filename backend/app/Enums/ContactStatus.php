<?php

namespace App\Enums;

enum ContactStatus: string
{
    case Active = 'active';
    case Invalid = 'invalid';
    case Archived = 'archived';
}
