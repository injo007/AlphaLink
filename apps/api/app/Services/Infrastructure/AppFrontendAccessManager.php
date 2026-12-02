<?php

namespace App\Services\Infrastructure;

use Illuminate\Support\Facades\Process;

class AppFrontendAccessManager
{
    public const DIRECT = 'direct';

    public const PROXY_REQUIRED = 'required';

    public function status(): string
    {
        return $this->run('status');
    }

    public function setProxyRequired(bool $required): string
    {
        $status = $this->run($required ? 'require-proxy' : 'allow-direct');
        $expected = $required ? self::PROXY_REQUIRED : self::DIRECT;

        if ($status !== $expected) {
            throw new AppFrontendAccessException('The server returned an unexpected app access state.');
        }

        return $status;
    }

    private function run(string $action): string
    {
        $helper = (string) config('infrastructure.app_access.helper_path');
        if ($helper === '' || ! str_starts_with($helper, '/')) {
            throw new AppFrontendAccessException('The app access helper is not configured.');
        }

        $command = [$helper, $action];
        if ((bool) config('infrastructure.app_access.use_sudo', true)) {
            array_unshift($command, '/usr/bin/sudo', '-n');
        }

        $result = Process::timeout(15)->run($command);
        if (! $result->successful()) {
            throw new AppFrontendAccessException('The server could not update the app access rule.');
        }

        $status = trim($result->output());
        if (! in_array($status, [self::DIRECT, self::PROXY_REQUIRED], true)) {
            throw new AppFrontendAccessException('The server returned an unknown app access state.');
        }

        return $status;
    }
}
