<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\PersistentHistoryChangeRequest;
use Sabatier\CoreData\PersistentHistoryResult;

/** @internal */
final readonly class PersistentHistoryOperation
{
    /**
     * @param ManagedObjectContext $context
     * @param PersistentHistoryChangeRequest $changeRequest
     * @param FetchRequest|null $transactionFilter
     */
    public function __construct(private ManagedObjectContext $context, private PersistentHistoryChangeRequest $changeRequest, private ?FetchRequest $transactionFilter = null)
    {
    }

    /**
     * Performs the operation.
     *
     * @return PersistentHistoryResult
     * @throws Exception
     */
    public function perform(): PersistentHistoryResult
    {
        if ($this->transactionFilter) {
            $this->changeRequest->fetchRequest = $this->transactionFilter;
        }
        /** @var PersistentHistoryResult */
        return $this->context->execute($this->changeRequest);
    }
}
