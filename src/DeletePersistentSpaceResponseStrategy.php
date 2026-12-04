<?php

declare(strict_types=1);

namespace Sabatier\Service;

use Exception;
use Override;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use function Sabatier\Foundation\localized_string;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

/** @internal */
final class DeletePersistentSpaceResponseStrategy extends PersistentSpaceResponseStrategy
{
    #[Override]
    public Response $response {
        /**
         * @throws Exception
         */
        get {
            $objectID = $this->request->parameters[ManagedObjectObjectIDKey] ?? throw new BadRequestException(localized_string("The request is missing the required object ID."));
            new DeletePersistentSpaceOperation($this->managedObjectContext, $this->fieldSecurityPolicy, $this->entity, $objectID)->perform();
            return new Response($this->request->url, HTTPStatusCode::noContent);
        }
    }
}
