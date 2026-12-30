<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service\Tests\Integration;

use Exception;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sabatier\CoreData\AttributeDescription;
use Sabatier\CoreData\AttributeType;
use Sabatier\CoreData\EntityDescription;
use Sabatier\CoreData\ExpressionDescription;
use Sabatier\CoreData\FetchRequest;
use Sabatier\CoreData\FetchRequestResultType;
use Sabatier\CoreData\ManagedObject;
use Sabatier\CoreData\ManagedObjectContext;
use Sabatier\CoreData\ManagedObjectModel;
use Sabatier\CoreData\PersistentStoreCoordinator;
use Sabatier\CoreData\PersistentStoreType;
use Sabatier\CoreData\RelationshipDescription;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\FileManager;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Set;
use Sabatier\Foundation\SortDescriptor;
use Sabatier\Foundation\URL;
use Sabatier\Foundation\UUID;
use Sabatier\Service\Authorizable;
use Sabatier\Service\AuthorizationContext;
use Sabatier\Service\AuthorizationScope;
use Sabatier\Service\CountPersistentSpaceOperation;
use Sabatier\Service\CreatePersistentSpaceOperation;
use Sabatier\Service\DeletePersistentSpaceOperation;
use Sabatier\Service\FieldLevelSecurityPolicy;
use Sabatier\Service\ForbiddenException;
use Sabatier\Service\NotFoundException;
use Sabatier\Service\Owner;
use Sabatier\Service\OwnerResolver;
use Sabatier\Service\Readable;
use Sabatier\Service\ReadPersistentSpaceOperation;
use Sabatier\Service\ResourceRule;
use Sabatier\Service\UpdatePersistentSpaceOperation;
use Sabatier\Service\Writable;
use const Sabatier\CoreData\ManagedObjectObjectIDKey;

final class PrivateAccountFixture extends ManagedObject implements Authorizable
{
    public string $username {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
    public ?string $password {
        get => null;
    }
    public bool $isEnabled {
        get => true;
    }
    public int $refreshTokenVersion {
        get => 1;
        set {
        }
    }
    public Set $roles {
        get => new Set();
    }

    #[Override]
    public static function defaultRepresentation(): Dictionary
    {
        return new Dictionary();
    }
}

#[Readable(scope: AuthorizationScope::own)]
#[Writable(scope: AuthorizationScope::own)]
final class PrivateThreadFixture extends ManagedObject
{
    #[Owner]
    public ?PrivateAccountFixture $user {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
}

final class PrivateNoteFixture extends ManagedObject
{
    #[Owner]
    public ?PrivateThreadFixture $thread {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
}

final class PrivateMarkFixture extends ManagedObject
{
    #[Owner]
    public ?PrivateNoteFixture $note {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
}

/** Has an owner and is not private: everybody reads it and what hangs from it. */
final class SharedJobFixture extends ManagedObject
{
    #[Owner]
    public ?PrivateAccountFixture $user {
        get => $this->valueForKey(__PROPERTY__);
        set {
            $this->setValueForKey($value, __PROPERTY__);
        }
    }
}

final class CyclicOwnerFixture extends ManagedObject
{
    #[Owner]
    public ?CyclicOwnerFixture $parent = null;
}

/**
 * A private resource declares it once: what hangs from it inherits both its owner and its privacy, whichever way a request reaches the rows.
 */
final class PrivateResourceTest extends TestCase
{
    private const array shape = ["username" => "string", "threads" => ["title" => "string", "notes" => ["text" => "string", "marks" => ["text" => "string"]]]];
    private URL $storeURL;
    private ManagedObjectContext $context;
    private PrivateAccountFixture $ada;
    /** @var Dictionary<int|string> */
    private Dictionary $ids {
        get => $this->ids ??= new Dictionary();
    }

