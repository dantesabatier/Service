<?php

/** @noinspection PhpInternalEntityUsedInspection */

declare(strict_types=1);

namespace Sabatier\Service;

use Override;
use Sabatier\Foundation\ArrayClass;
use Sabatier\Foundation\Dictionary;
use Sabatier\Foundation\Predicates\Expression;
use Sabatier\Foundation\Predicates\ExpressionType;
use Sabatier\Foundation\Predicates\Predicate;
use Sabatier\Foundation\Predicates\PredicateOperator;
use Sabatier\Foundation\Predicates\PredicateVisitor;
use Sabatier\Foundation\Predicates\SubqueryExpression;

/**
 * Collects the key paths a predicate or an expression reads, each one spelled from the object being evaluated: inside a `SUBQUERY`, the variable stands for the path of the collection it iterates.
 *
 * @internal
 */
final readonly class PredicateKeyPathCollector implements PredicateVisitor
{
    /** @var ArrayClass<string> */
    public ArrayClass $keyPaths;
    /** @var Dictionary<string> */
    private Dictionary $pathsByVariable;

    public function __construct()
    {
        $this->keyPaths = new ArrayClass();
        $this->pathsByVariable = new Dictionary();
    }

    #[Override]
    public function visitPredicate(Predicate $predicate): void
    {
    }

    #[Override]
    public function visitPredicateExpression(Expression $expression): void
    {
        if ($expression instanceof SubqueryExpression) {
            $this->pathsByVariable[$expression->variable] = $this->path($expression->collectionExpression);
        } elseif ($expression->expressionType === ExpressionType::keyPath) {
            $this->keyPaths->append($this->path($expression));
        }
    }

    #[Override]
    public function visitPredicateOperator(PredicateOperator $operator): void
    {
    }

    private function path(Expression $expression): string
    {
        if ($expression instanceof SubqueryExpression) {
            return $this->path($expression->collectionExpression);
        }
        if ($expression->expressionType === ExpressionType::variable) {
            return (string)$this->pathsByVariable[$expression->variable];
        }
        if ($expression->expressionType !== ExpressionType::keyPath) {
            return "";
        }
        $prefix = $expression->operand ? $this->path($expression->operand) : "";
        return $prefix === "" ? $expression->keyPath : "$prefix.$expression->keyPath";
    }
}
