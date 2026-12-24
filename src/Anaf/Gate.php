<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use Closure;
use SensitiveParameter;
use Stdnum\Online\Result;

/** One admission budget shared by every caller of the same ANAF service client. */
interface Gate
{
    /**
     * Commit the reservation durably before invoking the callback. A crash
     * must leave it pending. Hold exclusive admission through one synchronous
     * send. Persist a cooldown from completion (at least one second and any
     * longer Retry-After) even on HTTP failure. Only then return the exact
     * callback result. Never retry, defer or retain the callback.
     *
     * Return a positive wait in seconds without invoking the callback when
     * busy. Return null on coordination failure. If the callback throws or
     * the final write fails, keep the reservation pending for operator recovery.
     * The client reports a failed completion with any known status and delay.
     *
     * @param Closure(): Result<Batch> $send
     * @return Result<Batch>|positive-int|null
     */
    public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null;
}
