<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;
use React\EventLoop\Loop;

/** Test-only action scheduling an unsolicited event to its authenticated user. */
final class TimerProbeComponent {
    public static int $startup_runs = 0;
    public static ?int $stop_timer_id = null;

    /**
     * Schedule a notification, returning an acknowledgement immediately.
     * @param ORequest $request Incoming request.
     * @return string JSON acknowledgement.
     */
    public function render(ORequest $request): string {
        if ($request->getParam('shutdown') === true) {
            self::$stop_timer_id = OWebsocket::addPeriodicTimer(60.0, static function (): void {});
            OWebsocket::addTimer(0.1, static function (): void {
                if (!OWebsocket::isRunning() || !OWebsocket::stop() || OWebsocket::stop()) {
                    throw new \RuntimeException('Unexpected public shutdown state.');
                }
                fwrite(STDOUT, "FIXTURE_STOP_REQUESTED\n");
            });
            return '{"status":"ok"}';
        }
        if ($request->getParam('stop') === true) {
            // Keep a timer outstanding when the fixture stops the shared loop.
            self::$stop_timer_id = OWebsocket::addPeriodicTimer(60.0, static function (): void {});
            OWebsocket::addTimer(0.1, static function (): void {
                // Public graceful stop is not part of this block yet.
                Loop::get()->stop();
            });
            return '{"status":"ok"}';
        }
        $user_id = OWebsocket::getUserData()['id'];
        OWebsocket::addTimer(0.05, static function () use ($user_id): void {
            OWebsocket::sendToUser($user_id, json_encode([
                'event' => 'fixture-timer',
                'context' => OWebsocket::getCurrentConnectionId(),
                'startupRuns' => self::$startup_runs
            ], JSON_THROW_ON_ERROR));
        });
        return '{"status":"ok"}';
    }
}
