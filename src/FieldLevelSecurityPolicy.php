<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use Override;
use Sabatier\CoreData\ManagedObject;
use Sabatier\Foundation\Dictionary;
use function Sabatier\Foundation\fatal_error;

/**
 * Default restrictive policy that applies field-level security filters.
 */
final readonly class FieldLevelSecurityPolicy extends FieldSecurityPolicy
{
    #[Override]
    public function applySecureUpdate(ManagedObject $object, Dictionary $body): void
    {
        $this->securePassword($object, $body);
        $values = $this->applySecureWrite($object, $body);
        if ($this->isSecurityEnabled) {
            new PrivateResourceGuard($this->user)->enforceWrite($object, $values);
        }
        $object->updateFromSnapshot($values);
    }

    #[Override]
    public function applySecureRead(ManagedObject $object, Dictionary $data): Dictionary
    {
        if (!$this->isSecurityEnabled) {
            return $data;
        }
        $readable = new FieldSecurityFilter($object, $this->user ?? fatal_error(), $this->conditionResolver)->filterRead($data);
        return new PrivateResourceGuard($this->user)->filterRead($object, $readable);
    }

    /**
     * @param ManagedObject $object
     * @param Dictionary<mixed> $body
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function applySecureWrite(ManagedObject $object, Dictionary $body): Dictionary
    {
        return $this->isSecurityEnabled ? new FieldSecurityFilter($object, $this->user ?? fatal_error(), $this->conditionResolver)->filterWrite($body) : $body;
    }

    private function securePassword(ManagedObject $object, Dictionary $body): void
    {
        if ($object instanceof Authorizable) {
            /** @var string|null $password */
            $password = $body["password"];
            if ($password) {
                $body["password"] = password_hash($password, PASSWORD_DEFAULT);
            }
        }
    }
}
