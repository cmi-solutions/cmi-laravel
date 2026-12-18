<?php

declare(strict_types=1);

namespace CMI\Standard;

/**
 * The merchant's CMI account: inshore (MAD) or offshore (foreign processing currency).
 */
enum AccountType: string
{
    case Inshore = 'inshore';
    case Offshore = 'offshore';
}
