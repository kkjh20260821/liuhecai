<?php
namespace app\support;

use Workerman\Protocols\Http\ServerSentEvents;
use Workerman\Protocols\Http\Chunk;
use Workerman\Timer;

/** Event notifications contain only an opaque revision; clients reread authorized views. */
final class FeedbackStream
{
    public static function open($connection, FeedbackService $service, array $actor, callable $authorized)
    {
        $revision = null;
        $started = $lastSent = time();
        $timer = Timer::add(1, function () use ($connection, $service, $actor, $authorized, &$revision, $started, &$lastSent) {
            try {
                // Revalidate throughout a long-lived request: logout and revocation must take effect.
                if (!$authorized()) {
                    self::send($connection, ['event'=>'auth-expired', 'data'=>'{}']);
                    $connection->close(new Chunk(''));
                    return;
                }
                if (time() - $started >= 300) { $connection->close(new Chunk('')); return; }
                $next = $service->events($actor)['revision'];
                if ($revision !== $next) {
                    self::send($connection, [
                        'event'=>$revision === null ? 'ready' : 'feedback-changed',
                        'id'=>$next,
                        'data'=>json_encode(['revision'=>$next]),
                    ]);
                    $revision = $next;
                    $lastSent = time();
                } elseif (time() - $lastSent >= 15) {
                    self::send($connection, [''=>'heartbeat']);
                    $lastSent = time();
                }
            } catch (\Throwable $e) {
                // A closed stream reconnects through normal authentication and error handling.
                $connection->close();
            }
        });
        $previousClose = $connection->onClose;
        $connection->onClose = function ($connection) use ($timer, $previousClose) {
            Timer::del($timer);
            if ($previousClose) $previousClose($connection);
        };
        $connection->onBufferFull = static function ($connection) { $connection->close(); };
        return response('', 200, [
            'Content-Type'=>'text/event-stream',
            'Transfer-Encoding'=>'chunked',
            'Cache-Control'=>'private, no-store',
            'X-Accel-Buffering'=>'no',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }

    private static function send($connection, array $event): void
    {
        $connection->send(new Chunk((string)new ServerSentEvents($event)));
    }
}