    /**
     * @throws Exception
     */
    #[Override]
    protected function setUp(): void
    {
        $model = new ManagedObjectModel();
        $model->entities = new ArrayClass([
            $this->entity("PrivateAccount", PrivateAccountFixture::class, ["username"], ["threads" => ["PrivateThread", "user", true], "jobs" => ["SharedJob", "user", true]]),
            $this->entity("PrivateThread", PrivateThreadFixture::class, ["title"], ["user" => ["PrivateAccount", "threads", false], "notes" => ["PrivateNote", "thread", true], "job" => ["SharedJob", "thread", false]]),
            $this->entity("PrivateNote", PrivateNoteFixture::class, ["text"], ["thread" => ["PrivateThread", "notes", false], "marks" => ["PrivateMark", "note", true]]),
            $this->entity("PrivateMark", PrivateMarkFixture::class, ["text"], ["note" => ["PrivateNote", "marks", false]]),
            $this->entity("SharedJob", SharedJobFixture::class, ["title"], ["user" => ["PrivateAccount", "jobs", false], "thread" => ["PrivateThread", "job", false]]),
        ]);
        $coordinator = new PersistentStoreCoordinator($model);
        $identifier = new UUID()->uuidString;
        $this->storeURL = FileManager::default()->temporaryDirectory->appendingPathComponent("private-resource-$identifier.xml");
        $coordinator->addPersistentStoreWithType(PersistentStoreType::xml, null, $this->storeURL);
        $this->context = new ManagedObjectContext();
        $this->context->persistentStoreCoordinator = $coordinator;
        $this->ada = $this->account("ada");
        $this->account("bob");
        $this->context->save();
    }

