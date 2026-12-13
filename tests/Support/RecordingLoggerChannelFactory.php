<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Support;

use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

final class RecordingLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    /** @var list<array{channel: string, level: string, message: string, context: array<string, mixed>, ambient: array<string, string|int|float|bool>}> */
    public array $entries = [];

    public function __construct(
        private readonly LogContextStoreInterface $logContext,
    ) {}

    public function channel(string $channel): LoggerInterface
    {
        return new class ($channel, $this->logContext, $this) extends AbstractLogger {
            public function __construct(
                private readonly string $channel,
                private readonly LogContextStoreInterface $logContext,
                private readonly RecordingLoggerChannelFactory $factory,
            ) {}

            /**
             * @param mixed $level
             * @param array<mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                /** @var array<string, mixed> $typedContext */
                $typedContext = $context;
                $this->factory->record(
                    channel: $this->channel,
                    level: is_string($level) ? $level : '',
                    message: (string) $message,
                    context: $typedContext,
                    ambient: $this->logContext->all(),
                );
            }
        };
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, string|int|float|bool> $ambient
     */
    public function record(
        string $channel,
        string $level,
        string $message,
        array $context,
        array $ambient,
    ): void {
        $this->entries[] = [
            'channel' => $channel,
            'level' => $level,
            'message' => $message,
            'context' => $context,
            'ambient' => $ambient,
        ];
    }

    public function reset(): void
    {
        $this->entries = [];
    }
}
