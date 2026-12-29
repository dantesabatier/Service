<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use Override;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentContainer;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Networking\HTTPStatusCode;
use Sabatier\Foundation\ObjectClass;
use Sabatier\Foundation\ProcessInfo;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;
use Sabatier\Service\Application;
use Sabatier\Service\AuthenticationObserver;
use Sabatier\Service\AuthenticationService;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizableRole;
use Sabatier\Service\Authorization;
use Sabatier\Service\AuthorizationScope;
use Sabatier\Service\AuthorizationType;
use Sabatier\Service\InMemoryRateLimitStore;
use Sabatier\Service\OAuth\InMemoryOAuthStore;
use Sabatier\Service\Request;
use Sabatier\Service\Responder;
use Sabatier\Service\Tests\Unit\OAuthClientDocumentProtocol;
use function Sabatier\Foundation\class_name;
use const Sabatier\Service\JWTIssuerEnvironmentKey;
use const Sabatier\Service\JWTPrivateKey;
use const Sabatier\Service\MCPTokenAudienceKey;

/**
 * @method void addRolesObject(AuthorizationRoleFixture $object)
 * @method void removeRolesObject(AuthorizationRoleFixture $object)
 */
final class AuthorizationUserFixture extends ManagedObject implements Authorizable, AuthenticationObserver
{
    /** @var list<string|null> */
    public static array $authors = [];
    #[Override]
    public string $username {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    #[Override]
    public ?string $password {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    #[Override]
    public bool $isEnabled {
        get => (bool)$this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    #[Override]
    public int $refreshTokenVersion {
        get => (int)$this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    /** @var Set<AuthorizationRoleFixture> */
    #[Override]
    public Set $roles {
        get => $this->valueForKey(__PROPERTY__);
    }

    #[Override]
    public static function defaultRepresentation(): Dictionary
    {
        return new Dictionary();
    }

    #[Override]
    public function didLogin(Request $request): void
    {
        self::$authors[] = $this->managedObjectContext->transactionAuthor;
    }
}

/** @method void addAuthorizationsObject(AuthorizationPermissionFixture $object) */
final class AuthorizationRoleFixture extends ManagedObject implements AuthorizableRole
{
    #[Override]
    public string $name {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    /** @var Set<AuthorizationPermissionFixture> */
    #[Override]
    public Set $authorizations {
        get => $this->valueForKey(__PROPERTY__);
    }
}

final class AuthorizationPermissionFixture extends ManagedObject implements Authorization
{
    #[Override]
    public string $name {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    #[Override]
    public AuthorizationType $type {
        get => AuthorizationType::read;
    }
    #[Override]
    public AuthorizationScope $scope {
        get => AuthorizationScope::all;
    }
}

abstract class OAuthResponderTestCase extends TestCase
{
    protected const string clientIdentifier = "https://claude.ai/oauth/client.json";
    /** @var array<string, mixed> */
    private array $server;
    /** @var Dictionary<string> */
    private Dictionary $environment;
    private Application $application;
    private URL $storeURL;

    /** @throws Exception */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->environment = new Dictionary(ProcessInfo::processInfo()->environment);
        ProcessInfo::processInfo()->environment->merge([JWTPrivateKey => "a-secret-long-enough-to-sign-the-tokens", JWTIssuerEnvironmentKey => "https://api.example.com", MCPTokenAudienceKey => "https://api.example.com/mcp"]);
        OAuthClientDocumentProtocol::$statusCode = HTTPStatusCode::ok;
        OAuthClientDocumentProtocol::$body = (string)json_encode(["client_id" => self::clientIdentifier, "client_name" => "Claude <Code>", "redirect_uris" => ["http://localhost/callback", "https://claude.ai/callback?from=mcp", "https://claude.ai/callback?from=mcp&from=cli&flag"]]);
        AuthorizationUserFixture::$authors = [];
        InMemoryOAuthStore::reset();
        new ReflectionProperty(InMemoryRateLimitStore::class, "buckets")->setValue(null, []);

        $container = new PersistentContainer("authorization", self::model());
        $identifier = new UUID()->uuidString;
        $this->storeURL = FileManager::default()->temporaryDirectory->appendingPathComponent("authorization-responder-$identifier.xml");
        $container->persistentStoreCoordinator->addPersistentStoreWithType(PersistentStoreType::xml, null, $this->storeURL);
        $permission = new AuthorizationPermissionFixture($container->viewContext);
        $permission->name = "Order";
        $role = new AuthorizationRoleFixture($container->viewContext);
        $role->name = "Sales";
        $role->addAuthorizationsObject($permission);
        foreach (["ana" => true, "bruno" => false] as $username => $isEnabled) {
            $user = new AuthorizationUserFixture($container->viewContext);
            $user->username = $username;
            $user->password = password_hash("secret of $username", PASSWORD_BCRYPT, ["cost" => 4]);
            $user->isEnabled = $isEnabled;
            $user->refreshTokenVersion = 0;
            $user->addRolesObject($role);
        }
        $container->viewContext->save();

        $shared = new ReflectionProperty(Application::class, "shared");
        $this->application = Application::shared();
        $application = clone $this->application;
        $shared->setValue(null, $application);
        new ReflectionProperty(Application::class, "persistentContainer")->setValue($application, $container);
        new ReflectionProperty(Application::class, "authenticationService")->setValue($application, new AuthenticationService($container->managedObjectModel));
        $application->rateLimitStore = new InMemoryRateLimitStore();
        $application->oauthStore = new InMemoryOAuthStore();
    }

    /** @throws Exception */
    #[Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        ObjectClass::$staticAssociatedValues = [];
        new ReflectionProperty(Application::class, "shared")->setValue(null, $this->application);
        foreach ([JWTPrivateKey, JWTIssuerEnvironmentKey, MCPTokenAudienceKey] as $key) {
            ProcessInfo::processInfo()->environment[$key] = $this->environment[$key];
        }
        FileManager::default()->removeItem($this->storeURL);
        parent::tearDown();
    }

    private static function model(): ManagedObjectModel
    {
        $attributes = new Dictionary(["username" => AttributeType::string, "password" => AttributeType::string, "isEnabled" => AttributeType::boolean, "refreshTokenVersion" => AttributeType::integer64]);
        $name = new Dictionary(["name" => AttributeType::string]);
        $user = self::entity(AuthorizationUserFixture::class, $attributes, new Dictionary(["roles" => [AuthorizationRoleFixture::class, "users"]]));
        $role = self::entity(AuthorizationRoleFixture::class, $name, new Dictionary(["users" => [AuthorizationUserFixture::class, "roles"], "authorizations" => [AuthorizationPermissionFixture::class, "roles"]]));
        $permission = self::entity(AuthorizationPermissionFixture::class, $name, new Dictionary(["roles" => [AuthorizationRoleFixture::class, "authorizations"]]));
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([$user, $role, $permission]);
        return $model;
    }

    /**
     * @param class-string<ManagedObject> $class
     * @param Dictionary<AttributeType> $attributes
     * @param Dictionary<array{class-string<ManagedObject>, string}> $relationships
     * @return EntityDescription
     */
    private static function entity(string $class, Dictionary $attributes, Dictionary $relationships): EntityDescription
    {
        /** @var ArrayClass<AttributeDescription|RelationshipDescription> $properties */
        $properties = new ArrayClass();
        $relationships->forEach(function (array $target, string $name) use ($properties): void {
            $relationship = new RelationshipDescription();
            $relationship->name = $name;
            $relationship->lazyDestinationEntityName = self::entityName($target[0]);
            $relationship->lazyInverseRelationshipName = $target[1];
            $relationship->isToMany = true;
            $properties->append($relationship);
        });
        $attributes->forEach(function (AttributeType $type, string $name) use ($properties): void {
            $attribute = new AttributeDescription();
            $attribute->name = $name;
            $attribute->type = $type;
            $attribute->isOptional = true;
            $properties->append($attribute);
        });
        $entity = new EntityDescription();
        $entity->name = self::entityName($class);
        $entity->managedObjectClassName = $class;
        $entity->properties = $properties;
        return $entity;
    }

    /**
     * @param class-string<ManagedObject> $class
     * @return string
     */
    private static function entityName(string $class): string
    {
        return class_name($class);
    }

    protected function request(string $method, string $path): void
    {
        unset(ObjectClass::$staticAssociatedValues[Responder::class]);
        $_SERVER["HTTP_HOST"] = "api.example.com";
        $_SERVER["REQUEST_URI"] = $path;
        $_SERVER["REQUEST_METHOD"] = $method;
    }
}
