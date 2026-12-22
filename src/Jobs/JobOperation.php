<?php

declare(strict_types=1);

namespace Sabatier\Service\Jobs;

use Exception;
use Sabatier\CoreData\ManagedObjectContext;
use Throwable;

/** @internal */
final readonly class JobOperation
{
    /**
     * @param ManagedObjectContext $context
     * @param Job $job
     * @param string $transactionAuthor
     */
    public function __construct(private ManagedObjectContext $context, private Job $job, private string $transactionAuthor)
    {
    }

    /**
     * Performs the operation. A failure discards what was left unsaved, or the next write on the same context would save it; changes already pending cannot be told apart from it, and then nothing is discarded.
     *
     * @throws Exception
     */
    public function perform(): void
    {
        $this->context->transactionAuthor = $this->transactionAuthor;
        $hadChanges = $this->context->hasChanges;
        try {
            $this->job->run($this->context);
            if ($this->context->hasChanges) {
                $this->context->save();
            }
        } catch (Throwable $throwable) {
            if (!$hadChanges && $this->context->hasChanges) {
                $this->context->processPendingChanges();
                $this->context->rollback();
            }
            throw $throwable;
        }
    }
}
