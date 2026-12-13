# External events

The WebSocket server owns an independent CLI process. Its connections, channels and timers are process-local. Calling `sendToUser()` or `sendToChannel()` in an HTTP/PHP-FPM process does not send anything to the sockets in the CLI process. An application may bridge the two using its own storage or transport, e.g. a database outbox or a broker. The plugin does not implement that bridge or require a broker.

## Optional polling adapter

`OWebsocket::addEventSource(float $interval, callable $poll, callable $consume, int $max_events = 100): int` is a convenience adapter over the existing application timer registry. It registers exactly one periodic timer. The interval is a finite positive number of seconds and can be fractional. There is no implicit default interval or automatic polling when no source is registered. To disable a source, do not register it or cancel its timer. The first poll occurs after the specified interval once the server loop is running. Registering before `start()` does not read the source or create an event loop.

- `$poll(int $limit): array` must return a list of at most `$limit` events. An empty list means no work. Event contents are opaque to the plugin. Prefer a non-destructive read or a recoverable claim. The limit must be applied at the source, e.g. in a query. Checking the returned array cannot bound memory or work already consumed by the application.
- `$consume(mixed $event): void` processes one event. Both callbacks execute synchronously without an implicit connection context; the previous context is restored only if the exact socket remains registered.
- An exception in the poll aborts the tick. A non-list, non-array or oversized result rejects the entire batch. A handler exception aborts the remainder of that batch. The next periodic tick is retained unless the source was cancelled or the server stopped. The plugin does not retain or retry individual events itself. Stable log codes are `event_source_poll_failed`, `event_source_invalid_batch`, and `event_source_handler_failed`; log messages do not include event contents or exceptions.
- `hasTimer($id)` and `cancelTimer($id)` apply to the returned handle. Cancellation or shutdown prevents subsequent handlers, including the remainder of a batch, but cannot interrupt a running synchronous callback. Shutdown clears sources with other application timers; register them again for another run. The `timers` diagnostic includes these sources.

## Illustrative in-memory source

```php
use Osumi\OsumiFramework\Plugins\OWebsocket;

// Synthetic events, only for illustration. Configure the normal credential
// validator, channel policy, actions and origins before starting the server.
$pending = [
    ['id' => 1, 'channel' => 'room:12', 'json' => '{"event":"room.updated"}'],
];

// Supply the actual interval from application configuration.
$interval = 300.0;
$source = OWebsocket::addEventSource(
    $interval,
    static function (int $limit) use (&$pending): array {
        return array_slice($pending, 0, $limit);
    },
    static function (mixed $event) use (&$pending): void {
        $count = OWebsocket::sendToChannel($event['channel'], $event['json']);
        // Illustrative acknowledgement policy: discard this advisory event
        // after attempting dispatch, even if nobody is subscribed. Never infer
        // durable delivery or client acknowledgement from $count.
        array_shift($pending);
    },
    20
);

OWebsocket::start();
```

This simple in-memory source is not durable and its events may be discarded before any player connects. It is not a production outbox example. A real application can use the same contract with its own reader and handler. The source may also call `sendToUser()`, `sendToChannels()`, or explicit revocation APIs for application-authorized events. Existing outbound credential checks and channel permissions still apply. The adapter does not authorize an arbitrary external command; the application must authenticate and validate its external source and event contents.

## Persistence and operational decisions

For an SQL outbox, create the event in the same transaction as the business change, read/claim bounded batches and release any database transaction before sending. Define acknowledgement, retries, lease recovery, retention, poison-event handling, ordering and concurrency in the application. Do not equate transport calls with delivery or receipt. A crash between dispatch and acknowledgement may cause duplicates; reconnecting clients must obtain authoritative state, typically by REST. The adapter does not guarantee exactly-once, at-least-once, or cross-process delivery.

Choose the interval explicitly. During development, 300 seconds (or longer) may be reasonable for low-priority notifications; reduce it when responsiveness is required. A registered periodic source polls even with zero players. The reader may decide to skip expensive work based on application requirements, but must not accidentally defer mandatory revocations, cleanup or durable processing. Do not use a slow polling interval for time-critical notifications without considering the resulting latency. Without registered sources there is no event-source timer or poll. All callbacks use the same event loop; slow SQL or other blocking I/O delays heartbeat and all other clients. The batch limit is a count, not a time budget; use bounded queries and fast handlers. Event-driven adapters may also use the existing loop/timer APIs; no broker or second event loop is provided by this feature.

## End-to-end integration

See [integration-example.md](integration-example.md) for a reproducible test with an external producer in a separate process, protected channel and user pushes, session revocation, reconnect and shutdown, and guidance for application-owned state recovery and a durable outbox. The fixture mailbox is not a production IPC adapter.

With the extensions introduced in 2.1.0, use [detailed delivery results](delivery-results.md) to distinguish an empty audience from technical failures or a globally aborted batch, and [contextual authorization](contextual-authorization.md) to authorize the actual event. A successful transport call is still not a browser acknowledgement; partial results must not trigger blind retries. The application owns the recovery policy. See [the combined example](extensions-example.md).
