<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Do the slow part once the page has already been sent.
 *
 * Applying for a leave, approving one, and similar actions tell people by
 * email and WhatsApp. Both go out over the network, one recipient at a time,
 * and each can wait a long time on a mail server or a WhatsApp service that is
 * slow or down. Done before answering, that wait is the employee's: the page
 * hangs, and past the web server's limit it dies with a 504 Gateway Time-out
 * even though the leave itself was saved.
 *
 * Laravel runs "terminating" callbacks after the response has been flushed to
 * the browser, so the person gets their answer straight away and the
 * notifications go out behind it. A failure in there can no longer fail, or
 * even slow, the thing they actually did; it is logged instead.
 */
class AfterResponse
{
    /** Longest the notifications may take once the page has been sent. */
    public const SECONDS = 300;

    public static function run(callable $work, string $what = 'after-response work'): void
    {
        app()->terminating(function () use ($work, $what) {

            // The person may have closed the tab by now; the work is not theirs
            // to cancel, and PHP's own limit is far shorter than a slow send.
            ignore_user_abort(true);
            @set_time_limit(self::SECONDS);

            try {
                $work();
            } catch (\Throwable $e) {
                Log::error('Failed '.$what, ['message' => $e->getMessage()]);
            }
        });
    }
}
