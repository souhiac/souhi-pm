<?php

declare(strict_types=1);

namespace souhi\pm\state;

enum ActionResultStatus: int
{
    case APPLIED = 0;
    case REJECTED = 1;
    case STALE = 2;
    case PROCESSED = 3;
}
