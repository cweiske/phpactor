<?php

namespace Phpactor\Extension\LanguageServer\WorkDoneProgress;

use Amp\Deferred;
use Amp\Loop;
use Amp\Promise;
use Amp\Success;
use Phpactor\LanguageServer\Core\Rpc\ResponseMessage;
use Phpactor\LanguageServer\WorkDoneProgress\ProgressNotifier;
use Phpactor\LanguageServer\WorkDoneProgress\WorkDoneToken;
use function Amp\call;

/**
 * Only shows progress for operations that take longer than a given delay.
 *
 * Short operations (e.g. resolving code actions on every cursor movement)
 * would otherwise flood the client with progress begin/end notifications.
 *
 * Nothing is sent to the client until the delay has passed - not even the
 * progress creation request, which would otherwise cost a round trip.
 * If the operation ends before that, no progress is sent at all.
 */
final class DelayedProgressNotifier implements ProgressNotifier
{
    /**
     * Timer watcher IDs of progresses that have not been started yet
     *
     * @var array<string,string>
     */
    private array $pending = [];

    /**
     * Resolves once the progress has been created and begun on the client
     *
     * @var array<string,Promise<void>>
     */
    private array $started = [];

    public function __construct(
        private ProgressNotifier $innerNotifier,
        private int $delayMs = 1000,
    ) {
    }

    public function create(WorkDoneToken $token): Promise
    {
        // creation is deferred until begin() is actually sent
        return new Success(new ResponseMessage($token->__toString(), null));
    }

    public function begin(
        WorkDoneToken $token,
        string $title,
        ?string $message = null,
        ?int $percentage = null,
        ?bool $cancellable = null
    ): void {
        $id = $token->__toString();
        $this->pending[$id] = Loop::delay(
            $this->delayMs,
            function () use ($token, $id, $title, $message, $percentage, $cancellable): void {
                unset($this->pending[$id]);
                /** @var Deferred<void> $deferred */
                $deferred = new Deferred();
                $this->started[$id] = $deferred->promise();

                call(function () use ($token, $title, $message, $percentage, $cancellable, $deferred) {
                    try {
                        yield $this->innerNotifier->create($token);
                        $this->innerNotifier->begin($token, $title, $message, $percentage, $cancellable);
                    } finally {
                        $deferred->resolve();
                    }
                });
            }
        );
    }

    public function report(
        WorkDoneToken $token,
        ?string $message = null,
        ?int $percentage = null,
        ?bool $cancellable = null
    ): void {
        $id = $token->__toString();
        if (!isset($this->started[$id])) {
            return;
        }

        $this->started[$id]->onResolve(function () use ($token, $message, $percentage, $cancellable): void {
            $this->innerNotifier->report($token, $message, $percentage, $cancellable);
        });
    }

    public function end(WorkDoneToken $token, ?string $message = null): void
    {
        $id = $token->__toString();

        if (isset($this->pending[$id])) {
            Loop::cancel($this->pending[$id]);
            unset($this->pending[$id]);
            return;
        }

        if (!isset($this->started[$id])) {
            return;
        }

        $started = $this->started[$id];
        unset($this->started[$id]);
        $started->onResolve(function () use ($token, $message): void {
            $this->innerNotifier->end($token, $message);
        });
    }
}
