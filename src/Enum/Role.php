<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Enum;

enum Role: string
{
    case USER = 'ROLE_USER';
    case AGENT = 'ROLE_AGENT';
}