    /**
     * @throws Exception
     */
    #[Override]
    protected function tearDown(): void
    {
        FileManager::default()->removeItem($this->storeURL);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function theOwnerIsFollowedToTheUser(): void
    {
        $this->assertSame("user", OwnerResolver::getOwnerKeyPath(PrivateThreadFixture::class));
        $this->assertSame("thread.user", OwnerResolver::getOwnerKeyPath(PrivateNoteFixture::class));
        $this->assertSame("note.thread.user", OwnerResolver::getOwnerKeyPath(PrivateMarkFixture::class));
        $this->assertNull(OwnerResolver::getOwnerKeyPath(CyclicOwnerFixture::class), "a chain that never reaches a user names no owner");
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function onlyWhatHangsFromAPrivateResourceInheritsItsScope(): void
    {
        foreach ([Readable::class, Writable::class] as $attributeClass) {
            $this->assertTrue(ResourceRule::resolve(PrivateNoteFixture::class, $attributeClass)?->requiresOwner);
            $this->assertTrue(ResourceRule::resolve(PrivateMarkFixture::class, $attributeClass)?->requiresOwner);
            $this->assertNull(ResourceRule::resolve(SharedJobFixture::class, $attributeClass), "having an owner does not make a resource private");
            $this->assertNull(ResourceRule::resolve(CyclicOwnerFixture::class, $attributeClass));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function privateEntities(): array
    {
        return ["the resource" => ["PrivateThread"], "what hangs from it" => ["PrivateNote"], "what hangs from that" => ["PrivateMark"]];
    }

    /**
     * @param string $entityName
     * @throws Exception
     */
    #[Test]
    #[DataProvider("privateEntities")]
    public function aDirectReadAnswersOnlyTheRowsOfTheSubject(string $entityName): void
    {
        $this->assertSame(1, $this->rows($this->request($entityName))->count);
        $this->assertSame(1, new CountPersistentSpaceOperation($this->context, $this->policy(), $this->request($entityName))->perform());
        $this->assertSame(2, $this->rows($this->request($entityName), $this->policy(isSecurityEnabled: false))->count);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function aNestedReadLeavesOutTheRowsOfOthersAndKeepsTheOwnOnesWhole(): void
    {
        $request = $this->request("PrivateAccount");
        $request->serialization = Dictionary::dictionaryWithArray(self::shape);
        $accounts = $this->decoded($this->rows($request));
        $this->assertCount(2, $accounts);
        $ada = $accounts->first(fn(array $account): bool => $account["username"] === "ada");
        $bob = $accounts->first(fn(array $account): bool => $account["username"] === "bob");
        $this->assertSame([], $bob["threads"]);
        $this->assertSame("ada thread", $ada["threads"][0]["title"]);
        $this->assertSame("ada note", $ada["threads"][0]["notes"][0]["text"]);
        $this->assertSame("ada mark", $ada["threads"][0]["notes"][0]["marks"][0]["text"]);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function aToOneRelationshipToTheRowOfAnotherAnswersNull(): void
    {
        $request = $this->request("SharedJob");
        $request->serialization = Dictionary::dictionaryWithArray(["title" => "string", "thread" => ["title" => "string"], "user" => ["username" => "string", "threads" => ["title" => "string"]]]);
        $jobs = $this->decoded($this->rows($request));
        $this->assertCount(2, $jobs, "a resource that is not private keeps answering every row");
        $adaJob = $jobs->first(fn(array $job): bool => $job["title"] === "ada job");
        $bobJob = $jobs->first(fn(array $job): bool => $job["title"] === "bob job");
        $this->assertNull($bobJob["thread"]);
        $this->assertSame("bob", $bobJob["user"]["username"]);
        $this->assertSame([], $bobJob["user"]["threads"]);
        $this->assertSame("ada thread", $adaJob["thread"]["title"]);
    }

    /**
     * @return array<string, array{string, callable(FetchRequest): void}>
     */
    public static function crossingRequests(): array
    {
        $projection = static function (FetchRequest $request, string|ExpressionDescription ...$properties): void {
            $request->resultType = FetchRequestResultType::dictionaryResultType;
            $request->propertiesToFetch = new ArrayClass($properties);
        };
        $total = new ExpressionDescription();
        $total->name = "total";
        $total->expression = Expression::expressionWithFormat("threads.@count");
        return [
            "a predicate" => ["PrivateAccount", static fn(FetchRequest $request) => $request->predicate = Predicate::format("ANY threads.title == %@", new ArrayClass(["bob thread"]))],
            "a deeper predicate" => ["SharedJob", static fn(FetchRequest $request) => $request->predicate = Predicate::format("ANY user.threads.notes.text == %@", new ArrayClass(["bob note"]))],
            "a subquery" => ["PrivateAccount", static fn(FetchRequest $request) => $request->predicate = Predicate::format("SUBQUERY(threads, \$x, \$x.title == %@).@count > 0", new ArrayClass(["bob thread"]))],
            "a variable of a subquery" => ["PrivateAccount", static fn(FetchRequest $request) => $request->predicate = Predicate::format("SUBQUERY(jobs, \$x, \$x.thread.title == %@).@count > 0", new ArrayClass(["bob thread"]))],
            "a sort" => ["SharedJob", static fn(FetchRequest $request) => $request->sortDescriptors = new ArrayClass([new SortDescriptor("thread.title")])],
            "a projection" => ["SharedJob", static fn(FetchRequest $request) => $projection($request, "title", "thread.title")],
            "an aggregate" => ["PrivateAccount", static fn(FetchRequest $request) => $projection($request, $total)],
            "a grouping" => ["SharedJob", static fn(FetchRequest $request) => $request->propertiesToGroupBy = new ArrayClass(["thread.title"])],
            "a way out of a private resource and back" => ["PrivateThread", static fn(FetchRequest $request) => $request->predicate = Predicate::format("ANY job.user.threads.title == %@", new ArrayClass(["bob thread"]))],
        ];
    }

    /**
     * @param string $entityName
     * @param callable(FetchRequest): void $configure
     * @throws Exception
     */
    #[Test]
    #[DataProvider("crossingRequests")]
    public function aKeyPathCannotCrossIntoAPrivateResource(string $entityName, callable $configure): void
    {
        $request = $this->request($entityName);
        $configure($request);
        $this->expectException(ForbiddenException::class);
        $this->rows($request);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function aKeyPathMayMoveAmongRowsOfTheSameOwner(): void
    {
        $request = $this->request("PrivateThread");
        $request->predicate = Predicate::format("ANY notes.text == %@", new ArrayClass(["ada note"]));
        $this->assertSame(1, $this->rows($request)->count);
        $request = $this->request("PrivateNote");
        $request->predicate = Predicate::format("thread.user.username == %@", new ArrayClass(["ada"]));
        $request->sortDescriptors = new ArrayClass([new SortDescriptor("thread.title")]);
        $this->assertSame(1, $this->rows($request)->count);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function theOwnerWritesDeletesAndCreatesThroughTheChain(): void
    {
        $this->assertSame("edited", $this->update("PrivateNote", "ada note", ["text" => "edited"])["text"]);
        $this->assertSame("edited", $this->update("PrivateThread", "ada thread", ["title" => "edited", "notes" => [["objectID" => $this->ids["ada note"], "text" => "again"], ["text" => "new"]]])["title"]);
        $this->assertSame(2, $this->rows($this->request("PrivateNote"))->count);
        $this->assertSame("mine", $this->create("PrivateNote", ["text" => "mine", "thread" => ["objectID" => $this->ids["ada thread"]]])["text"]);
        $this->assertSame("mine", $this->create("PrivateThread", ["title" => "mine", "user" => ["objectID" => $this->ids["ada"]], "notes" => [["text" => "inside"]]])["title"]);
        new DeletePersistentSpaceOperation($this->context, $this->policy(), $this->description("PrivateMark"), $this->ids["ada mark"])->perform();
        $this->assertSame(0, $this->rows($this->request("PrivateMark"))->count);
    }

    /**
     * @param string $entityName
     * @throws Exception
     */
    #[Test]
    #[DataProvider("privateEntities")]
    public function aWriteDoesNotFindTheRowOfAnother(string $entityName): void
    {
        $id = $this->ids[["PrivateThread" => "bob thread", "PrivateNote" => "bob note", "PrivateMark" => "bob mark"][$entityName]];
        $this->expectException(NotFoundException::class);
        new DeletePersistentSpaceOperation($this->context, $this->policy(), $this->description($entityName), $id)->perform();
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}> The `#name` values stand for the identifiers of the rows.
     */
    public static function foreignWrites(): array
    {
        return [
            "taking a row into one's own" => ["PrivateThread", "ada thread", ["title" => "x", "notes" => [["objectID" => "#bob note", "text" => "taken"]]]],
            "moving one's own row under another" => ["PrivateNote", "ada note", ["text" => "x", "thread" => ["objectID" => "#bob thread"]]],
            "editing through the owner" => ["PrivateAccount", "bob", ["username" => "bob", "threads" => [["objectID" => "#bob thread", "title" => "taken"]]]],
            "emptying a relationship of the owner" => ["PrivateAccount", "bob", ["username" => "bob", "threads" => []]],
            "creating for another" => ["PrivateAccount", "bob", ["username" => "bob", "threads" => [["title" => "planted"]]]],
            "editing through a shared resource" => ["SharedJob", "bob job", ["title" => "x", "thread" => ["objectID" => "#bob thread", "title" => "taken"]]],
            "detaching from a shared resource" => ["SharedJob", "bob job", ["title" => "x", "thread" => null]],
            "creating for another from a shared resource" => ["SharedJob", "ada job", ["title" => "x", "thread" => ["title" => "planted", "user" => ["objectID" => "#bob"]]]],
            "two levels down" => ["SharedJob", "ada job", ["title" => "x", "user" => ["objectID" => "#bob", "threads" => []]]],
        ];
    }

    /**
     * @param string $entityName
     * @param string $name
     * @param array<string, mixed> $values
     * @throws Exception
     */
    #[Test]
    #[DataProvider("foreignWrites")]
    public function aNestedWriteCannotReachTheRowsOfAnother(string $entityName, string $name, array $values): void
    {
        array_walk_recursive($values, function (mixed &$value): void {
            if (is_string($value) && str_starts_with($value, "#")) {
                $value = $this->ids[substr($value, 1)];
            }
        });
        try {
            $this->update($entityName, $name, $values);
            $this->fail("the write was accepted");
        } catch (ForbiddenException) {
            $this->assertFalse($this->context->hasChanges, "a refused write leaves nothing a later save would store");
        }
        $request = $this->request("PrivateAccount");
        $request->serialization = Dictionary::dictionaryWithArray(self::shape);
        $bob = $this->decoded($this->rows($request, $this->policy(isSecurityEnabled: false)))->first(fn(array $account): bool => $account["username"] === "bob");
        $this->assertCount(1, $bob["threads"]);
        $this->assertSame("bob thread", $bob["threads"][0]["title"]);
        $this->assertSame("bob note", $bob["threads"][0]["notes"][0]["text"]);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function aWriteThatDoesNotTouchPrivateRowsIsLeftAlone(): void
    {
        $this->assertSame("renamed", $this->update("SharedJob", "bob job", ["title" => "renamed", "user" => ["objectID" => $this->ids["ada"]]])["title"]);
        $this->assertSame("robert", $this->update("PrivateAccount", "bob", ["username" => "robert", "jobs" => [["title" => "new"]]])["username"]);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function anOwnScopeOnAccountsReachesOnlyTheAccountOfTheSubject(): void
    {
        $policy = $this->policy(true, "PrivateAccount:update:own");
        $this->assertSame("lovelace", $this->update("PrivateAccount", "ada", ["username" => "lovelace"], $policy)["username"]);
        $this->expectException(ForbiddenException::class);
        $this->update("PrivateAccount", "bob", ["username" => "robert"], $policy);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function aScopeOnEveryAccountWinsOverTheOwnOne(): void
    {
        $this->assertSame("robert", $this->update("PrivateAccount", "bob", ["username" => "robert"], $this->policy(true, "PrivateAccount:update:own", "PrivateAccount:update:all"))["username"]);
    }

    /**
     * @param string $name
     * @return PrivateAccountFixture
     * @throws Exception
     */
    private function account(string $name): PrivateAccountFixture
    {
        $account = new PrivateAccountFixture($this->context);
        $account->username = $name;
        $thread = new PrivateThreadFixture($this->context);
        $thread->setValueForKey("$name thread", "title");
        $thread->user = $account;
        $note = new PrivateNoteFixture($this->context);
        $note->setValueForKey("$name note", "text");
        $note->thread = $thread;
        $mark = new PrivateMarkFixture($this->context);
        $mark->setValueForKey("$name mark", "text");
        $mark->note = $note;
        $job = new SharedJobFixture($this->context);
        $job->setValueForKey("$name job", "title");
        $job->user = $account;
        $job->setValueForKey($thread, "thread");
        $this->context->save();
        foreach ([$name => $account, "$name thread" => $thread, "$name note" => $note, "$name mark" => $mark, "$name job" => $job] as $key => $object) {
            $this->ids[$key] = $object->objectID->referenceObject;
        }
        return $account;
    }

    /**
     * @param string $name
     * @param class-string<ManagedObject> $className
     * @param list<string> $attributeNames
     * @param array<string, array{string, string, bool}> $relationships
     * @return EntityDescription
     */
    private function entity(string $name, string $className, array $attributeNames, array $relationships): EntityDescription
    {
        /** @var ArrayClass<AttributeDescription|RelationshipDescription> $properties */
        $properties = new ArrayClass();
        foreach ($attributeNames as $attributeName) {
            $attribute = new AttributeDescription();
            $attribute->name = $attributeName;
            $attribute->type = AttributeType::string;
            $properties->append($attribute);
        }
        foreach ($relationships as $relationshipName => [$destination, $inverse, $isToMany]) {
            $relationship = new RelationshipDescription();
            $relationship->name = $relationshipName;
            $relationship->lazyDestinationEntityName = $destination;
            $relationship->lazyInverseRelationshipName = $inverse;
            $relationship->isToMany = $isToMany;
            $relationship->isOptional = !$isToMany;
            $properties->append($relationship);
        }
        $entity = new EntityDescription();
        $entity->name = $name;
        $entity->managedObjectClassName = $className;
        $entity->properties = $properties;
        return $entity;
    }

    private function description(string $entityName): EntityDescription
    {
        return EntityDescription::entity($entityName, $this->context);
    }

    private function request(string $entityName): FetchRequest
    {
        $request = new FetchRequest();
        $request->entity = $this->description($entityName);
        return $request;
    }

    /**
     * @param FetchRequest $request
     * @param FieldLevelSecurityPolicy|null $policy
     * @return ArrayClass<mixed>
     * @throws Exception
     */
    private function rows(FetchRequest $request, ?FieldLevelSecurityPolicy $policy = null): ArrayClass
    {
        return new ReadPersistentSpaceOperation($this->context, $policy ?? $this->policy(), $request)->perform();
    }

    /**
     * @param ArrayClass<mixed> $rows
     * @return ArrayClass<array<string, mixed>>
     * @throws JsonException
     */
    private function decoded(ArrayClass $rows): ArrayClass
    {
        return new ArrayClass(json_decode(json_encode($rows->array, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $entityName
     * @param string $name
     * @param array<string, mixed> $values
     * @param FieldLevelSecurityPolicy|null $policy
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function update(string $entityName, string $name, array $values, ?FieldLevelSecurityPolicy $policy = null): Dictionary
    {
        return new UpdatePersistentSpaceOperation($this->context, $policy ?? $this->policy(), $this->description($entityName), $this->ids[$name], Dictionary::dictionaryWithArray($values))->perform();
    }

    /**
     * @param string $entityName
     * @param array<string, mixed> $values
     * @return Dictionary<mixed>
     * @throws Exception
     */
    private function create(string $entityName, array $values): Dictionary
    {
        $this->assertArrayNotHasKey(ManagedObjectObjectIDKey, $values);
        return new CreatePersistentSpaceOperation($this->context, $this->policy(), $this->description($entityName), Dictionary::dictionaryWithArray($values))->perform();
    }

    private function policy(bool $isSecurityEnabled = true, string ...$scopes): FieldLevelSecurityPolicy
    {
        return new FieldLevelSecurityPolicy(new AuthorizationContext($this->ada, new ArrayClass($scopes), $isSecurityEnabled));
    }
}
