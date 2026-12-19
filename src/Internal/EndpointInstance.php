<?php

declare(strict_types=1);

namespace Restate\Testing\Internal;

use Restate\Testing\EndpointContainer;
use Restate\Testing\EndpointHandle;
use Restate\Testing\ExternalEndpoint;
use Restate\Testing\ExternalRestate;
use Restate\Testing\PhpCliServer;
use Restate\Testing\RestateContainer;
use Restate\Testing\RestateProcess;
use Restate\Testing\RestateTestEnvironment;
use Restate\Testing\TestEnvironmentException;

/**
 * One endpoint's process, port and log, owned by its environment.
 *
 * @internal
 */
final class EndpointInstance implements EndpointHandle
{
    private readonly string $bindAddress;

    private readonly string $logPath;

    private ?Process $process = null;

    private ?int $port = null;

    /** Where the endpoint log was when the endpoint was last started. */
    private int $launchOffset = 0;

    private bool $preflighted = false;

    private ?string $container = null;

    public function __construct(
        private readonly RestateTestEnvironment $environment,
        private readonly PhpCliServer|EndpointContainer|ExternalEndpoint $endpoint,
        private readonly RestateContainer|RestateProcess|ExternalRestate $restate,
        string $logPath,
    ) {
        $this->logPath = $endpoint instanceof ExternalEndpoint ? ($endpoint->logFile ?? $logPath) : $logPath;
        $address = ($endpoint instanceof ExternalEndpoint ? null : $endpoint->bindAddress) ?? getenv('RESTATE_PHP_TEST_BIND');
        $local = $restate instanceof RestateProcess
            || ($restate instanceof ExternalRestate && in_array($restate->testHost, ['127.0.0.1', 'localhost', '[::1]'], true));
        $this->bindAddress = is_string($address) && $address !== '' ? $address : ($local ? '127.0.0.1' : '0.0.0.0');
    }

    public function boot(float $deadline): void
    {
        if (!$this->endpoint instanceof ExternalEndpoint) {
            $this->port = Startup::freePort($this->bindAddress);
            $this->launch();
        }
        $this->waitUntilHealthy($deadline, movePortIfTaken: true);
    }

    public function waitUntilReady(float $deadline): void
    {
        if ($this->process !== null || $this->endpoint instanceof ExternalEndpoint) {
            $this->waitUntilHealthy($deadline);
        }
    }

    public function close(): void
    {
        $this->port = null;
        try {
            if ($this->container !== null) {
                Process::run(Commands::removeContainer($this->environment->containerRuntime(), $this->container));
                $this->container = null;
            }
        } finally {
            $this->process?->stop();
            $this->process = null;
        }
    }

    #[\Override]
    public function url(): string
    {
        if ($this->endpoint instanceof ExternalEndpoint) {
            return $this->endpoint->url;
        }

        return 'http://' . Commands::reachableHost($this->bindAddress) . ':' . $this->port() . $this->endpoint->path;
    }

    #[\Override]
    public function port(): int
    {
        if ($this->endpoint instanceof ExternalEndpoint) {
            return $this->endpoint->port();
        }

        return $this->port ?? throw new TestEnvironmentException('The endpoint is not running.');
    }

    #[\Override]
    public function isRunning(): bool
    {
        if ($this->endpoint instanceof ExternalEndpoint) {
            return Http::isOk('GET', $this->url() . '/health');
        }

        return $this->process?->isRunning() ?? false;
    }

    #[\Override]
    public function containerName(): ?string
    {
        return $this->container;
    }

    #[\Override]
    public function register(string $path = ''): string
    {
        if ($this->endpoint instanceof ExternalEndpoint) {
            return $this->environment->registerDeployment($this->endpoint->uriForRestate() . $path, http2: $this->endpoint->http2);
        }

        // A Restate process reaches the endpoint where it listens (loopback by default); a container, through the host.
        $host = $this->restate instanceof RestateProcess ? Commands::reachableHost($this->bindAddress) : $this->environment->testHostForRestate();

        return $this->environment->registerDeployment(
            'http://' . $host . ':' . $this->port() . $this->endpoint->path . $path,
            http2: $this->endpoint instanceof EndpointContainer && $this->endpoint->http2,
        );
    }

