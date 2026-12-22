<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Attribute;

/**
 * Marks a property as defining the owner of a Resource.
 *
 *   Example usage:
 *
 *  <code>
 *   #[Owner]
 *   public ?User $createdBy;
 *  </code>
 *
 * On a relationship to another resource, the owner is that resource's: a message belongs to whoever owns its conversation.
 *
 *  <code>
 *   #[Owner]
 *   public ?Conversation $conversation;
 *  </code>
 *
 * The rows of such a class are also as private as the ones they hang from: when the resource it names is
 * scoped to `own` by `#[Readable]` or `#[Writable]`, so is this one.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Owner
{
}
