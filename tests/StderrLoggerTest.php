<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp\Tests;

use LogicException;
use NoiseByNorthwest\SpxMcp\StderrLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StderrLoggerTest extends TestCase
{
    public function testThrowableInContextIsFormatted(): void
    {
        $previous = new LogicException('root cause');
        $exception = new RuntimeException('boom', 0, $previous);

        $line = self::captureLog(static function ($stream) use ($exception): void {
            (new StderrLogger(false, $stream))->error(
                'Tool execution failed.',
                ['tool' => 't', 'exception' => $exception],
            );
        });

        $prefix = '[ERROR] Tool execution failed. ';
        self::assertStringStartsWith($prefix, $line);
        $context = json_decode(substr($line, strlen($prefix)), true, flags: JSON_THROW_ON_ERROR);

        self::assertEquals(
            [
                'tool' => 't',
                'exception' => [
                    'class' => RuntimeException::class,
                    'message' => 'boom',
                    'file' => __FILE__ . ':' . $exception->getLine(),
                    'trace' => $exception->getTraceAsString(),
                    'previous' => [
                        'class' => LogicException::class,
                        'message' => 'root cause',
                        'file' => __FILE__ . ':' . $previous->getLine(),
                        'trace' => $previous->getTraceAsString(),
                    ],
                ],
            ],
            $context,
        );
    }

    public function testDebugIsDroppedUnlessEnabled(): void
    {
        self::assertSame('', self::captureLog(static function ($stream): void {
            (new StderrLogger(false, $stream))->debug('hidden');
        }));
        self::assertSame("[DEBUG] shown\n", self::captureLog(static function ($stream): void {
            (new StderrLogger(true, $stream))->debug('shown');
        }));
    }

    /**
     * @param callable(resource): void $write
     */
    private static function captureLog(callable $write): string
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $write($stream);
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
