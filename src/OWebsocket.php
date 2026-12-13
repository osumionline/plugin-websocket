<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use Osumi\OsumiFramework\Web\ORequest;
use Ratchet\ConnectionInterface;
use React\EventLoop\Loop;
use RuntimeException;
use Throwable;

/**
 * OWebsocket - WebSocket server handler for Osumi Framework
 */
final class OWebsocket {
	/**
	 * @var string Default websocket host
	 */
	private const DEFAULT_HOST = 'localhost';

	/**
	 * @var string Default local TCP bind address
	 */
	private const DEFAULT_BIND_ADDRESS = '127.0.0.1';

	/**
	 * @var int Default websocket port
	 */
	private const DEFAULT_PORT = 8080;

	/**
	 * @var string Default websocket path
	 */
	private const DEFAULT_PATH = '/';

	/**
	 * @var bool Default websocket debug mode
	 */
	private const DEFAULT_DEBUG = false;

	/**
	 * @var ?Closure Token validation method
	 */
	private static ?Closure $validate_method = null;

	/** @var bool Guard against recursive validator invocation. */
	private static bool $validating_token = false;

	/**
	 * @var array<int|string, array{
	 *   id:int|string,
	 *   user_id:int|string|null,
	 *   token:string|null,
	 *   revision:int,
	 *   data:array<string, mixed>
	 * }>
	 */
	private static array $connections = [];

	/**
	 * @var array<int|string, ConnectionInterface>
	 */
	private static array $connection_objects = [];

	/**
	 * @var array<int|string, array{
	 *   id:int|string,
	 *   connections:array<int|string>,
	 *   data:array<string, mixed>
	 * }>
	 */
	private static array $users = [];

	/**
	 * @var int|string|null Current connection id being processed
	 */
	private static int|string|null $current_connection_id = null;

	/**
	 * @var bool Debug mode enabled/disabled
	 */
	private static bool $debug = self::DEFAULT_DEBUG;

	/** @var OWebsocketTimerRegistry|null Application timer registry, created lazily. */
	private static ?OWebsocketTimerRegistry $timer_registry = null;

	/** @var OWebsocketLifecycleRegistry|null Application lifecycle listeners. */
	private static ?OWebsocketLifecycleRegistry $lifecycle_registry = null;

	/** @var OWebsocketChannelRegistry|null Process-local channel memberships. */
	private static ?OWebsocketChannelRegistry $channel_registry = null;

	/** @var null|Closure Application channel policy (legacy or contextual wrapper). */
	private static ?Closure $channel_authorizer = null;

	/** @var bool Whether the installed policy requires explicit distribution context. */
	private static bool $contextual_channel_authorizer = false;

	/** @var bool Reject nested channel distributions during a contextual batch. */
	private static bool $contextual_distribution_active = false;

	/** @var bool Guard against recursive channel authorization. */
	private static bool $authorizing_channel = false;

	/** @var OWebsocketServer|null Transport of the current run. */
	private static ?OWebsocketServer $server = null;

	/** @var bool Whether shutdown has been requested or is in progress. */
	private static bool $stopping = false;

	/** @var int Incoming JSON decoder depth for the current server run. */
	private static int $max_json_depth = OWebsocketMessageEnvelope::DEFAULT_DEPTH;

	/** @var OWebsocketErrorCorrelation|null Optional dispatcher error correlation policy. */
	private static ?OWebsocketErrorCorrelation $error_correlation = null;

	/** @var bool Enable bounded original-message analysis before dispatch. */
	private static bool $strict_json = false;

	/** @var Closure|null Optional application contract validator for analyzed messages. */
	private static ?Closure $json_validator = null;

	/** @var bool Prevent recursive invocation of the application JSON validator. */
	private static bool $validating_json = false;

	/** @var \WeakMap<ORequest, OWebsocketJsonValue>|null Views owned by active component renders only. */
	private static ?\WeakMap $original_json = null;

	/**
	 * Check whether a server run is active, including its shutdown phase.
	 * @return bool Whether start() owns a running server.
	 */
	public static function isRunning(): bool {
		return self::$server !== null;
	}

	/**
	 * Request an orderly stop on the server loop. The current synchronous callback
	 * is not interrupted. start() returns after pending writes drain or time out.
	 * @return bool Whether this call initiated shutdown.
	 */
	public static function stop(): bool {
		$server = self::$server;
		if ($server === null || self::$stopping) {
			return false;
		}
		self::$stopping = true;
		try {
			$server->stopAccepting();
			self::$timer_registry?->detachLoop();
			self::closeAllConnections();
		} finally {
			$server->drainAndStop();
		}
		return true;
	}

	/**
	 * Remove every registered socket before publishing shutdown notifications.
	 * The server stops admitting new connections before this method is called.
	 * @return void
	 */
	private static function closeAllConnections(): void {
		$connections = array_values(self::$connection_objects);
		$events = [];
		foreach ($connections as $connection) {
			foreach (self::detachConnectionObject($connection, 'server_stop') as $event) {
				$events[] = $event;
			}
		}
		self::$connections = [];
		self::$connection_objects = [];
		self::$users = [];
		self::$channel_registry = null;
		self::$current_connection_id = null;
		try {
			self::emitLifecycle($events);
		} finally {
			foreach ($connections as $connection) {
				self::closeDetachedConnection($connection);
			}
		}
	}


	/**
	 * Register a synchronous listener for a lifecycle transition. Listeners run
	 * without an implicit connection and receive a credential-free snapshot.
	 *
	 * @param OWebsocketLifecycleEvent $event Transition of interest.
	 * @param callable(OWebsocketLifecycleNotification): void $listener Application callback.
	 * @return int Listener identifier, valid until removed within this process.
	 */
	public static function on(OWebsocketLifecycleEvent $event, callable $listener): int {
		self::$lifecycle_registry ??= new OWebsocketLifecycleRegistry();
		return self::$lifecycle_registry->add($event, static function (OWebsocketLifecycleNotification $notification) use ($listener): void {
			self::withoutConnectionContext(static function () use ($listener, $notification): void {
				$listener($notification);
			});
		});
	}

	/**
	 * Remove a registered lifecycle listener; does not interrupt an executing callback.
	 * @param int $id Listener identifier returned by on().
	 * @return bool Whether the listener was removed.
	 */
	public static function off(int $id): bool {
		return self::$lifecycle_registry?->remove($id) ?? false;
	}

	/**
	 * Deliver already committed lifecycle transitions in their original order.
	 * @param list<OWebsocketLifecycleNotification> $events Ordered notifications.
	 * @return void
	 */
	private static function emitLifecycle(array $events): void {
		// The whole batch is committed before an observer sees its notifications.
		if (self::$debug) {
			foreach ($events as $event) {
				self::debug($event->event->value, 'WebSocket lifecycle transition: ' . $event->event->value . '.');
			}
		}
		self::$lifecycle_registry?->emit($events);
	}

	/**
	 * Run a synchronous application callback without a connection context.
	 * Restore the exact previous socket only if it remains registered.
	 * @param callable(): void $callback Application callback.
	 * @return void
	 */
	private static function withoutConnectionContext(callable $callback): void {
		$previous_id = self::$current_connection_id;
		$previous = $previous_id === null ? null : (self::$connection_objects[$previous_id] ?? null);
		self::setCurrentConnectionId(null);
		try {
			$callback();
		} finally {
			self::setCurrentConnectionId($previous !== null && self::isRegisteredConnection($previous)
				? $previous->resourceId : null);
		}
	}

	/**
	 * Schedule a synchronous callback once, after a positive interval in seconds.
	 * Before start(), the timer remains pending until the server loop is attached.
	 *
	 * @param float $interval Delay in seconds (fractional seconds are allowed).
	 * @param callable(): void $callback Callback without required arguments.
	 * @throws \InvalidArgumentException If the interval is not finite and positive.
	 * @return int Timer identifier.
	 */
	public static function addTimer(float $interval, callable $callback): int {
		return self::registerTimer($interval, $callback, false);
	}

	/**
	 * Schedule a synchronous callback repeatedly, first running after the interval.
	 * A callback failure is logged and does not implicitly cancel the timer.
	 *
	 * @param float $interval Interval in seconds (fractional seconds are allowed).
	 * @param callable(): void $callback Callback without required arguments.
	 * @throws \InvalidArgumentException If the interval is not finite and positive.
	 * @return int Timer identifier.
	 */
	public static function addPeriodicTimer(float $interval, callable $callback): int {
		return self::registerTimer($interval, $callback, true);
	}

	/**
	 * Poll an optional application-owned event source on the server loop.
	 * The source returns a bounded list; the consumer owns acknowledgement and retries.
	 * A failure aborts the current batch, not the periodic timer.
	 * @param float $interval Positive finite seconds between polls (including the first).
	 * @param callable(int): array $poll Synchronous, preferably non-destructive batch reader.
	 * @param callable(mixed): void $consume Synchronous handler for one external event.
	 * @param int $max_events Maximum number of events accepted per poll.
	 * @throws \InvalidArgumentException If the interval or batch limit is invalid.
	 * @throws RuntimeException If registration is attempted during shutdown.
	 * @return int Application timer handle, usable with hasTimer() and cancelTimer().
	 */
	public static function addEventSource(float $interval, callable $poll, callable $consume, int $max_events = 100): int {
		if ($max_events < 1) {
			throw new \InvalidArgumentException('WebSocket event source batch limit must be positive.');
		}
		$id = 0;
		$id = self::addPeriodicTimer($interval, static function () use (&$id, $poll, $consume, $max_events): void {
			self::processEventSource($id, $poll, $consume, $max_events);
		});
		return $id;
	}

