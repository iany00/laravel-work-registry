<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;

/**
 * @internal
 */
final readonly class Cancellation
{
    public function __construct(
        public bool $runMissing,
        /** True only for the first cancel() call. */
        public bool $cancelledNow,
        /** Set when cancelling drained the run immediately (nothing was in flight). */
        public ?RunStatus $finalStatus = null,
        public ?RunState $finalState = null,
    ) {}

    public static function fromScript(mixed $result): self
    {
        [$code, $status] = Reply::pair($result);
        $hash = Reply::hash($result);

        return new self(
            $code === -1,
            $code === 1,
            $status === '' ? null : RunStatus::from($status),
            $hash === null ? null : RunState::fromHash($hash),
        );
    }
}
