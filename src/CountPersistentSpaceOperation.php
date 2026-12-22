<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Override;

/**
 * @internal
 * @extends FetchPersistentSpaceOperation<int>
 */
final class CountPersistentSpaceOperation extends FetchPersistentSpaceOperation
{
    #[Override]
    protected function performCore(): int
    {
        return $this->context->count($this->fetchRequest);
    }
}