	/**
	 * Process at most one bounded batch, respecting cancellation between callbacks.
	 * Each callback has its own isolated connection context. Never log event data.
	 * @param int $id Registered periodic timer handle.
	 * @param callable(int): array $poll Application batch reader.
	 * @param callable(mixed): void $consume Application event handler.
	 * @param int $max_events Maximum accepted batch size.
	 * @return void
	 */
	private static function processEventSource(int $id, callable $poll, callable $consume, int $max_events): void {
		if (self::$stopping || !self::hasTimer($id)) {
			return;
		}
		$events = null;
		try {
			self::withoutConnectionContext(static function () use ($poll, $max_events, &$events): void {
				$events = $poll($max_events);
			});
		} catch (Throwable) {
			OWebsocketLogger::write('error', 'event_source_poll_failed', 'Event source poll failed.');
			return;
		}
		if (self::$stopping || !self::hasTimer($id)) {
			return;
		}
		if (!is_array($events) || !array_is_list($events) || count($events) > $max_events) {
			OWebsocketLogger::write('error', 'event_source_invalid_batch', 'Event source returned an invalid batch.');
			return;
		}
		foreach ($events as $event) {
			if (self::$stopping || !self::hasTimer($id)) {
				break;
			}
			try {
				self::withoutConnectionContext(static function () use ($consume, $event): void {
					$consume($event);
				});
			} catch (Throwable) {
				OWebsocketLogger::write('error', 'event_source_handler_failed', 'Event source handler failed.');
				break;
			}
		}
	}

	/**
	 * Cancel a pending or scheduled application timer.
	 * An already executing callback is not interrupted.
	 *
	 * @param int $id Timer identifier returned by addTimer or addPeriodicTimer.
	 * @return bool Whether the timer existed and was cancelled.
	 */
	public static function cancelTimer(int $id): bool {
		return self::$timer_registry?->cancel($id) ?? false;
	}

	/**
	 * Check whether a timer is pending or scheduled. A one-shot timer is removed
	 * before its callback runs; a periodic timer remains registered until cancelled.
	 *
	 * @param int $id Timer identifier.
	 * @return bool Whether the timer is registered.
	 */
	public static function hasTimer(int $id): bool {
		return self::$timer_registry?->has($id) ?? false;
	}

	/**
	 * Obtain the registry without creating or running an event loop.
	 *
	 * @return OWebsocketTimerRegistry Application timer registry.
	 */
	private static function timerRegistry(): OWebsocketTimerRegistry {
		return self::$timer_registry ??= new OWebsocketTimerRegistry();
	}

	/**
	 * Register a callback wrapped in an isolated, connection-free context.
	 *
	 * @param float $interval Timer interval in seconds.
	 * @param callable(): void $callback Synchronous application callback.
	 * @param bool $periodic Whether to repeat the timer.
	 * @return int Timer identifier.
	 */
	private static function registerTimer(float $interval, callable $callback, bool $periodic): int {
		if (self::$stopping) {
			throw new RuntimeException('Cannot register a timer during WebSocket shutdown.');
		}
		return self::timerRegistry()->add($interval, static function () use ($callback): void {
			self::withoutConnectionContext($callback);
		}, $periodic);
	}

	/**
	 * Configure a synchronous, observation-only log sink, or restore the default.
	 * The callback runs without an implicit connection and must not mutate server state.
	 * Failures fall back to the default sink; nested log calls are ignored.
	 * @param callable(string,string,string): void|null $logger Level, event code and safe message.
	 * @return void
	 */
	public static function setLogger(?callable $logger): void {
		OWebsocketLogger::setLogger($logger === null ? null : static function (string $level, string $event, string $message) use ($logger): void {
			self::withoutConnectionContext(static function () use ($logger, $level, $event, $message): void {
				$logger($level, $event, $message);
			});
		});
	}

	/**
	 * Set token validation method
	 *
	 * Expected signature:
	 * function (string $token): ?array
	 *
	 * @param callable $validate_method Token validation method
	 *
	 * @return void
	 */
	public static function setValidateMethod(callable $validate_method): void {
		// Each installation invalidates snapshots, even when the callable is reused.
		self::$validate_method = static fn (string $token): mixed => $validate_method($token);
		self::debug('validator_configured', 'Token validation method configured.');
	}

	/**
	 * Load websocket actions file
	 *
	 * @return void
	 */
	public static function loadActions(): void {
		global $core;

		$actions_file = $core->config->getDir('app') . 'Websocket/actions.php';

		if (!file_exists($actions_file)) {
			throw new RuntimeException(sprintf('Websocket actions file not found: %s', $actions_file));
		}

		require_once $actions_file;
		self::debug('actions_loaded', 'WebSocket actions loaded.');
	}

