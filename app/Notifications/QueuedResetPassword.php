<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Sent by the queue worker: a slow or failing mail server never fails the request that triggered it. */
class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;
}
