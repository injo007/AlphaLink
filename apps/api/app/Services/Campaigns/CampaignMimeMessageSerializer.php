<?php

namespace App\Services\Campaigns;

use Symfony\Component\Mime\RawMessage;

class CampaignMimeMessageSerializer
{
    public function serialize(string $header, string $body): RawMessage
    {
        $header = $this->canonicalLineEndings($header);
        $headerLines = array_values(array_filter(
            explode("\r\n", trim($header, "\r\n")),
            static fn (string $line): bool => trim($line) !== '',
        ));
        $header = implode("\r\n", $headerLines);
        $body = $this->normalizeMultipartBody($header, $this->canonicalLineEndings($body));

        return new RawMessage($header."\r\n\r\n".$body);
    }

    private function normalizeMultipartBody(string $header, string $body): string
    {
        if (preg_match('/^Content-Type\s*:\s*multipart\/[a-z0-9.+-]+\s*;[^\r\n]*\bboundary\s*=\s*(?:"([^"]+)"|\'([^\']+)\'|([^;\s]+))/im', $header, $matches) !== 1) {
            return $body;
        }

        $boundary = $matches[1] !== '' ? $matches[1] : ($matches[2] !== '' ? $matches[2] : $matches[3]);
        $lines = explode("\r\n", $body);
        $normalized = [];
        $lineCount = count($lines);

        for ($index = 0; $index < $lineCount; $index++) {
            $line = $lines[$index];
            $delimiter = $this->multipartDelimiter($line, $boundary);
            if ($delimiter === null) {
                $normalized[] = $line;

                continue;
            }

            $normalized[] = $delimiter['line'];
            if ($delimiter['closing']) {
                continue;
            }

            $partLines = [];
            $index++;
            while ($index < $lineCount && $this->multipartDelimiter($lines[$index], $boundary) === null) {
                $partLines[] = $lines[$index];
                $index++;
            }
            $index--;
            array_push($normalized, ...$this->normalizeMultipartPart($partLines));
        }

        return implode("\r\n", $normalized);
    }

    /** @param list<string> $lines @return list<string> */
    private function normalizeMultipartPart(array $lines): array
    {
        $start = 0;
        $count = count($lines);
        while ($start < $count && trim($lines[$start]) === '') {
            $start++;
        }

        $headers = [];
        $index = $start;
        while ($index < $count) {
            if ($this->isMimePartHeader($lines[$index])) {
                $headers[] = $lines[$index];
                $index++;

                continue;
            }

            if (trim($lines[$index]) === '') {
                $nextHeader = $index + 1;
                while ($nextHeader < $count && trim($lines[$nextHeader]) === '') {
                    $nextHeader++;
                }

                if ($nextHeader < $count && $this->isMimePartHeader($lines[$nextHeader])) {
                    $index = $nextHeader;

                    continue;
                }

                if ($headers !== []) {
                    return [...$headers, '', ...array_slice($lines, $nextHeader)];
                }

                break;
            }

            if (preg_match('/^[ \t]+\S/', $lines[$index]) === 1 && $headers !== []) {
                $headers[] = $lines[$index];
                $index++;

                continue;
            }

            if ($headers !== []) {
                return [...$headers, '', ...array_slice($lines, $index)];
            }

            break;
        }

        if ($headers !== []) {
            return [...$headers, '', ...array_slice($lines, $index)];
        }

        return array_slice($lines, $start);
    }

    private function isMimePartHeader(string $line): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+\s*:/', $line) === 1;
    }

    /** @return array{line: string, closing: bool}|null */
    private function multipartDelimiter(string $line, string $boundary): ?array
    {
        $trimmed = rtrim($line, " \t");
        foreach ([
            ['--'.$boundary.'--', true, true],
            ['--'.$boundary, false, true],
            [$boundary.'--', true, false],
            [$boundary, false, false],
        ] as [$candidate, $closing, $alreadyPrefixed]) {
            if ($trimmed === $candidate) {
                return [
                    'line' => $alreadyPrefixed ? $candidate : '--'.$candidate,
                    'closing' => $closing,
                ];
            }
        }

        return null;
    }

    private function canonicalLineEndings(string $value): string
    {
        return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $value));
    }
}