	/**
	 * Start the WebSocket server on the shared ReactPHP loop.
	 *
	 * @throws \InvalidArgumentException If the listening configuration is invalid.
	 * @throws RuntimeException If the server cannot bind its socket.
	 * @return void
	 */
	public static function start(): void {
		$timers = self::timerRegistry();
		if (self::isRunning() || self::$stopping || $timers->isActive()) {
			throw new RuntimeException('WebSocket server is already running.');
		}
		$config = self::getPluginConfig();
		$heartbeat = OWebsocketHeartbeat::settings($config);
		$origin_policy = OWebsocketOriginPolicy::fromConfig($config);
		$limits = OWebsocketAdmission::settings($config);
		$inbound_limits = OWebsocketInboundLimits::settings($config);
		$max_json_depth = OWebsocketMessageEnvelope::depthFromConfig($config);

		$host = self::DEFAULT_HOST;
		if (array_key_exists('host', $config) && is_string($config['host']) && trim($config['host']) !== '') {
			$host = trim($config['host']);
		}

		$bind_address = self::DEFAULT_BIND_ADDRESS;
		if (array_key_exists('bind_address', $config)) {
			if (!is_string($config['bind_address'])) {
				throw new \InvalidArgumentException('WebSocket bind_address must be a string.');
			}
			$bind_address = trim($config['bind_address']);
		}

		$port = self::DEFAULT_PORT;
		if (array_key_exists('port', $config) && is_numeric($config['port'])) {
			$port = intval($config['port']);
		}

		$path = self::DEFAULT_PATH;
		if (array_key_exists('path', $config) && is_string($config['path']) && trim($config['path']) !== '') {
			$path = self::normalizePath($config['path']);
		}

		self::$debug = self::DEFAULT_DEBUG;
		if (array_key_exists('debug', $config)) {
			self::$debug = filter_var($config['debug'], FILTER_VALIDATE_BOOLEAN);
		}

		self::debug('server_starting', 'Starting WebSocket server...');
		self::debug('heartbeat_configured', $heartbeat['interval'] === 0.0 ? 'Heartbeat disabled.' : sprintf('Heartbeat interval: %g s; pong timeout: %g s.', $heartbeat['interval'], $heartbeat['timeout']));
		self::debug('debug_enabled', 'Debug mode: enabled.');

		$loop = Loop::get();
		$timers->attachLoop($loop);
		try {
			self::$max_json_depth = $max_json_depth;
			$server = new OWebsocketServer($host, $port, $path, $bind_address, $loop, $heartbeat['interval'], $heartbeat['timeout'], $origin_policy, $limits, $inbound_limits);
			self::$server = $server;
			if (filter_var($config['handle_signals'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
				$server->installSignals(static function (): void { self::stop(); });
			}
			self::debug('server_listening', sprintf('Listening on: %s', $server->getAddress()));
			self::debug('server_running', 'WebSocket server is running.');
			$server->run();
		} finally {
			self::$stopping = true;
			try {
				self::$server?->stopAccepting();
				$timers->detachLoop();
				self::closeAllConnections();
			} finally {
				try {
					self::$server?->release();
				} finally {
					self::$server = null;
					self::$max_json_depth = OWebsocketMessageEnvelope::DEFAULT_DEPTH;
					self::$stopping = false;
					self::$current_connection_id = null;
				}
			}
		}
	}

	/**
	 * Register a new open connection
	 *
	 * @param ConnectionInterface $connection Connection object
	 *
	 * @return void
	 */
	public static function addConnection(ConnectionInterface $connection): void {
		if (self::$stopping) {
			self::closeDetachedConnection($connection);
			return;
		}
		$connection_id = $connection->resourceId;
		$registered = self::$connection_objects[$connection_id] ?? null;
		if ($registered === $connection) {
			return;
		}
		if ($registered !== null) {
			throw new RuntimeException('WebSocket connection identifier is already registered.');
		}

		self::$connections[$connection_id] = [
			'id' => $connection_id,
			'user_id' => null,
			'token' => null,
			'revision' => 0,
			'data' => []
		];

		self::$connection_objects[$connection_id] = $connection;
		self::emitLifecycle([new OWebsocketLifecycleNotification(
			OWebsocketLifecycleEvent::ConnectionOpened, $connection_id, null, null, 'open'
		)]);
	}

	/**
	 * Set current connection id
	 *
	 * @param int|string|null $connection_id Current connection identifier
	 *
	 * @return void
	 */
	public static function setCurrentConnectionId(int|string|null $connection_id): void {
		self::$current_connection_id = $connection_id === null
			? null
			: (self::$connections[$connection_id]['id'] ?? $connection_id);
	}

	/**
	 * Get current connection id
	 *
	 * @return int|string|null Current connection identifier
	 */
	public static function getCurrentConnectionId(): int|string|null {
		return self::$current_connection_id;
	}

	/**
	 * Run a transport callback for a registered socket and restore the previous
	 * live context, even when nested dispatch throws or closes a connection.
	 *
	 * @internal Transport adapter API; callbacks must execute synchronously.
	 * @param ConnectionInterface $connection Socket owning the callback.
	 * @param callable(): void $callback Callback to execute.
	 * @return void
	 */
	public static function withConnectionContext(ConnectionInterface $connection, callable $callback): void {
		if (!self::isRegisteredConnection($connection)) {
			return;
		}

		$previous_id = self::$current_connection_id;
		$previous = $previous_id === null ? null : (self::$connection_objects[$previous_id] ?? null);
		self::setCurrentConnectionId($connection->resourceId);
		try {
			$callback();
		} finally {
			self::setCurrentConnectionId($previous !== null && self::isRegisteredConnection($previous)
				? $previous->resourceId : null);
		}
	}

	/**
	 * Check object identity, not only the reusable transport resource identifier.
	 *
	 * @internal Transport and heartbeat adapter API.
	 * @param ConnectionInterface $connection Transport socket.
	 * @return bool Whether this exact socket is currently registered.
	 */
	public static function isRegisteredConnection(ConnectionInterface $connection): bool {
		return (self::$connection_objects[$connection->resourceId] ?? null) === $connection;
	}

	/**
	 * Remove the current connection from memory, without closing its transport.
	 * The last connection of a user also removes that user's data.
	 *
	 * @return void
	 */
	public static function removeConnection(): void {
		$id = self::$current_connection_id;
		if ($id === null) {
			return;
		}
		$connection = self::$connection_objects[$id] ?? null;
		if ($connection !== null) {
			self::emitLifecycle(self::detachConnectionObject($connection, 'manual_remove'));
		} else {
			self::$current_connection_id = null;
		}
	}

	/**
	 * Remove an exact socket once, ignoring delayed callbacks from old sockets.
	 *
	 * @internal Transport adapter API.
	 * @param ConnectionInterface $connection Closed or failed socket.
	 * @return bool Whether the socket was registered and removed.
	 */
	public static function removeConnectionObject(ConnectionInterface $connection): bool {
		$events = self::detachConnectionObject($connection, 'transport_closed');
		self::emitLifecycle($events);
		return $events !== [];
	}

	/**
	 * Commit removal and capture its events without invoking application code.
	 * This allows a user-wide clear to remove every socket before publishing.
	 * @param ConnectionInterface $connection Exact registered socket.
	 * @param string $reason Stable removal reason.
	 * @return list<OWebsocketLifecycleNotification> Ordered snapshots, empty for stale callbacks.
	 */
	private static function detachConnectionObject(ConnectionInterface $connection, string $reason): array {
		if (!self::isRegisteredConnection($connection)) {
			return [];
		}
		$id = self::$connections[$connection->resourceId]['id'];
		$user_id = self::$connections[$id]['user_id'];
		self::detachUserConnection($id, $user_id);
		self::$channel_registry?->removeAll($connection);
		$count = $user_id === null ? null : self::userConnectionCount($user_id);
		unset(self::$connections[$id], self::$connection_objects[$id]);
		self::$server?->forgetHeartbeat($connection);
		if (self::$current_connection_id === $id) {
			self::$current_connection_id = null;
		}
		$events = [];
		if ($reason === 'transport_error') {
			$events[] = new OWebsocketLifecycleNotification(
				OWebsocketLifecycleEvent::ConnectionError, $id, $user_id, $count, $reason
			);
		}
		if ($user_id !== null) {
			$events[] = new OWebsocketLifecycleNotification(
				OWebsocketLifecycleEvent::UserDisassociated, $id, $user_id, $count, $reason
			);
		}
		$events[] = new OWebsocketLifecycleNotification(
			OWebsocketLifecycleEvent::ConnectionClosed, $id, $user_id, $count, $reason
		);
		return $events;
	}

	/**
	 * Count the live associations for a user, not independently validated sessions.
	 * @param int|string $user_id User identifier.
	 * @return int Number of registered connections associated with the user.
	 */
	private static function userConnectionCount(int|string $user_id): int {
		return count(self::$users[$user_id]['connections'] ?? []);
	}

	/**
	 * Remove one connection from the user index and drop empty user records.
	 *
	 * @param int|string $connection_id Registered connection identifier.
	 * @param int|string|null $user_id Associated user, if any.
	 * @return void
	 */
	private static function detachUserConnection(int|string $connection_id, int|string|null $user_id): void {
		if ($user_id === null || !isset(self::$users[$user_id])) {
			return;
		}
		self::$users[$user_id]['connections'] = array_values(array_filter(
			self::$users[$user_id]['connections'],
			static fn (int|string $id): bool => $id !== $connection_id
		));
		if (self::$users[$user_id]['connections'] === []) {
			unset(self::$users[$user_id]);
		}
	}

	/**
	 * Unregister a failed socket before requesting transport closure.
	 *
	 * @internal Transport adapter API.
	 * @param ConnectionInterface $connection Failed socket.
	 * @return void
	 */
	public static function closeConnectionObject(ConnectionInterface $connection): void {
		$events = self::detachConnectionObject($connection, 'transport_error');
		if ($events !== []) {
			try {
				self::emitLifecycle($events);
			} finally {
				self::closeDetachedConnection($connection);
			}
		}
	}

	/**
	 * Retire the exact socket after a missed protocol pong without invalidating its credential.
	 * @internal Heartbeat adapter API.
	 * @param ConnectionInterface $connection Unresponsive socket.
	 * @return void
	 */
	public static function timeoutConnectionObject(ConnectionInterface $connection): void {
		$events = self::detachConnectionObject($connection, 'heartbeat_timeout');
		if ($events !== []) {
			try {
				self::emitLifecycle($events);
			} finally {
				self::closeDetachedConnection($connection);
			}
		}
	}

	/**
	 * Retire a socket that did not complete its initial credential validation.
	 * @internal Admission adapter API.
	 * @param ConnectionInterface $connection Exact expired socket.
	 * @return void
	 */
	public static function authenticationTimeoutConnectionObject(ConnectionInterface $connection): void {
		$events = self::detachConnectionObject($connection, 'authentication_timeout');
		if ($events !== []) {
			try {
				self::emitLifecycle($events);
			} finally {
				self::closeDetachedConnection($connection);
			}
		}
	}

	/**
	 * Retire a socket that exceeded an inbound limit, before hooks or protocol close.
	 * @internal Inbound transport adapter API.
	 * @param \Ratchet\WebSocket\WsConnection $connection Exact offending socket.
	 * @param OWebsocketInboundViolation $violation Fixed policy violation.
	 * @return void
	 */
	public static function rejectInboundConnection(\Ratchet\WebSocket\WsConnection $connection, OWebsocketInboundViolation $violation): void {
		if ($violation->close_code === 0) {
			return;
		}
		$events = self::detachConnectionObject($connection, $violation->reason);
		if ($events !== []) {
			try {
				self::emitLifecycle($events);
			} finally {
				try {
					$connection->close($violation->close_code);
				} catch (Throwable) {
					OWebsocketLogger::write('error', 'transport_close_failed', 'Transport close failed after inbound limit.');
				}
			}
		}
	}

	/**
	 * Request closure of a detached socket without interrupting other cleanup.
	 * The transport may throw or synchronously invoke another callback.
	 *
	 * @param ConnectionInterface $connection Detached socket.
	 * @return void
	 */
	private static function closeDetachedConnection(ConnectionInterface $connection): void {
		try {
			$connection->close();
		} catch (Throwable $e) {
			OWebsocketLogger::write('error', 'transport_close_failed', 'Transport close failed; connection was already removed.');
		}
	}

	/**
	 * Associate current connection with a user and its own credentials.
	 * This trusted application API does not validate the token.
	 * Session metadata is merged only while identity and token are unchanged.
	 * The separate user-level metadata view is retained for compatibility;
	 * do not use that view to authorize individual sessions.
	 *
	 * @param int|string $id User identifier
	 *
	 * @param string $token User token
	 *
	 * @param array<string, mixed> $data Extra user data
	 *
	 * @return void
	 */
	public static function setUserData(int|string $id, string $token, array $data = []): void {
		self::associateUser($id, $token, $data, false);
	}

	/**
	 * Commit identity and metadata; optionally replace instead of merging claims.
	 * Return false if a synchronous listener changes the committed association.
	 * @param int|string $id User identifier.
	 * @param string $token Connection-local credential.
	 * @param array<string, mixed> $data Metadata without trusted reserved fields.
	 * @param bool $replace_data Whether data is an authoritative validator snapshot.
	 * @return bool Whether the exact committed association survives delivery.
	 */
	private static function associateUser(int|string $id, string $token, array $data, bool $replace_data): bool {
		$current_connection_id = self::getCurrentConnectionId();

		if (is_null($current_connection_id)) {
			return false;
		}

		if (!array_key_exists($current_connection_id, self::$connections)) {
			return false;
		}

		if (array_key_exists('id', $data)) {
			unset($data['id']);
		}
		if (array_key_exists('token', $data)) {
			unset($data['token']);
		}

		$socket = self::$connection_objects[$current_connection_id];
		// PHP array keys alias canonical numeric strings and integers.
		// Preserve the identifier already stored in the user index.
		$id = self::$users[$id]['id'] ?? $id;
		$previous_user_id = self::$connections[$current_connection_id]['user_id'];
		$previous_token = self::$connections[$current_connection_id]['token'];
		$previous_data = self::$connections[$current_connection_id]['data'];
		// Membership belongs to a connection under its current identity/credential.
		// Clear before emitting association hooks, even on a same-user token rotation.
		if ($previous_user_id !== $id || $previous_token !== $token) {
			self::$channel_registry?->removeAll($socket);
		}
		$events = [];
		if ($previous_user_id !== $id) {
			self::detachUserConnection($current_connection_id, $previous_user_id);
			if ($previous_user_id !== null) {
				$events[] = new OWebsocketLifecycleNotification(
					OWebsocketLifecycleEvent::UserDisassociated, $current_connection_id,
					$previous_user_id, self::userConnectionCount($previous_user_id), 'identity_changed'
				);
			}
		}

		if (!array_key_exists($id, self::$users)) {
			self::$users[$id] = [
				'id' => $id,
				'connections' => [],
				'data' => $data
			];
		}
		else {
			self::$users[$id]['data'] = array_merge(self::$users[$id]['data'], $data);
		}

		if (!in_array($current_connection_id, self::$users[$id]['connections'], true)) {
			self::$users[$id]['connections'][] = $current_connection_id;
		}

		self::$connections[$current_connection_id]['user_id'] = $id;
		self::$connections[$current_connection_id]['token'] = $token;
		self::$connections[$current_connection_id]['data'] = !$replace_data && $previous_user_id === $id && $previous_token === $token
			? array_merge($previous_data, $data) : $data;
		$revision = ++self::$connections[$current_connection_id]['revision'];
		if ($previous_user_id !== $id) {
			$events[] = new OWebsocketLifecycleNotification(
				OWebsocketLifecycleEvent::UserAssociated, $current_connection_id, $id,
				self::userConnectionCount($id), $previous_user_id === null ? 'association' : 'identity_changed'
			);
			self::emitLifecycle($events);
		}
		return self::hasCurrentRevision($socket, $revision);
	}

	/**
	 * Resolve an explicit connection ID, or use the current connection when null.
	 * @param int|string|null $connection_id Optional explicit target.
	 * @return ConnectionInterface|null Exact registered socket, if present.
	 */
	private static function channelSocket(int|string|null $connection_id): ?ConnectionInterface {
		$id = $connection_id ?? self::$current_connection_id;
		return $id === null ? null : (self::$connection_objects[$id] ?? null);
	}

	/**
	 * Join a channel using trusted application code, not an authorization check.
	 * The application must authorize the target and channel before invoking this API.
	 * No automatic client action is registered. Anonymous membership is permitted.
	 * @param string $channel Case-sensitive channel name.
	 * @param int|string|null $connection_id Explicit target, or current connection.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return bool Whether a new membership was created; false if absent, stopping or already joined.
	 */
	public static function joinChannel(string $channel, int|string|null $connection_id = null): bool {
		OWebsocketChannelRegistry::validateName($channel);
		$socket = self::channelSocket($connection_id);
		if ($socket === null || self::$stopping) {
			return false;
		}
		self::$channel_registry ??= new OWebsocketChannelRegistry();
		return self::$channel_registry->join($channel, $socket);
	}

	/**
	 * Install a synchronous channel policy, or disable protected channel operations.
	 * A policy receives a channel, validated user ID and fresh connection-local claims
	 * (without the token). Only an explicit true permits access. The same policy
	 * governs authorized joins and delivery; trusted joinChannel() remains available.
	 * @param callable(string,int|string,array<string,mixed>):bool|null $authorizer Channel policy.
	 * @return void
	 */
	public static function setChannelAuthorizer(?callable $authorizer): void {
		// A new wrapper on every installation invalidates in-flight policy snapshots.
		self::$channel_authorizer = $authorizer === null ? null :
			static fn (string $channel, int|string $id, array $claims): mixed => $authorizer($channel, $id, $claims);
		self::$contextual_channel_authorizer = false;
	}

	/**
	 * Install a contextual policy in place of the legacy policy, or disable both.
	 * Joins receive Join and null; sends require an explicit immutable context.
	 * Only strict true authorizes. Reinstalling any policy invalidates snapshots.
	 * @param callable(string,int|string,array<string,mixed>,OWebsocketChannelOperation,?OWebsocketChannelContext):bool|null $authorizer Contextual policy.
	 * @return void
	 */
	public static function setContextualChannelAuthorizer(?callable $authorizer): void {
		self::$channel_authorizer = $authorizer === null ? null :
			static fn (string $channel, int|string $id, array $claims, OWebsocketChannelOperation $operation = OWebsocketChannelOperation::Join,
				?OWebsocketChannelContext $context = null): mixed => $authorizer($channel, $id, $claims, $operation, $context);
		self::$contextual_channel_authorizer = $authorizer !== null;
	}

	/**
	 * Authorize a new membership with freshly validated credentials and claims.
	 * Duplicate joins do not validate or change the existing membership.
	 * @param string $channel Case-sensitive channel name.
	 * @param int|string|null $connection_id Explicit target, or current connection.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return bool Whether a new authorized membership was created.
	 */
	public static function joinAuthorizedChannel(string $channel, int|string|null $connection_id = null): bool {
		OWebsocketChannelRegistry::validateName($channel);
		$socket = self::channelSocket($connection_id);
		$policy = self::$channel_authorizer;
		$validator = self::$validate_method;
		if ($socket === null || $policy === null || self::$authorizing_channel || self::$stopping
			|| self::$channel_registry?->membershipStamp($channel, $socket) !== null) {
			return false;
		}
		$revision = self::$connections[$socket->resourceId]['revision'];
		if (self::validateConnection($socket, $revision) !== OWebsocketOperationOutcome::Success || self::$validate_method !== $validator
			|| self::authorizeChannel($policy, $channel, $socket, $revision) !== OWebsocketOperationOutcome::Success
			|| self::$validate_method !== $validator) {
			return false;
		}
		self::$channel_registry ??= new OWebsocketChannelRegistry();
		return self::$channel_registry->join($channel, $socket);
	}

	/**
	 * Run the policy outside the implicit connection context and fail closed.
	 * Callers must validate the exact association before invoking this method.
	 * @param Closure $policy Policy captured before callbacks.
	 * @param string $channel Channel to authorize.
	 * @param ConnectionInterface $socket Exact recipient.
	 * @param int $revision Expected association revision.
	 * @param Closure|null $invoker Optional batch-local adapter of the same captured policy.
	 * @return OWebsocketOperationOutcome Result of this authorization stage.
	 */
	private static function authorizeChannel(Closure $policy, string $channel, ConnectionInterface $socket, int $revision,
		?Closure $invoker = null): OWebsocketOperationOutcome {
		if (self::$stopping) {
			return OWebsocketOperationOutcome::Stopping;
		}
		if (self::$authorizing_channel) {
			return OWebsocketOperationOutcome::Reentrant;
		}
		if (self::$channel_authorizer !== $policy || !self::hasConnectionRevision($socket, $revision)) {
			return OWebsocketOperationOutcome::Stale;
		}
		$entry = self::$connections[$socket->resourceId];
		if ($entry['user_id'] === null) {
			return OWebsocketOperationOutcome::Denied;
		}
		$outcome = OWebsocketOperationOutcome::Denied;
		self::$authorizing_channel = true;
		try {
			$invoker ??= $policy;
			self::withoutConnectionContext(static function () use ($invoker, $channel, $entry, &$outcome): void {
				$result = $invoker($channel, $entry['user_id'], $entry['data']);
				$outcome = match ($result) {
					true => OWebsocketOperationOutcome::Success,
					false => OWebsocketOperationOutcome::Denied,
					default => OWebsocketOperationOutcome::InvalidCallbackResult,
				};
			});
		} catch (Throwable) {
			OWebsocketLogger::write('error', 'channel_authorizer_failed', 'Channel authorizer failed.');
			return OWebsocketOperationOutcome::CallbackFailed;
		} finally {
			self::$authorizing_channel = false;
		}
		if (self::$stopping) {
			return OWebsocketOperationOutcome::Stopping;
		}
		if (self::$channel_authorizer !== $policy || !self::hasConnectionRevision($socket, $revision)) {
			return OWebsocketOperationOutcome::Stale;
		}
		return $outcome;
	}

	/**
	 * Remove a connection from one channel without closing it.
	 * @param string $channel Case-sensitive channel name.
	 * @param int|string|null $connection_id Explicit target, or current connection.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return bool Whether a membership was removed.
	 */
	public static function leaveChannel(string $channel, int|string|null $connection_id = null): bool {
		OWebsocketChannelRegistry::validateName($channel);
		$socket = self::channelSocket($connection_id);
		return $socket !== null && (self::$channel_registry?->leave($channel, $socket) ?? false);
	}

	/**
	 * List current member connection identifiers for trusted server-side inspection.
	 * Membership is not proof of authorization or a stable delivery target.
	 * @param string $channel Case-sensitive channel name.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return list<int|string> Snapshot of connection IDs, empty if absent.
	 */
	public static function getChannelConnections(string $channel): array {
		OWebsocketChannelRegistry::validateName($channel);
		return array_map(static fn (ConnectionInterface $socket): int|string => $socket->resourceId,
			self::$channel_registry?->members($channel) ?? []);
	}

	/**
	 * List channels of a connection for trusted server-side inspection.
	 * @param int|string|null $connection_id Explicit target, or current connection.
	 * @return list<string> Snapshot of channel names, empty if absent.
	 */
	public static function getConnectionChannels(int|string|null $connection_id = null): array {
		$socket = self::channelSocket($connection_id);
		return $socket === null ? [] : (self::$channel_registry?->channelsFor($socket) ?? []);
	}

	/**
	 * Remove all channel memberships of a connection without closing it.
	 * @param int|string|null $connection_id Explicit target, or current connection.
	 * @return int Number of removed memberships, zero if absent.
	 */
	public static function removeConnectionFromAllChannels(int|string|null $connection_id = null): int {
		$socket = self::channelSocket($connection_id);
		return $socket === null ? 0 : (self::$channel_registry?->removeAll($socket) ?? 0);
	}

	/**
	 * Return connection-local identity, token and metadata without an explicit ID.
	 * With a user ID, return the legacy shared metadata view without credentials.
	 * The latter is not a session identity and must not be used for authorization.
	 *
	 * @param int|string|null $id Explicit user identifier, or null for current connection.
	 * @return ?array<string, mixed> User data, or null if not associated.
	 */
	public static function getUserData(int|string|null $id = null): ?array {
		if ($id !== null) {
			$user = self::$users[$id] ?? null;
			return $user === null ? null : array_merge(['id' => $user['id']], $user['data']);
		}

		$current = self::$current_connection_id;
		$connection = $current === null ? null : (self::$connections[$current] ?? null);
		if ($connection === null || $connection['user_id'] === null) {
			return null;
		}
		return array_merge([
			'id' => $connection['user_id'],
			'token' => $connection['token'],
		], $connection['data']);
	}

	/**
	 * Revoke one currently registered socket, including an anonymous connection.
	 * The identifier is process-local and may be reused after a socket closes.
	 *
	 * @param int|string $connection_id Live connection identifier.
	 * @return bool Whether a connection was removed and closure requested.
	 */
	public static function revokeConnection(int|string $connection_id): bool {
		$connection = self::$connection_objects[$connection_id] ?? null;
		return $connection !== null && self::revokeConnections([$connection], 'connection_revoked') === 1;
	}

	/**
	 * Revoke all current connections of a user using the exact same credential.
	 * This is a local eviction, not persistent token invalidation. The application
	 * must invalidate the credential in its authoritative store before eviction
	 * if future authentication with that credential must be prevented.
	 *
	 * @param int|string $id Associated user identifier.
	 * @param string $token Exact nonblank credential, never included in notifications.
	 * @return int Number of registered connections removed.
	 */
	public static function revokeSession(int|string $id, string $token): int {
		if (trim($token) === '' || !isset(self::$users[$id])) {
			return 0;
		}
		$user_id = self::$users[$id]['id'];
		return self::revokeConnections(
			self::collectUserConnections($user_id, $token), 'session_revoked',
			OWebsocketLifecycleEvent::SessionRevoked, $user_id
		);
	}

	/**
	 * Revoke every currently associated connection of a user.
	 * This does not invalidate external credentials or prevent future logins.
	 *
	 * @param int|string $id User identifier.
	 * @return int Number of registered connections removed.
	 */
	public static function revokeUser(int|string $id): int {
		return self::revokeUserConnections($id, 'user_revoked');
	}

	/**
	 * Clear user data and close all user connections (legacy facade).
	 * A null identifier selects the user associated with the current connection.
	 * Existing callers retain the user_clear lifecycle reason.
	 *
	 * @param int|string|null $id Explicit user identifier or null for current user.
	 * @return void
	 */
	public static function clearUserData(int|string|null $id = null): void {
		$id ??= self::getUserData()['id'] ?? null;
		if ($id !== null) {
			self::revokeUserConnections($id, 'user_clear');
		}
	}

	/**
	 * Revoke the current set of a user's sockets with the supplied reason.
	 *
	 * @param int|string $id User identifier.
	 * @param string $reason Stable lifecycle reason.
	 * @return int Number of connections removed.
	 */
	private static function revokeUserConnections(int|string $id, string $reason): int {
		if (!isset(self::$users[$id])) {
			return 0;
		}
		$user_id = self::$users[$id]['id'];
		return self::revokeConnections(self::collectUserConnections($user_id), $reason,
			OWebsocketLifecycleEvent::UserRevoked, $user_id);
	}

	/**
	 * Snapshot matching exact socket objects before invoking application code.
	 * A null credential selects every socket of the specified user.
	 *
	 * @param int|string $id Canonical user identifier.
	 * @param string|null $token Optional exact credential filter.
	 * @return list<ConnectionInterface> Matching live sockets.
	 */
	private static function collectUserConnections(int|string $id, ?string $token = null): array {
		$connections = [];
		foreach (self::$users[$id]['connections'] ?? [] as $connection_id) {
			$entry = self::$connections[$connection_id] ?? null;
			$connection = self::$connection_objects[$connection_id] ?? null;
			if ($connection !== null && $entry !== null && $entry['user_id'] === $id
				&& ($token === null || $entry['token'] === $token)) {
				$connections[] = $connection;
			}
		}
		return $connections;
	}

	/**
	 * Commit an entire revocation batch before delivering notifications or
	 * closing transports. Reentrant and stale close callbacks are harmless.
	 * The count refers to removed registrations, not confirmed TCP closure.
	 *
	 * @param list<ConnectionInterface> $connections Snapshot of target sockets.
	 * @param string $reason Stable lifecycle reason.
	 * @param OWebsocketLifecycleEvent|null $summary Optional user/session summary event.
	 * @param int|string|null $user_id User identifier for the summary event.
	 * @return int Number of registered sockets actually removed.
	 */
	private static function revokeConnections(array $connections, string $reason,
		?OWebsocketLifecycleEvent $summary = null, int|string|null $user_id = null): int {
		$events = [];
		$removed = [];
		foreach ($connections as $connection) {
			$notifications = self::detachConnectionObject($connection, $reason);
			if ($notifications !== []) {
				$removed[] = $connection;
				foreach ($notifications as $notification) {
					$events[] = $notification;
				}
			}
		}
		if ($removed === []) {
			return 0;
		}
		if ($summary !== null && $user_id !== null) {
			$events[] = new OWebsocketLifecycleNotification($summary, null, $user_id,
				self::userConnectionCount($user_id), $reason);
		}
		try {
			self::emitLifecycle($events);
		} finally {
			foreach ($removed as $connection) {
				self::closeDetachedConnection($connection);
			}
		}
		return count($removed);
	}

	/**
	 * Check if current connection has user data
	 *
	 * @return bool Indicates if current connection has user data
	 */
	public static function hasUserData(): bool {
		$current_connection_id = self::getCurrentConnectionId();

		if (is_null($current_connection_id)) {
			return false;
		}

		if (!array_key_exists($current_connection_id, self::$connections)) {
			return false;
		}

		return !is_null(self::$connections[$current_connection_id]['user_id']);
	}

	/**
	 * Validate a credential and establish its identity on the current socket.
	 * A rejected login does not replace an existing association. An explicit
	 * successful login emits UserAuthenticated, unlike trusted setUserData().
	 * @param string $token Candidate credential, treated as opaque.
	 * @return bool Whether the login succeeds and its association survives hooks.
	 */
	public static function authenticate(string $token): bool {
		$id = self::$current_connection_id;
		$socket = $id === null ? null : (self::$connection_objects[$id] ?? null);
		if ($socket === null || self::$stopping) {
			return false;
		}
		$revision = self::$connections[$id]['revision'];
		$validator = self::$validate_method;
		$validated = self::validateToken($token);
		if ($validated === null || !self::hasCurrentRevision($socket, $revision) || self::$stopping) {
			return false;
		}
		if (!self::associateUser($validated['id'], $token, $validated, true) || self::$stopping
			|| self::$validate_method !== $validator) {
			return false;
		}
		$revision = self::$connections[$id]['revision'];
		$user_id = self::$connections[$id]['user_id'];
		self::emitLifecycle([new OWebsocketLifecycleNotification(
			OWebsocketLifecycleEvent::UserAuthenticated, $id, $user_id,
			self::userConnectionCount($user_id), 'authentication'
		)]);
		$success = self::hasCurrentRevision($socket, $revision) && !self::$stopping
			&& self::$validate_method === $validator;
		if ($success) {
			self::$server?->markValidated($socket);
		}
		return $success;
	}

	/**
	 * Check current credentials against the configured validator now; no cache.
	 * Association alone is insufficient and a mismatched identity is rejected.
	 * @return bool Whether the current connection passes fresh validation.
	 */
	public static function isAuthenticated(): bool {
		return self::validateCurrentConnection();
	}

	/**
	 * Verify the same exact socket and association revision still own the context.
	 * @param ConnectionInterface $socket Original socket.
	 * @param int $revision Original association revision.
	 * @return bool Whether the context and association remain unchanged.
	 */
	private static function hasCurrentRevision(ConnectionInterface $socket, int $revision): bool {
		$id = self::$current_connection_id;
		return $id !== null && (self::$connection_objects[$id] ?? null) === $socket
			&& self::$connections[$id]['revision'] === $revision;
	}

	/**
	 * Check exact socket and association revision without changing the caller context.
	 * @param ConnectionInterface $socket Target socket.
	 * @param int $revision Expected association revision.
	 * @return bool Whether the snapshot still matches the live registration.
	 */
	private static function hasConnectionRevision(ConnectionInterface $socket, int $revision): bool {
		return self::isRegisteredConnection($socket)
			&& self::$connections[$socket->resourceId]['revision'] === $revision;
	}

	/**
	 * Validate a snapshot of a recipient and refresh its connection-local claims.
	 * Never adopt another identity or change the implicit connection context.
	 * @param ConnectionInterface $socket Exact registered socket.
	 * @param int $revision Association revision captured before validation.
	 * @return OWebsocketOperationOutcome Result of fresh credential validation.
	 */
	private static function validateConnection(ConnectionInterface $socket, int $revision): OWebsocketOperationOutcome {
		if (self::$stopping) {
			return OWebsocketOperationOutcome::Stopping;
		}
		if (!self::hasConnectionRevision($socket, $revision)) {
			return OWebsocketOperationOutcome::Stale;
		}
		$id = $socket->resourceId;
		$entry = self::$connections[$id];
		if ($entry['user_id'] === null || $entry['token'] === null) {
			return OWebsocketOperationOutcome::Denied;
		}
		$validated = self::validateTokenResult($entry['token']);
		if ($validated === OWebsocketOperationOutcome::CallbackFailed) {
			return $validated;
		}
		if (self::$stopping) {
			return OWebsocketOperationOutcome::Stopping;
		}
		if (!self::hasConnectionRevision($socket, $revision)) {
			return OWebsocketOperationOutcome::Stale;
		}
		if ($validated instanceof OWebsocketOperationOutcome) {
			return $validated;
		}
		if ((string) $validated['id'] !== (string) $entry['user_id']) {
			return OWebsocketOperationOutcome::Denied;
		}
		unset($validated['id'], $validated['token']);
		// The validator is authoritative: removed claims must not survive.
		self::$connections[$id]['data'] = $validated;
		self::$users[$entry['user_id']]['data'] = array_merge(self::$users[$entry['user_id']]['data'], $validated);
		self::$server?->markValidated($socket);
		return OWebsocketOperationOutcome::Success;
	}

	/**
	 * Validate the current connection exactly once and keep its context intact.
	 * @return bool Whether the original connection is still authorized.
	 */
	private static function validateCurrentConnection(): bool {
		$id = self::$current_connection_id;
		$socket = $id === null ? null : (self::$connection_objects[$id] ?? null);
		if ($socket === null) {
			return false;
		}
		$revision = self::$connections[$id]['revision'];
		return self::validateConnection($socket, $revision) === OWebsocketOperationOutcome::Success && self::hasCurrentRevision($socket, $revision);
	}

	/**
	 * Queue valid JSON for an exact live socket. A failing transport is removed
	 * and closed without interrupting delivery to the other recipients.
	 * @param ConnectionInterface $socket Exact target socket.
	 * @param string $json Previously validated JSON.
	 * @return OWebsocketOperationOutcome Result of the transport invocation, not receipt.
	 */
	private static function deliver(ConnectionInterface $socket, string $json): OWebsocketOperationOutcome {
		if (self::$stopping) {
			return OWebsocketOperationOutcome::Stopping;
		}
		if (!self::isRegisteredConnection($socket)) {
			return OWebsocketOperationOutcome::Stale;
		}
		try {
			self::withoutConnectionContext(static function () use ($socket, $json): void {
				$socket->send($json);
			});
			return OWebsocketOperationOutcome::Success;
		} catch (Throwable $e) {
			OWebsocketLogger::write('error', 'transport_send_failed', 'Transport send failed.');
			self::closeConnectionObject($socket);
			return OWebsocketOperationOutcome::TransportFailed;
		}
	}

	/**
	 * Send public JSON or a protocol/application response to the current socket.
	 * This method intentionally does not authenticate: login and errors need it.
	 * Use sendAuthenticated() for protected application messages outside dispatch.
	 * @param string $json JSON string to send.
	 * @return void
	 */
	public static function send(string $json): void {
		$id = self::$current_connection_id;
		$socket = $id === null ? null : (self::$connection_objects[$id] ?? null);
		if ($socket !== null && self::isValidJson($json)) {
			self::deliver($socket, $json);
		}
	}

	/**
	 * Send JSON to the current connection only after fresh credential validation.
	 * @param string $json JSON string to send.
	 * @return bool Whether the current socket was authorized and accepted the send call.
	 */
	public static function sendAuthenticated(string $json): bool {
		$id = self::$current_connection_id;
		$socket = $id === null ? null : (self::$connection_objects[$id] ?? null);
		if ($socket === null || !self::isValidJson($json)) {
			return false;
		}
		$revision = self::$connections[$id]['revision'];
		return self::validateConnection($socket, $revision) === OWebsocketOperationOutcome::Success && self::hasCurrentRevision($socket, $revision)
			&& self::deliver($socket, $json) === OWebsocketOperationOutcome::Success;
	}

	/**
	 * Send protected JSON to the user's independently validated connections.
	 * Invalid credentials are skipped without closing the transport.
	 * @param int|string $id User identifier.
	 * @param string $json JSON string to send.
	 * @return void
	 */
	public static function sendToUser(int|string $id, string $json): void {
		if (self::$stopping || !self::isValidJson($json) || !isset(self::$users[$id])) {
			return;
		}
		self::deliverAuthenticated(self::collectUserConnections(self::$users[$id]['id']), $json);
	}

	/**
	 * Send public JSON to all active connections, including anonymous peers.
	 * @param string $json JSON string to send.
	 * @return void
	 */
	public static function broadcast(string $json): void {
		if (self::$stopping || !self::isValidJson($json)) {
			return;
		}
		foreach (array_values(self::$connection_objects) as $socket) {
			self::deliver($socket, $json);
		}
	}

	/**
	 * Send protected JSON only to connections passing fresh credential validation.
	 * @param string $json JSON string to send.
	 * @return void
	 */
	public static function broadcastAuthenticated(string $json): void {
		if (self::$stopping || !self::isValidJson($json)) {
			return;
		}
		self::deliverAuthenticated(array_values(self::$connection_objects), $json);
	}

	/**
	 * Deliver protected JSON to a channel after fresh credentials and permissions.
	 * @param string $channel Case-sensitive channel name.
	 * @param string $json JSON payload.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return int Number of successful transport send calls, not acknowledgements.
	 */
	public static function sendToChannel(string $channel, string $json): int {
		return self::sendToChannels([$channel], $json);
	}

	/**
	 * Deliver once per exact socket across the union of selected channels.
	 * All channel names are checked before any side effects. Snapshot association
	 * revisions and membership lifetimes before invoking any application callback.
	 * A recipient must still belong to an original selected channel and be allowed
	 * by the current policy for at least one such channel. No authorization cache.
	 * @param list<string> $channels Case-sensitive channel names.
	 * @param string $json JSON payload.
	 * @throws \InvalidArgumentException If the channel list or any name is invalid.
	 * @return int Number of successful transport send calls.
	 */
	public static function sendToChannels(array $channels, string $json): int {
		return self::distributeChannels($channels, $json, false);
	}

	/**
	 * Deliver to a protected channel and report aggregate outcomes of the attempt.
	 * @param string $channel Case-sensitive channel name.
	 * @param string $json JSON payload.
	 * @param OWebsocketChannelContext|null $context Metadata required by a contextual policy.
	 * @throws \InvalidArgumentException If the channel name is invalid.
	 * @return OWebsocketDeliveryResult Aggregate result, not a receipt.
	 */
	public static function sendToChannelDetailed(string $channel, string $json, ?OWebsocketChannelContext $context = null): OWebsocketDeliveryResult {
		return self::sendToChannelsDetailed([$channel], $json, $context);
	}

	/**
	 * Deliver once per exact socket across the selected union with detailed outcomes.
	 * @param list<string> $channels Case-sensitive channel names.
	 * @param string $json JSON payload.
	 * @param OWebsocketChannelContext|null $context Metadata required by a contextual policy.
	 * @throws \InvalidArgumentException If the channel list or any name is invalid.
	 * @return OWebsocketDeliveryResult Aggregate result, not a receipt.
	 */
	public static function sendToChannelsDetailed(array $channels, string $json, ?OWebsocketChannelContext $context = null): OWebsocketDeliveryResult {
		return self::distributeChannels($channels, $json, true, $context);
	}

	/**
	 * Shared engine for legacy counts and detailed distribution. No callbacks are
	 * invoked until all names are checked and the exact recipient union is captured.
	 * The legacy path avoids aggregate counters and anonymous recipient snapshots.
	 * @param list<string> $channels Selected channels.
	 * @param string $json JSON payload.
	 * @param bool $detailed Whether to collect the aggregate result.
	 * @param OWebsocketChannelContext|null $context Explicit per-call authorization metadata.
	 * @return int|OWebsocketDeliveryResult Accepted count or detailed result.
	 */
	private static function distributeChannels(array $channels, string $json, bool $detailed, ?OWebsocketChannelContext $context = null): int|OWebsocketDeliveryResult {
		if (!array_is_list($channels)) {
			throw new \InvalidArgumentException('Invalid WebSocket channel list.');
		}
		$unique = [];
		foreach ($channels as $channel) {
			if (!is_string($channel)) {
				throw new \InvalidArgumentException('Invalid WebSocket channel name.');
			}
			OWebsocketChannelRegistry::validateName($channel);
			$unique[$channel] = true;
		}
		$policy = self::$channel_authorizer;
		$validator = self::$validate_method;
		$registry = self::$channel_registry;
		// Preserve the legacy early exit, including skipping JSON decoding when disabled.
		if (!$detailed && ($policy === null || $registry === null || self::$authorizing_channel || self::$stopping)) {
			return 0;
		}
		$abort = match (true) {
			self::$stopping => OWebsocketDeliveryAbortReason::Stopping,
			self::$authorizing_channel || self::$validating_token || self::$contextual_distribution_active => OWebsocketDeliveryAbortReason::Reentrant,
			!self::isValidJson($json) => OWebsocketDeliveryAbortReason::InvalidJson,
			$unique === [] => null,
			$policy === null => OWebsocketDeliveryAbortReason::MissingAuthorizer,
			$validator === null => OWebsocketDeliveryAbortReason::MissingValidator,
			self::$contextual_channel_authorizer && $context === null => OWebsocketDeliveryAbortReason::ContextRequired,
			!self::$contextual_channel_authorizer && $context !== null => OWebsocketDeliveryAbortReason::ContextUnsupported,
			default => null,
		};
		if ($abort !== null || $unique === [] || $registry === null) {
			return $detailed ? new OWebsocketDeliveryResult(0, 0, 0, 0, 0, 0, 0, 0, $abort) : 0;
		}
		$recipients = [];
		foreach (array_keys($unique) as $channel) {
			foreach ($registry->members($channel) as $socket) {
				if (!self::isRegisteredConnection($socket)) {
					continue;
				}
				$entry = self::$connections[$socket->resourceId];
				if (!$detailed && ($entry['user_id'] === null || $entry['token'] === null || trim($entry['token']) === '')) {
					continue;
				}
				$key = spl_object_id($socket);
				$recipients[$key] ??= ['socket' => $socket, 'revision' => $entry['revision'], 'memberships' => []];
				$recipients[$key]['memberships'][$channel] = $registry->membershipStamp($channel, $socket);
			}
		}
		// Adapt the contextual invocation once per batch, not once per candidate.
		// The original policy remains the identity checked throughout the snapshot.
		$invoker = null;
		if ($context !== null) {
			$invoker = static fn (string $channel, int|string $id, array $claims): mixed =>
				$policy($channel, $id, $claims, OWebsocketChannelOperation::Send, $context);
			// Guard contextual batches through transport callbacks too. Only a bool
			// is shared; the context itself remains on this call stack.
			self::$contextual_distribution_active = true;
		}
		try {
			$sent = 0;
			$counts = $detailed ? array_fill_keys(['denied', 'skipped', 'authenticationFailures', 'authorizationFailures', 'transportFailures'], 0) : [];
			$attempt_failures = 0;
			foreach ($recipients as $recipient) {
				if (self::$stopping || self::$channel_authorizer !== $policy || self::$validate_method !== $validator
					|| self::$channel_registry !== $registry) {
					break;
				}
				$socket = $recipient['socket'];
				$revision = $recipient['revision'];
				$memberships = array_filter($recipient['memberships'], static fn (object $stamp, string $channel): bool =>
					$registry->membershipStamp($channel, $socket) === $stamp, ARRAY_FILTER_USE_BOTH);
				if ($memberships === []) {
					if ($detailed) {
						$counts['skipped']++;
					}
					continue;
				}
				$validated = self::validateConnection($socket, $revision);
				if ($validated !== OWebsocketOperationOutcome::Success || self::$validate_method !== $validator) {
					if ($detailed) {
						if (self::isTechnicalCallbackFailure($validated)) {
							$counts['authenticationFailures']++;
						} elseif ($validated === OWebsocketOperationOutcome::Denied
							&& self::channelBatchAbortReason($policy, $validator, $registry) === null
							&& self::hasConnectionRevision($socket, $revision)
							&& self::hasOriginalMembership($registry, $socket, $memberships)) {
							$counts['denied']++;
						} else {
							$counts['skipped']++;
						}
					}
					continue;
				}
				$failed = false;
				$denied_memberships = [];
				foreach ($memberships as $channel => $stamp) {
					if (self::$channel_registry !== $registry || $registry->membershipStamp($channel, $socket) !== $stamp
						|| self::$validate_method !== $validator) {
						continue;
					}
					$outcome = self::authorizeChannel($policy, $channel, $socket, $revision, $invoker);
					if ($outcome === OWebsocketOperationOutcome::Success && self::$validate_method === $validator
						&& self::$channel_registry === $registry && $registry->membershipStamp($channel, $socket) === $stamp) {
						$delivery = self::deliver($socket, $json);
						if ($delivery === OWebsocketOperationOutcome::Success) {
							$sent++;
						} elseif ($detailed) {
							$counts[$delivery === OWebsocketOperationOutcome::TransportFailed ? 'transportFailures' : 'skipped']++;
						}
						continue 2;
					}
					if ($detailed) {
						if (self::isTechnicalCallbackFailure($outcome)) {
							$failed = true;
							$attempt_failures++;
						} elseif ($outcome === OWebsocketOperationOutcome::Denied) {
							$denied_memberships[$channel] = $stamp;
						}
					}
				}
				if ($detailed) {
					if ($failed) {
						$counts['authorizationFailures']++;
					} elseif ($denied_memberships !== [] && self::channelBatchAbortReason($policy, $validator, $registry) === null
						&& self::hasConnectionRevision($socket, $revision)
						&& self::hasOriginalMembership($registry, $socket, $denied_memberships)) {
						$counts['denied']++;
					} else {
						$counts['skipped']++;
					}
				}
			}
			// Check also after the final recipient: a completed send callback can
			// invalidate the batch without undoing an already accepted transport call.
			return $detailed ? new OWebsocketDeliveryResult(count($recipients), $sent, $counts['denied'],
				$counts['skipped'], $counts['authenticationFailures'], $counts['authorizationFailures'],
				$counts['transportFailures'], $attempt_failures, self::channelBatchAbortReason($policy, $validator, $registry)) : $sent;
		} finally {
			if ($context !== null) {
				self::$contextual_distribution_active = false;
			}
		}
	}

	/**
	 * Determine whether a captured batch may still authorize recipients.
	 * @param Closure $policy Original channel policy.
	 * @param Closure $validator Original credential validator.
	 * @param OWebsocketChannelRegistry $registry Original membership registry.
	 * @return OWebsocketDeliveryAbortReason|null Current interruption, if any.
	 */
	private static function channelBatchAbortReason(Closure $policy, Closure $validator,
		OWebsocketChannelRegistry $registry): ?OWebsocketDeliveryAbortReason {
		return match (true) {
			self::$stopping => OWebsocketDeliveryAbortReason::Stopping,
			self::$channel_authorizer !== $policy => OWebsocketDeliveryAbortReason::PolicyChanged,
			self::$validate_method !== $validator => OWebsocketDeliveryAbortReason::ValidatorChanged,
			self::$channel_registry !== $registry => OWebsocketDeliveryAbortReason::RegistryChanged,
			default => null,
		};
	}

	/**
	 * Distinguish technical callback failure from a permission decision or stale state.
	 * @param OWebsocketOperationOutcome $outcome Stage result.
	 * @return bool Whether a stage could not complete its callback contract.
	 */
	private static function isTechnicalCallbackFailure(OWebsocketOperationOutcome $outcome): bool {
		return match ($outcome) {
			OWebsocketOperationOutcome::CallbackFailed, OWebsocketOperationOutcome::InvalidCallbackResult,
			OWebsocketOperationOutcome::Unavailable, OWebsocketOperationOutcome::Reentrant => true,
			default => false,
		};
	}

	/**
	 * Check whether at least one original selected membership is still present.
	 * Used only when classifying a non-accepted detailed result.
	 * @param OWebsocketChannelRegistry $registry Original membership registry.
	 * @param ConnectionInterface $socket Exact recipient.
	 * @param array<string,object> $memberships Original membership stamps.
	 * @return bool Whether any supplied membership remains unchanged.
	 */
	private static function hasOriginalMembership(OWebsocketChannelRegistry $registry, ConnectionInterface $socket,
		array $memberships): bool {
		foreach ($memberships as $channel => $stamp) {
			if ($registry->membershipStamp($channel, $socket) === $stamp) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Snapshot recipient revisions before invoking any application callback.
	 * A removed, replaced or reassociated recipient is skipped even if its ID
	 * is reused. Every remaining recipient is independently validated once.
	 * @param list<ConnectionInterface> $sockets Candidate sockets.
	 * @param string $json Previously validated JSON.
	 * @return void
	 */
	private static function deliverAuthenticated(array $sockets, string $json): void {
		$recipients = [];
		foreach ($sockets as $socket) {
			if (self::isRegisteredConnection($socket)) {
				$entry = self::$connections[$socket->resourceId];
				if ($entry['user_id'] !== null && $entry['token'] !== null && trim($entry['token']) !== '') {
					$recipients[] = [$socket, $entry['revision']];
				}
			}
		}
		foreach ($recipients as [$socket, $revision]) {
			if (self::validateConnection($socket, $revision) === OWebsocketOperationOutcome::Success) {
				self::deliver($socket, $json);
			}
		}
	}

	/**
	 * Check if a string contains valid JSON
	 *
	 * @param string $json String to be validated
	 *
	 * @return bool Indicates if the string is valid JSON
	 */
	public static function isValidJson(string $json): bool {
		json_decode($json);
		return json_last_error() === JSON_ERROR_NONE;
	}

	/**
	 * Validate an opaque credential with the configured synchronous callback.
	 * Empty tokens, invalid results, recursive calls and failures are rejected.
	 * The callback receives only the token and runs without connection context.
	 * @param string $token Candidate credential.
	 * @return ?array<string, mixed> Validated identity and metadata, or null.
	 */
	public static function validateToken(string $token): ?array {
		$result = self::validateTokenResult($token);
		return is_array($result) ? $result : null;
	}

	/**
	 * Preserve the reason for a rejected credential without exposing exceptions.
	 * A null callback result is an ordinary denial; a malformed result is a failure.
	 * Valid claims are returned directly, without a per-recipient result allocation.
	 * @param string $token Candidate credential.
	 * @return array<string,mixed>|OWebsocketOperationOutcome Validated claims or rejection outcome.
	 */
	private static function validateTokenResult(string $token): array|OWebsocketOperationOutcome {
		$validator = self::$validate_method;
		if ($validator === null) {
			return OWebsocketOperationOutcome::Unavailable;
		}
		if (trim($token) === '') {
			return OWebsocketOperationOutcome::Denied;
		}
		if (self::$validating_token) {
			return OWebsocketOperationOutcome::Reentrant;
		}
		$result = null;
		self::$validating_token = true;
		try {
			self::withoutConnectionContext(static function () use ($validator, $token, &$result): void {
				$result = $validator($token);
			});
		} catch (Throwable $e) {
			OWebsocketLogger::write('error', 'validator_failed', 'Token validator failed.');
			return OWebsocketOperationOutcome::CallbackFailed;
		} finally {
			self::$validating_token = false;
		}
		if (self::$validate_method !== $validator) {
			return OWebsocketOperationOutcome::Stale;
		}
		if ($result === null) {
			return OWebsocketOperationOutcome::Denied;
		}
		if (!is_array($result)) {
			return OWebsocketOperationOutcome::InvalidCallbackResult;
		}
		$id = $result['id'] ?? null;
		if (!is_int($id) && (!is_string($id) || trim($id) === '')) {
			return OWebsocketOperationOutcome::InvalidCallbackResult;
		}
		unset($result['token']);
		return $result;
	}

	/**
	 * Configure optional correlation of native dispatcher errors. Null disables it.
	 * The policy persists across server runs, like the token validator.
	 * Use a dedicated, non-secret request identifier; never select a credential field.
	 * @param list<string>|null $path Exact object-property path, or null to disable.
	 * @param int $max_length Maximum ASCII identifier length in bytes (1..128).
	 * @throws \InvalidArgumentException For an invalid enabled policy.
	 * @return void
	 */
	public static function setErrorCorrelation(?array $path, int $max_length = 64): void {
		self::$error_correlation = $path === null ? null : new OWebsocketErrorCorrelation($path, $max_length);
	}

	/**
	 * Enable bounded typed JSON analysis, optionally with an application contract validator.
	 * The validator runs after action lookup and protected authentication, without a socket context.
	 * Policy changes apply to subsequent dispatches; the default is disabled.
	 * @param bool $enabled Whether to reject duplicate names and analysis budget violations.
	 * @param (callable(string, OWebsocketJsonValue): bool)|null $validator Optional synchronous contract validator.
	 * @throws \InvalidArgumentException If a validator is supplied while strict mode is disabled.
	 * @return void
	 */
	public static function setStrictJson(bool $enabled, ?callable $validator = null): void {
		if (!$enabled && $validator !== null) {
			throw new \InvalidArgumentException('Cannot configure a JSON validator while strict JSON is disabled.');
		}
		self::$json_validator = $validator === null ? null : Closure::fromCallable($validator);
		self::$strict_json = $enabled;
	}

	/**
	 * Obtain the original typed root for the exact request during its component render.
	 * No implicit current-message lookup; outside the render or in legacy mode returns null.
	 * @param ORequest $request Exact request supplied to the component.
	 * @return OWebsocketJsonValue|null Immutable original JSON view.
	 */
	public static function getOriginalJson(ORequest $request): ?OWebsocketJsonValue {
		return self::$original_json[$request] ?? null;
	}

	/**
	 * Invoke the optional application validator without an implicit socket or recursive invocation.
	 * A false result is a contract rejection; exceptions and non-boolean results are technical errors.
	 * @param Closure $validator Captured validator.
	 * @param string $action Registered action name.
	 * @param OWebsocketJsonValue $original Original typed JSON root.
	 * @return OWebsocketError|null Rejection or successful validation.
	 */
	private static function validateOriginalJson(Closure $validator, string $action, OWebsocketJsonValue $original): ?OWebsocketError {
		if (self::$validating_json) {
			return OWebsocketError::ServerError;
		}
		self::$validating_json = true;
		try {
			$result = null;
			self::withoutConnectionContext(static function () use ($validator, $action, $original, &$result): void {
				$result = $validator($action, $original);
			});
			if (is_bool($result)) {
				return $result ? null : OWebsocketError::BadRequest;
			}
		} catch (Throwable) {
			// Never expose application exception text or the original JSON.
		} finally {
			self::$validating_json = false;
		}
		OWebsocketLogger::write('error', 'json_validator_failed', 'WebSocket JSON contract validator failed.');
		return OWebsocketError::ServerError;
	}

	/**
	 * Process a websocket message
	 *
	 * @param string $message Received websocket message
	 *
	 * @return void
	 */
	public static function handleMessage(string $message): void {
		$sender_id = self::$current_connection_id;
		$sender = $sender_id === null ? null : (self::$connection_objects[$sender_id] ?? null);
		if ($sender === null || self::$stopping) {
			return;
		}
		$correlation = self::$error_correlation;
		$depth = self::$max_json_depth;
		$json_validator = self::$json_validator;
		$original = null;
		if (self::$strict_json) {
			$analysis = OWebsocketJsonAnalyzer::analyze($message, $depth);
			if ($analysis instanceof OWebsocketJsonAnalysisError) {
				$error = $analysis === OWebsocketJsonAnalysisError::InvalidJson
					? OWebsocketError::InvalidJson : OWebsocketError::BadRequest;
				self::debug('strict_json_rejected', 'Original JSON analysis rejected.');
				// No unambiguous complete tree: do not attempt correlation again.
				self::sendDispatcherError($sender, $error, $message, null, $depth);
				return;
			}
			$original = $analysis;
		}
		$envelope = $original === null
			? OWebsocketMessageEnvelope::parse($message, $depth)
			: OWebsocketMessageEnvelope::parseAnalyzed($message, $depth, $original);
		if ($envelope instanceof OWebsocketError) {
			self::debug('message_rejected', 'Invalid message envelope.');
			self::sendDispatcherError($sender, $envelope, $message, $correlation, $depth, $original);
			return;
		}

		$action = $envelope['action'];
		$data = $envelope['data'];

		$action_definition = OWebsocketAction::get($action);

		if (is_null($action_definition)) {
			self::debug('unknown_action', 'Unknown action received.');
			self::sendDispatcherError($sender, OWebsocketError::UnknownAction, $message, $correlation, $depth, $original);
			return;
		}

		self::debug('action_dispatch', 'Executing WebSocket action.');

		if (self::$current_connection_id !== $sender_id || !self::isRegisteredConnection($sender) || self::$stopping) {
			return;
		}
		$revision = null;
		$validator = self::$validate_method;
		if ($action_definition['protected']) {
			if (!self::validateCurrentConnection()) {
				self::debug('authorization_denied', 'Protected action denied.');
				// Never send the error to a replacement socket or a different context.
				if (self::$current_connection_id === $sender_id && self::isRegisteredConnection($sender)) {
					self::sendDispatcherError($sender, OWebsocketError::Unauthorized, $message, $correlation, $depth, $original);
				}
				return;
			}
			$revision = self::$connections[$sender_id]['revision'];
		}

		if ($original !== null && $json_validator !== null) {
			$contract_revision = self::$connections[$sender_id]['revision'];
			$error = self::validateOriginalJson($json_validator, $action, $original);
			if (self::$stopping || !self::hasCurrentRevision($sender, $contract_revision)
				|| ($revision !== null && self::$validate_method !== $validator)) {
				return;
			}
			if ($error !== null) {
				self::sendDispatcherError($sender, $error, $message, $correlation, $depth, $original);
				return;
			}
		}

		try {
			$request = self::createRequest($data);
			if ($original !== null) {
				self::$original_json ??= new \WeakMap();
				self::$original_json[$request] = $original;
			}
			try {
				$response = self::executeComponent($action_definition['component_class'], $request);
			} finally {
				if ($original !== null) {
					unset(self::$original_json[$request]);
					if (count(self::$original_json) === 0) {
						self::$original_json = null;
					}
				}
			}
			if (!self::isValidJson($response)) {
				OWebsocketLogger::write('error', 'invalid_component_response', 'WebSocket component returned invalid JSON.');
				$response = self::getErrorJson(OWebsocketError::InvalidResponse, $message, $correlation, $depth, $original);
			}
		} catch (Throwable $e) {
			OWebsocketLogger::write('error', 'component_failed', 'Server error while executing WebSocket action.');
			$response = self::getErrorJson(OWebsocketError::ServerError, $message, $correlation, $depth, $original);
		}

		// A synchronous action may close, replace or reassociate its own socket.
		// Do not send a protected reply under a different authorization snapshot.
		// No second validator call is needed for an unchanged synchronous action.
		if (self::$current_connection_id !== $sender_id || !self::isRegisteredConnection($sender)
			|| ($revision !== null && (!self::hasCurrentRevision($sender, $revision)
				|| self::$validate_method !== $validator))) {
			return;
		}
		self::deliver($sender, $response);
	}

	/**
	 * Create a request object from websocket data
	 *
	 * @param array<string, mixed> $data Websocket message data
	 *
	 * @return ORequest Request object
	 */
	public static function createRequest(array $data): ORequest {
		return new ORequest(
			[
				'method' => 'WS',
				'headers' => [],
				'params' => $data
			],
			[]
		);
	}

	/**
	 * Obtain aggregate local state without identifiers, tokens or application data.
	 * Association is not proof of authentication; no validator is called here.
	 * @return array{running:bool,stopping:bool,connections:int,associated_connections:int,users:int,actions:int,timers:int,tcp_connections:int,upgraded_connections:int,awaiting_first_validation:int,channels:int,channel_memberships:int} Current counts.
	 */
	public static function getDiagnostics(): array {
		$associated = 0;
		foreach (self::$connections as $connection) {
			if ($connection['user_id'] !== null) {
				$associated++;
			}
		}
		return [
			'running' => self::isRunning(),
			'stopping' => self::$stopping,
			'connections' => count(self::$connections),
			'associated_connections' => $associated,
			'users' => count(self::$users),
			'actions' => count(OWebsocketAction::getAll()),
			'timers' => self::$timer_registry?->count() ?? 0,
		] + (self::$server?->getAdmissionCounts() ?? [
			'tcp_connections' => 0,
			'upgraded_connections' => 0,
			'awaiting_first_validation' => 0,
		]) + (self::$channel_registry?->counts() ?? ['channels' => 0, 'channel_memberships' => 0]);
	}

	/**
	 * Get debug information from current websocket state
	 *
	 * @return string JSON string with debug information
	 */
	public static function getDebugInfo(): string {
		$debug_connections = [];

		foreach (self::$connections as $connection_id => $connection_data) {
			$debug_connections[$connection_id] = [
				'id' => $connection_data['id'],
				'user_id' => $connection_data['user_id'],
				'is_open' => array_key_exists($connection_id, self::$connection_objects)
			];
		}

		$debug_users = [];
		foreach (self::$users as $user_id => $user) {
			$debug_users[$user_id] = [
				'id' => $user['id'],
				'connections' => $user['connections']
			];
		}

		$debug_info = [
			'current_connection_id' => self::$current_connection_id,
			'connections' => $debug_connections,
			'users' => $debug_users,
			'actions' => OWebsocketAction::getAll()
		];

		return json_encode($debug_info, JSON_PRETTY_PRINT) ?: '{}';
	}

	/**
	 * Execute a component and return its response
	 *
	 * @param string $component_class Component class name
	 *
	 * @param ORequest $request Request object
	 *
	 * @throws RuntimeException If component does not exist or returns invalid data
	 *
	 * @return string Component response
	 */
	private static function executeComponent(string $component_class, ORequest $request): string {
		if (!class_exists($component_class)) {
			throw new RuntimeException(sprintf('Websocket component class not found: %s', $component_class));
		}

		$component = new $component_class();

		if (!method_exists($component, 'render')) {
			throw new RuntimeException(sprintf('Websocket component render method not found: %s', $component_class));
		}

		$response = $component->render($request);

		if (!is_string($response)) {
			throw new RuntimeException(sprintf('Websocket component response must be a string: %s', $component_class));
		}

		return $response;
	}

	/**
	 * Get plugin configuration
	 *
	 * @return array<string, mixed> Plugin configuration
	 */
	private static function getPluginConfig(): array {
		global $core;

		$config = $core->config->getPluginConfig('websocket');

		return is_array($config) ? $config : [];
	}

	/**
	 * Normalize websocket path
	 *
	 * @param string $path Websocket path
	 *
	 * @return string Normalized websocket path
	 */
	private static function normalizePath(string $path): string {
		$path = trim($path);

		if ($path === '') {
			return self::DEFAULT_PATH;
		}

		if ($path[0] !== '/') {
			$path = '/' . $path;
		}

		if (strlen($path) > 1) {
			$path = rtrim($path, '/');
		}

		return $path;
	}

	/**
	 * Reply only to the exact original sender of an early dispatcher error.
	 * @param ConnectionInterface $sender Original transport socket.
	 * @param OWebsocketError $error Native dispatcher error.
	 * @param string $message Original request document.
	 * @param OWebsocketErrorCorrelation|null $correlation Policy captured at dispatch entry.
	 * @param int $depth Original incoming decoder depth.
	 * @param OWebsocketJsonValue|null $original Complete strict JSON view if available.
	 * @return void
	 */
	private static function sendDispatcherError(ConnectionInterface $sender, OWebsocketError $error, string $message, ?OWebsocketErrorCorrelation $correlation, int $depth, ?OWebsocketJsonValue $original = null): void {
		if (self::$stopping || self::$current_connection_id !== $sender->resourceId || !self::isRegisteredConnection($sender)) {
			return;
		}
		self::deliver($sender, self::getErrorJson($error, $message, $correlation, $depth, $original));
	}

	/**
	 * Generate a native error, adding only an explicitly enabled, validated request ID.
	 * The ordinary successful-response path never invokes the correlation analyzer.
	 * @param OWebsocketError $error Native dispatcher error.
	 * @param string $message Original request document.
	 * @param OWebsocketErrorCorrelation|null $correlation Policy captured at dispatch entry.
	 * @param int $depth Original incoming decoder depth.
	 * @param OWebsocketJsonValue|null $original Complete strict JSON view if available.
	 * @return string JSON error response.
	 */
	private static function getErrorJson(OWebsocketError $error, string $message, ?OWebsocketErrorCorrelation $correlation, int $depth, ?OWebsocketJsonValue $original = null): string {
		$data = ['status' => 'error', 'error' => $error->value];
		if ($correlation !== null && $error !== OWebsocketError::InvalidJson) {
			$request_id = $original === null ? $correlation->extract($message, $depth) : $correlation->extractFromValue($original);
			if ($request_id !== null) {
				$data['meta'] = ['requestId' => $request_id];
			}
		}
		return json_encode($data, JSON_UNESCAPED_UNICODE) ?: '{"status":"error","error":"server_error"}';
	}

	/**
	 * Report a sanitized debug event only when debugging is enabled.
	 * @internal Plugin transport diagnostic API.
	 * @param string $event Stable event code.
	 * @param string $message Safe diagnostic message.
	 * @return void
	 */
	public static function debug(string $event, string $message): void {
		if (self::$debug) {
			OWebsocketLogger::write('debug', $event, $message);
		}
	}
}
