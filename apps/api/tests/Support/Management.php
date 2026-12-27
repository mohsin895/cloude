<?php

declare(strict_types=1);

/** The management API under /staff/mgmt. */
function mg(string $path): string
{
    return api('staff/mgmt/'.ltrim($path, '/'));
}
