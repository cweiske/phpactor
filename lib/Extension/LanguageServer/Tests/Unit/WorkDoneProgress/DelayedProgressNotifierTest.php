<?php

namespace Phpactor\Extension\LanguageServer\Tests\Unit\WorkDoneProgress;

use Amp\Delayed;
use Amp\Promise;
use Amp\Success;
use Phpactor\Extension\LanguageServer\WorkDoneProgress\DelayedProgressNotifier;
use Phpactor\LanguageServer\Core\Rpc\ResponseMessage;
use Phpactor\LanguageServer\WorkDoneProgress\ProgressNotifier;
use Phpactor\LanguageServer\WorkDoneProgress\WorkDoneToken;
use PHPUnit\Framework\TestCase;
use function Amp\Promise\wait;
use function Amp\call;

class DelayedProgressNotifierTest extends TestCase
{
    public function testSendsNothingForFastOperations(): void
    {
        $inner = new RecordingProgressNotifier();
        $notifier = new DelayedProgressNotifier($inner, 50);

        wait(call(function () use ($notifier) {
            $token = WorkDoneToken::generate();
            yield $notifier->create($token);
            $notifier->begin($token, 'Working');
            $notifier->report($token, 'half');
            yield new Delayed(10);
            $notifier->end($token);
            yield new Delayed(100);
        }));

        self::assertSame([], $inner->calls);
    }

    public function testForwardsProgressForSlowOperations(): void
    {
        $inner = new RecordingProgressNotifier();
        $notifier = new DelayedProgressNotifier($inner, 10);

        wait(call(function () use ($notifier) {
            $token = WorkDoneToken::generate();
            yield $notifier->create($token);
            $notifier->begin($token, 'Working');
            yield new Delayed(50);
            $notifier->report($token, 'half');
            $notifier->end($token, 'done');
            yield new Delayed(10);
        }));

        self::assertSame(['create', 'begin:Working', 'report:half', 'end:done'], $inner->calls);
    }
}

class RecordingProgressNotifier implements ProgressNotifier
{
    /** @var list<string> */
    public array $calls = [];

    public function create(WorkDoneToken $token): Promise
    {
        $this->calls[] = 'create';
        return new Success(new ResponseMessage($token->__toString(), null));
    }

    public function begin(WorkDoneToken $token, string $title, ?string $message = null, ?int $percentage = null, ?bool $cancellable = null): void
    {
        $this->calls[] = 'begin:' . $title;
    }

    public function report(WorkDoneToken $token, ?string $message = null, ?int $percentage = null, ?bool $cancellable = null): void
    {
        $this->calls[] = 'report:' . $message;
    }

    public function end(WorkDoneToken $token, ?string $message = null): void
    {
        $this->calls[] = 'end:' . $message;
    }
}
