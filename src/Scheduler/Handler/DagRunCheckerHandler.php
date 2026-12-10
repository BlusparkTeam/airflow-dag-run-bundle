<?php

declare(strict_types=1);

namespace Bluspark\AirflowDagRunBundle\Scheduler\Handler;

use Bluspark\AirflowDagRunBundle\Airflow\DagRunOutput;
use Bluspark\AirflowDagRunBundle\Contracts\HttpClient\AirflowClientInterface;
use Bluspark\AirflowDagRunBundle\Message\DagRunChecker;
use Bluspark\AirflowDagRunBundle\Message\DagRunMessageExecuted;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final class DagRunCheckerHandler
{
    private const STATE_SUCCESS = 'success';
    private const STATE_FAILED = 'failed';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly AirflowClientInterface $airflowClient,
        private readonly MessageBusInterface $messageBus,
        ?LoggerInterface $logger = null,
        private readonly int $initialDelaySeconds = 30,
        private readonly int $pollIntervalSeconds = 15
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * A failed DAG run is an outcome, not a transport error: it is logged and the message is acknowledged.
     * Throwing would send the message through the retry strategy, then to the failure transport, where
     * replaying it can never change the result (it would only hold a failure-transport worker for nothing).
     * A failed call to the Airflow API still throws, and is retried like any infrastructure error.
     */
    public function __invoke(DagRunChecker $dagRunChecker): void
    {
        if (!\class_exists(Symfony\Component\Scheduler\Event\PostRunEvent::class)) {
            \sleep($this->initialDelaySeconds);
        }

        $dagRun = $this->airflowClient->getDagRun($dagRunChecker->dagRunIdentifier, $dagRunChecker->dagId);
        while ($dagRun->state !== self::STATE_SUCCESS) {
            if ($dagRun->state === self::STATE_FAILED) {
                $this->logger->error(\sprintf('Dag run %s failed, its checker message is dropped', $dagRunChecker->dagRunIdentifier), [
                    'dag_id' => $dagRunChecker->dagId,
                    'dag_run_id' => $dagRunChecker->dagRunIdentifier,
                ]);
                // Nothing left to check: a scheduler-driven message stops recurring once executed.
                $dagRunChecker->setExecuted(true);

                return;
            }
            \sleep($this->pollIntervalSeconds);
            $dagRun = $this->airflowClient->getDagRun($dagRunChecker->dagRunIdentifier, $dagRunChecker->dagId);
        }

        $dagRunChecker->setExecuted(true);
        $extension = match (true) {
            $dagRun->conf['format'] === DagRunOutput::AIRFLOW_EXCEL_FORMAT => 'xlsx',
            $dagRun->conf['format'] === DagRunOutput::AIRFLOW_CSV_FORMAT => DagRunOutput::AIRFLOW_CSV_FORMAT,
            default => $dagRun->conf['format']
        };
        $filename = sprintf('%s.%s', $dagRun->dagRunIdentifier, $extension);

        $this->messageBus->dispatch(new DagRunMessageExecuted($filename, $dagRunChecker->extraData));
    }
}
