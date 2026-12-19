<?php

declare(strict_types=1);

namespace Restate\Testing\Internal;

use Restate\Testing\TestEnvironmentException;

/**
 * Port allocation, readiness checks and container commands shared by Restate and its endpoints.
 *
 * @internal
 */
final class Startup
{
    /**
     * How often a port is chosen again when something else took it between choosing and binding it (the harness
     * picks free ports itself, so that they survive restarts).
     */
    public const int PORT_ATTEMPTS = 5;

    /** What `docker`, `podman` and `php -S` report when the port they should listen on is taken. */
    public const string PORT_TAKEN = '/address already in use|port is already allocated/i';

    public static function freePort(string $bindAddress): int
    {
        [$port] = self::freePorts($bindAddress, 1) + [0];

        return $port;
    }

    /**
     * Distinct ports that are free on the address right now (all held open together while choosing, so they differ).
     * The caller must cope with another process taking one before it binds it.
     *
     * @return list<int>
     */
    public static function freePorts(string $bindAddress, int $count): array
    {
        $sockets = [];
        $ports = [];
        try {
            for ($i = 0; $i < max(1, $count); $i++) {
                $socket = @stream_socket_server('tcp://' . Commands::host($bindAddress) . ':0', $errorCode, $errorMessage);
                if ($socket === false) {
                    throw new TestEnvironmentException("Cannot listen on {$bindAddress}: {$errorMessage}");
                }
                $sockets[] = $socket;
                $name = (string) stream_socket_get_name($socket, false);
                $ports[] = (int) substr($name, (int) strrpos($name, ':') + 1);
            }
        } finally {
            foreach ($sockets as $socket) {
                fclose($socket);
            }
        }

        return $ports;
    }

    /** @param \Closure(): bool $ready */
    public static function waitUntil(string $condition, float $deadline, \Closure $ready, ?Process $watch, string $what): void
    {
        while (true) {
            if ($watch !== null && !$watch->isRunning()) {
                throw new TestEnvironmentException("The {$what} exited while waiting until {$condition}.");
            }
            if ($ready()) {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new TestEnvironmentException(sprintf('Timed out waiting until %s.', $condition));
            }
            usleep(100_000);
        }
    }

    /** @param list<string> $command */
    public static function containerCommand(array $command, string $what): void
    {
        [$exitCode, $stdout, $stderr] = Process::run($command);
        if ($exitCode !== 0) {
            throw new TestEnvironmentException(sprintf("Could not %s: `%s` failed (exit %d):\n%s", $what, implode(' ', $command), $exitCode, trim($stdout . $stderr)));
        }
    }
}
