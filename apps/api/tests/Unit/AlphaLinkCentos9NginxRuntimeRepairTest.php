<?php

namespace Tests\Unit;

use App\Services\Infrastructure\AlphaLinkCentos9NginxRuntimeRepair;
use PHPUnit\Framework\TestCase;

class AlphaLinkCentos9NginxRuntimeRepairTest extends TestCase
{
    public function test_repair_command_reinstalls_nginx_core_and_filesystem_when_present(): void
    {
        $command = (new AlphaLinkCentos9NginxRuntimeRepair)->command();

        $this->assertStringContainsString('nginx-core', $command);
        $this->assertStringContainsString('nginx-filesystem', $command);
        $this->assertStringContainsString('dnf -y reinstall $reinstall_pkgs', $command);
    }

    public function test_formats_structured_nginx_diagnostics_into_failure_message(): void
    {
        $repair = new AlphaLinkCentos9NginxRuntimeRepair;
        $output = implode("\n", [
            'ALPHALINK_NGINX_DIAG_RPM=package nginx is not installed',
            'ALPHALINK_NGINX_DIAG_FILES=mime.types:missing,nginx.conf:missing',
            "ALPHALINK_NGINX_DIAG_DNF=Error: Failed to download metadata for repo 'appstream'",
            'ALPHALINK_NGINX_RUNTIME_MISSING',
        ]);

        $message = $repair->formatFailureMessage(
            'Nginx package configuration could not be restored before PMTA monitor setup.',
            $output,
        );

        $this->assertSame(
            "Nginx package configuration could not be restored before PMTA monitor setup. [rpm: package nginx is not installed; files: mime.types:missing,nginx.conf:missing; dnf: Error: Failed to download metadata for repo 'appstream']",
            $message,
        );
    }

    public function test_formats_service_restart_diagnostics_and_handles_empty_output(): void
    {
        $repair = new AlphaLinkCentos9NginxRuntimeRepair;

        $this->assertSame(
            'Nginx failed configuration test or failed to restart during PMTA monitor setup. [nginx: nginx: [emerg] bind() to 0.0.0.0:8080 failed (98: Address already in use)]',
            $repair->formatFailureMessage(
                'Nginx failed configuration test or failed to restart during PMTA monitor setup.',
                "ALPHALINK_NGINX_DIAG_SVC=nginx: [emerg] bind() to 0.0.0.0:8080 failed (98: Address already in use)\nALPHALINK_NGINX_SERVICE_FAILED",
            ),
        );

        $this->assertSame(
            'Nginx package configuration could not be restored before PMTA monitor setup. [No SSH command output received.]',
            $repair->formatFailureMessage(
                'Nginx package configuration could not be restored before PMTA monitor setup.',
                '',
            ),
        );
    }
}