    #[\Override]
    public function kill(): void
    {
        $this->requireOwned('cannot be killed');
        if ($this->container !== null) {
            Process::run(Commands::signalContainer($this->environment->containerRuntime(), $this->container, 9));
        }
        $this->discard();
    }

    #[\Override]
    public function start(?float $timeoutSeconds = null): void
    {
        $this->requireOwned('cannot be started');
        if ($this->port === null) {
            throw new TestEnvironmentException('The environment is not running.');
        }
        if ($this->isRunning()) {
            throw new TestEnvironmentException('The endpoint is already running.');
        }
        $this->discard();

        $deadline = microtime(true) + ($timeoutSeconds ?? $this->restate->startupTimeoutSeconds);
        $this->launch();
        $this->waitUntilHealthy($deadline, movePortIfTaken: false);
    }

    #[\Override]
    public function restart(bool $graceful = false, int $stopTimeoutSeconds = 10, ?float $timeoutSeconds = null): void
    {
        $this->requireOwned('cannot be restarted');
        if ($graceful) {
            if ($this->container !== null) {
                Process::run(Commands::stopContainer($this->environment->containerRuntime(), $this->container, $stopTimeoutSeconds));
            }
            $this->process?->stop($stopTimeoutSeconds);
            $this->discard();
        } else {
            $this->kill();
        }
        $this->start($timeoutSeconds);
    }

    #[\Override]
    public function signal(int $signal): void
    {
        $this->requireOwned('cannot be signalled');
        if ($this->container !== null) {
            Startup::containerCommand(Commands::signalContainer($this->environment->containerRuntime(), $this->container, $signal), "send signal {$signal} to the endpoint container");

            return;
        }

        ($this->process ?? throw new TestEnvironmentException('The endpoint is not running.'))->signal($signal);
    }

    #[\Override]
    public function logSize(): int
    {
        clearstatcache(true, $this->logPath);

        return is_file($this->logPath) ? (int) filesize($this->logPath) : 0;
    }

    #[\Override]
    public function log(int $offset = 0): string
    {
        return is_file($this->logPath) ? (string) @file_get_contents($this->logPath, offset: $offset) : '';
    }

    private function launch(): void
    {
        $this->launchOffset = $this->logSize();
        match (true) {
            $this->endpoint instanceof PhpCliServer => $this->startPhpCliServer($this->endpoint),
            $this->endpoint instanceof EndpointContainer => $this->startEndpointContainer($this->endpoint),
            default => throw new \LogicException('The harness does not start an external endpoint.'),
        };
    }

    /** Forget the endpoint process after killing whatever is left of it, and remove its container. */
    private function discard(): void
    {
        $this->process?->kill();
        $this->process = null;

        if ($this->container !== null) {
            Process::run(Commands::removeContainer($this->environment->containerRuntime(), $this->container));
            $this->container = null;
        }
    }

    private function startPhpCliServer(PhpCliServer $server): void
    {
        $php = $server->phpBinary ?? PHP_BINARY;
        $extension = ExtensionLocator::locate($server->extensionPath, ExtensionLocator::fromEnvironment(), self::projectRoot());
        $environment = [...$server->environment, 'PHP_CLI_SERVER_WORKERS' => (string) $server->workers];
        if (!$this->preflighted) {
            $this->preflight($php, $extension, $server, $environment);
            $this->preflighted = true;
        }

        $this->process = Process::start(
            Commands::phpCliServer($server, $php, $extension, $this->bindAddress, $this->port()),
            $this->logPath,
            $environment,
            $server->workingDirectory,
        );
    }

