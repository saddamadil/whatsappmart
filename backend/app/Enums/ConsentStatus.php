<?php

namespace App\Enums;

enum ConsentStatus: string
{
    case Unknown = 'unknown';
    case OptedIn = 'opted_in';
    case OptedOut = 'opted_out';
}
