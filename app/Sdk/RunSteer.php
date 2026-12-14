<?php

declare(strict_types=1);

namespace HaoCode\Sdk;

use HaoAgent\Core\Loop\Inbox;
use HaoAgent\Core\Loop\QueuesMessages;

/**
 * Messages a host hands a run that is already in progress.
 *
 * `steer()` stops the current model stream and is read at the next safe
 * point. `queue()` waits until the model would otherwise finish. Neither is
 * inserted between a tool call and its tool result.
 *
 * Safe points are: before a model call, after a tool batch is recorded, and
 * after a text reply that would otherwise end the run.
 *
 * @api
 */
final class RunSteer implements Inbox
{
    use QueuesMessages;
}
