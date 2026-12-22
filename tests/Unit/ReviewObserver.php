<?php

declare(strict_types=1);

namespace Sabatier\Service\Tests\Unit;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Service\LLM\LLMRunEvent;
use Sabatier\Service\LLM\LLMRunObserver;

final class ReviewObserver implements LLMRunObserver
{
    /** @var ArrayClass<LLMRunEvent> */
    private(set) ArrayClass $events;

    public function __construct()
    {
        $this->events = new ArrayClass();
    }

    #[Override]
    public function observe(LLMRunEvent $event): void
    {
        $this->events->append($event);
    }
}
