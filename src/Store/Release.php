<?php

declare(strict_types=1);

namespace Iany00\WorkRegistry\Store;

use Iany00\WorkRegistry\RunState;
use Iany00\WorkRegistry\RunStatus;

/**
 * @internal
 */
final readonly class Release
{
    public function __construct(
        /** False when the unit was not pending (duplicate event, unknown unit, expired run). */
        public bool $released,
        /** Set for exactly one release per run: the one that drained it. */
        public ?RunStatus $finalStatus = null,
        /** The run as it was when it finished, read in the same atomic step. */
        public ?RunState $finalState = null,
        /** The serialized callback the run owes for its final status, from that same step. */
        public ?string $callback = null,
    ) {}

    public static function fromScript(mixed $result): self
    {
        [$code, $status] = Reply::pair($result);

        if ($code !== 2) {
            return new self($code > 0);
        }

        $status = RunStatus::from($status);
        $hash = Reply::hash($result) ?? [];

        return new self(true, $status, RunState::fromHash($hash), Schema::callbackFrom($hash, $status));
    }
}
