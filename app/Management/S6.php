<?php

namespace App\Management;


use Illuminate\Support\Collection;

class S6
{
    private string $s6CommandPath = '/command';
    private string $serviceBasePath = '/run/service';

    /**
     * Start a service
     */
    public function start(string $serviceName): bool
    {
        $result = $this->executeCommand("s6-rc -u change {$serviceName}");
        // s6-rc still counts a service that ended itself for good (exit 125,
        // see localkit-homeassistant/finish) as up and leaves it alone.
        $up = $this->executeCommand("s6-svc -u {$this->serviceBasePath}/{$serviceName}");

        return $result['exit_code'] === 0 && $up['exit_code'] === 0;
    }

    /**
     * Stop a service
     */
    public function stop(string $serviceName): bool
    {
        $result = $this->executeCommand("s6-rc -d change {$serviceName}");
        return $result['exit_code'] === 0;
    }

    /**
     * Restart a service
     */
    public function restart(string $serviceName): bool
    {
        $result = $this->executeCommand("s6-svc -r {$this->serviceBasePath}/{$serviceName}");
        return $result['exit_code'] === 0;
    }

    /**
     * Restart a running service, or start it when it is down.
     */
    public function restartOrStart(string $serviceName): bool
    {
        return $this->isRunning($serviceName)
            ? $this->restart($serviceName)
            : $this->start($serviceName);
    }

    /**
     * Kill a service (force stop)
     */
    public function kill(string $serviceName): bool
    {
        $result = $this->executeCommand("s6-svc -k {$this->serviceBasePath}/{$serviceName}");
        return $result['exit_code'] === 0;
    }

    /**
     * Send SIGHUP to service
     */
    public function reload(string $serviceName): bool
    {
        $result = $this->executeCommand("s6-svc -1 {$this->serviceBasePath}/{$serviceName}");
        return $result['exit_code'] === 0;
    }

    /**
     * Get service status
     */
    public function status(string $serviceName): array
    {
        $result = $this->executeCommand("s6-svstat {$this->serviceBasePath}/{$serviceName}");

        if ($result['exit_code'] !== 0) {
            return [
                'running' => false,
                'error' => $result['output'],
            ];
        }

        $output = $result['output'];
        $isRunning = str_starts_with($output, 'up');

        // Parse output like: "up (pid 123) 456 seconds"
        preg_match('/up \(pid (\d+)\) (\d+) seconds/', $output, $matches);

        return [
            'running' => $isRunning,
            'pid' => $matches[1] ?? null,
            'uptime_seconds' => $matches[2] ?? null,
            'raw_output' => $output,
        ];
    }

    /**
     * Check if service is running
     */
    public function isRunning(string $serviceName): bool
    {
        $status = $this->status($serviceName);
        return $status['running'] ?? false;
    }

    /**
     * List all services
     */
    public function allServices(): Collection
    {
        $result = $this->executeCommand("s6-rc -a list");

        if ($result['exit_code'] !== 0) {
            return [];
        }

        return collect(array_filter(explode("\n", trim($result['output']))));
    }

    /**
     * List all running services
     */
    public function listRunningServices(): array
    {
        $services = $this->allServices();
        $running = [];

        foreach ($services as $service) {
            if ($this->isRunning($service)) {
                $running[] = $service;
            }
        }

        return $running;
    }

    /**
     * Last lines a service wrote, as kept by its s6-log consumer
     * (s6/services/<service>-log). Null when the service has no log yet.
     */
    public function getLogs(string $serviceName, int $lines = 200): ?string
    {
        // Only plain service names - this ends up in a filesystem path.
        if (! preg_match('/^[a-z0-9-]+$/', $serviceName)) {
            return null;
        }

        $logPath = storage_path("logs/services/{$serviceName}/current");

        if (! is_readable($logPath)) {
            return null;
        }

        $file = new \SplFileObject($logPath);
        $file->seek(PHP_INT_MAX);
        $last = $file->key();

        $output = [];
        for ($file->seek(max(0, $last - $lines)); ! $file->eof(); $file->next()) {
            $output[] = rtrim($file->current(), "\n");
        }

        // Strip terminal colour codes from artisan output.
        return preg_replace('/\e\[[0-9;]*m/', '', trim(implode("\n", $output)));
    }

    /**
     * Execute s6 command
     */
    private function executeCommand(string $command): array
    {
        // Add full path to s6 commands if needed
        if (!str_starts_with($command, '/')) {
            $command = "{$this->s6CommandPath}/{$command}";
        }

        $output = [];
        $exitCode = 0;

        exec($command . ' 2>&1', $output, $exitCode);

        return [
            'output' => implode("\n", $output),
            'exit_code' => $exitCode,
        ];
    }

    /**
     * Set custom s6 command path
     */
    public function setCommandPath(string $path): self
    {
        $this->s6CommandPath = rtrim($path, '/');
        return $this;
    }

    /**
     * Set custom service base path
     */
    public function setServiceBasePath(string $path): self
    {
        $this->serviceBasePath = rtrim($path, '/');
        return $this;
    }
}
