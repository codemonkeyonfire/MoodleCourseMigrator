<?php

namespace App\Migration;

class Worker
{
    private JobRepository $jobs;
    private MigrationService $service;
    /** @var callable|null */
    private $logger;

    public function __construct(JobRepository $jobs, MigrationService $service, ?callable $logger = null)
    {
        $this->jobs = $jobs;
        $this->service = $service;
        $this->logger = $logger;
    }

    public function processNext(): ?int
    {
        $job = $this->jobs->claimNext();
        if ($job === null) {
            return null;
        }
        $id = (int) $job['id'];
        $this->log('Processing job #' . $id . ' (' . $job['shortname'] . ')');
        try {
            $this->service->process($id);
            $this->log('Job #' . $id . ' finished');
        } catch (\Throwable $e) {
            $this->log('Job #' . $id . ' failed: ' . $e->getMessage());
        }

        return $id;
    }

    public function run(int $maxJobs = 0, int $sleepSeconds = 0, int $timeoutSeconds = 0): int
    {
        $processed = 0;
        $deadline = $timeoutSeconds > 0 ? time() + $timeoutSeconds : 0;
        while (true) {
            if ($deadline > 0 && time() >= $deadline) {
                $this->log('Worker timeout reached; stopping before claiming next job.');
                break;
            }
            $id = $this->processNext();
            if ($id === null) {
                break;
            }
            $processed++;
            if ($maxJobs > 0 && $processed >= $maxJobs) {
                break;
            }
            if ($deadline > 0 && time() >= $deadline) {
                $this->log('Worker timeout reached; stopping before claiming next job.');
                break;
            }
            if ($sleepSeconds > 0) {
                sleep($sleepSeconds);
            }
        }

        return $processed;
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
