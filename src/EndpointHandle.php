<?php

declare(strict_types=1);

namespace Restate\Testing;

/**
 * One listener in a {@see RestateTestEnvironment}. Its address and log survive restarts.
 * An {@see ExternalEndpoint} can be inspected, but refuses all lifecycle operations.
 */
interface EndpointHandle
{
    /** The URL the test process reaches, including the configured path. */
    public function url(): string;

    public function port(): int;

    /** The runtime's container name, or null unless the harness runs this endpoint in a container. */
    public function containerName(): ?string;

    /** Whether the process runs, or an external endpoint answers `/health`. */
    public function isRunning(): bool;

    /** Register another path below this endpoint's configured path and return its deployment id. */
    public function register(string $path = ''): string;

    /** Size in bytes for reading just the next part of the log with {@see log()}. */
    public function logSize(): int;

    public function log(int $offset = 0): string;

    /** SIGKILL the listener and its workers. */
    public function kill(): void;

    /** Start again on the registered port and wait for health, without registering again. */
    public function start(?float $timeoutSeconds = null): void;

    /** Kill (or gracefully stop) this listener and start it again. */
    public function restart(bool $graceful = false, int $stopTimeoutSeconds = 10, ?float $timeoutSeconds = null): void;

    /** Signal the `php -S` server or container's main process. */
    public function signal(int $signal): void;
}
