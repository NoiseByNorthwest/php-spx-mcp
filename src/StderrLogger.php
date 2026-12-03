<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;

/**
 * Stdout carries the MCP protocol on stdio transports, so log output must go to
 * STDERR instead. Debug messages are dropped unless enabled: the MCP library logs
 * every message and response in full at this level.
 */
final class StderrLogger extends AbstractLogger
{
    /** @var resource */
    private $stream;

    /**
     * @param resource|null $stream defaults to STDERR
     */
    public function __construct(private readonly bool $debug = false, $stream = null)
    {
        $this->stream = $stream ?? STDERR;
    }

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($level === LogLevel::DEBUG && !$this->debug) {
            return;
        }

        $levelStr = is_string($level) || $level instanceof Stringable ? (string) $level : 'unknown';
        $line = sprintf('[%s] %s', strtoupper($levelStr), (string) $message);
        if ($context !== []) {
            $encoded = json_encode(
                array_map(self::formatContextValue(...), $context),
                JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
            $line .= ' ' . ($encoded !== false ? $encoded : '<unencodable context>');
        }

        fwrite($this->stream, $line . "\n");
    }

    /**
     * json_encode() renders a Throwable as {} since it has no public property.
     */
    private static function formatContextValue(mixed $value): mixed
    {
        if (!$value instanceof Throwable) {
            return $value;
        }

        $formatted = [
            'class'   => $value::class,
            'message' => $value->getMessage(),
            'file'    => $value->getFile() . ':' . $value->getLine(),
            'trace'   => $value->getTraceAsString(),
        ];
        if ($value->getPrevious() !== null) {
            $formatted['previous'] = self::formatContextValue($value->getPrevious());
        }

        return $formatted;
    }
}
