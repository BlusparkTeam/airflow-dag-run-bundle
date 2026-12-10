<?php

declare(strict_types=1);

namespace Bluspark\AirflowDagRunBundle\Tests\Scheduler\Handler;

use Bluspark\AirflowDagRunBundle\Airflow\DagRunOutput;
use Bluspark\AirflowDagRunBundle\Contracts\HttpClient\AirflowClientInterface;
use Bluspark\AirflowDagRunBundle\Message\DagRunChecker;
use Bluspark\AirflowDagRunBundle\Message\DagRunMessageExecuted;
use Bluspark\AirflowDagRunBundle\Scheduler\Handler\DagRunCheckerHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class DagRunCheckerHandlerTest extends TestCase
{
    public function testFailedDagRunIsLoggedAndAcknowledgedWithoutException(): void
    {
        $client = $this->createMock(AirflowClientInterface::class);
        $client->expects(self::once())->method('getDagRun')->with('run-1', 'dag-1')
            ->willReturn($this->dagRun('failed'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('run-1'));

        $checker = new DagRunChecker('run-1', 'dag-1');
        (new DagRunCheckerHandler($client, $bus, $logger, 0, 0))($checker);

        self::assertTrue($checker->isExecuted(), 'a failed run has nothing left to check');
    }

    public function testDagRunThatFailsWhileBeingPolledIsAcknowledgedToo(): void
    {
        $client = $this->createMock(AirflowClientInterface::class);
        $client->expects(self::exactly(3))->method('getDagRun')
            ->willReturnOnConsecutiveCalls($this->dagRun('queued'), $this->dagRun('running'), $this->dagRun('failed'));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        $checker = new DagRunChecker('run-1', 'dag-1');
        (new DagRunCheckerHandler($client, $bus, null, 0, 0))($checker);

        self::assertTrue($checker->isExecuted());
    }

    public function testSuccessfulDagRunDispatchesTheExecutedMessage(): void
    {
        $client = $this->createMock(AirflowClientInterface::class);
        $client->expects(self::once())->method('getDagRun')
            ->willReturn($this->dagRun('success', ['format' => DagRunOutput::AIRFLOW_CSV_FORMAT]));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')
            ->with(self::callback(static fn (object $message): bool => $message instanceof DagRunMessageExecuted
                && $message->exportFilename === 'run-1.csv'
                && $message->extraData === ['user' => 'u-1']))
            ->willReturn(new Envelope(new \stdClass()));

        $checker = new DagRunChecker('run-1', 'dag-1', ['user' => 'u-1']);
        (new DagRunCheckerHandler($client, $bus, null, 0, 0))($checker);

        self::assertTrue($checker->isExecuted());
    }

    /**
     * @param array<string> $conf
     */
    private function dagRun(string $state, array $conf = []): DagRunOutput
    {
        return new DagRunOutput(['dag_id' => 'dag-1', 'dag_run_id' => 'run-1', 'state' => $state, 'conf' => $conf]);
    }
}
