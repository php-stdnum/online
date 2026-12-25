<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use App\Registry\StrictGate;
use Stdnum\Online\Anaf\Gate;

// Run StrictGate exactly as the guide prints it. It is the only complete file on that page.
preg_match('/^```php\n<\?php\n(.*?)^```/ms', (string) file_get_contents(dirname(__DIR__, 3).'/docs/guide/online-anaf.md'), $guide);
eval($guide[1]);

return static fn (Gate $gate): Gate => new StrictGate($gate);