    /**
     * Build an endpoint in a throwaway process with the server's PHP, extension and ini settings, so that an
     * extension that does not load, or does not match this package, fails here with its own message.
     *
     * @param array<string, string> $environment
     */
    private function preflight(string $php, ?string $extension, PhpCliServer $server, array $environment): void
    {
        $autoloader = self::composerAutoloader();
        $code = $autoloader !== null
            ? sprintf('require %s; \Restate\Endpoint::builder()->build();', var_export($autoloader, true))
            : sprintf('if (!extension_loaded(%s)) { fwrite(STDERR, "The Restate PHP extension is not loaded.\n"); exit(1); }', var_export(ExtensionLocator::MODULE_NAME, true));

        $command = Commands::php($server, $php, $extension);
        [$exitCode, $stdout, $stderr] = Process::run([...$command, '-r', $code], $environment, $server->workingDirectory);
        if ($exitCode !== 0) {
            throw new TestEnvironmentException(sprintf(
                "The Restate PHP extension does not load in `%s`:\n%s\nInstall it for %s with PIE (`pie install restate/ext-restate`), "
                . 'which also enables it in its php.ini, or point the harness at a module with PhpCliServer::withExtension() or %s.',
                implode(' ', $command),
                trim($stdout . $stderr),
                $php,
                ExtensionLocator::ENVIRONMENT_VARIABLE,
            ));
        }
    }

    private function startEndpointContainer(EndpointContainer $container): void
    {
        // A new name for every start: the runtime may still be removing the previous container (`--rm`).
        $this->container = 'restate-php-test-endpoint-' . bin2hex(random_bytes(4));
        $this->process = Process::start(
            Commands::endpointContainer($this->environment->containerRuntime(), $container, $this->container, $this->bindAddress, $this->port()),
            $this->logPath,
        );
    }

    /**
     * Wait for the endpoint's `/health`. An endpoint that exits because its port is taken is started again: on a new
     * port before it is registered (`$movePortIfTaken`), else on the same one once it is free.
     */
    private function waitUntilHealthy(float $deadline, bool $movePortIfTaken = false): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $url = $this->url() . '/health';
                Startup::waitUntil("the endpoint is healthy at {$url}", $deadline, static fn (): bool => Http::isOk('GET', $url), $this->process, 'endpoint');

                return;
            } catch (TestEnvironmentException $exception) {
                if ($this->endpoint instanceof ExternalEndpoint) {
                    throw $exception;
                }
                $portTaken = !$this->isRunning() && preg_match(Startup::PORT_TAKEN, $this->log($this->launchOffset)) === 1;
                if (!$portTaken || $attempt >= Startup::PORT_ATTEMPTS || microtime(true) >= $deadline) {
                    throw $exception;
                }
            }

            $this->discard();
            if ($movePortIfTaken) {
                $this->port = Startup::freePort($this->bindAddress);
            } else {
                usleep(500_000);
            }
            $this->launch();
        }
    }

    private function requireOwned(string $what): void
    {
        if ($this->endpoint instanceof ExternalEndpoint) {
            throw new TestEnvironmentException(sprintf(
                'The endpoint at %s runs outside the harness (ExternalEndpoint) and %s by it: run the test with an endpoint the harness serves (PhpCliServer, EndpointContainer).',
                $this->endpoint->url,
                $what,
            ));
        }
    }

    /** vendor/autoload.php of the project the SDK is installed in. */
    private static function composerAutoloader(): ?string
    {
        if (!class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            return null;
        }

        $file = new \ReflectionClass(\Composer\Autoload\ClassLoader::class)->getFileName();
        $autoloader = is_string($file) ? dirname($file, 2) . '/autoload.php' : null;

        return $autoloader !== null && is_file($autoloader) ? $autoloader : null;
    }

    /** The root of the project the SDK is installed in: the directory holding vendor/. */
    private static function projectRoot(): ?string
    {
        $autoloader = self::composerAutoloader();

        return $autoloader === null ? null : dirname($autoloader, 2);
    }
}
