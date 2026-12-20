<?php

namespace PHPNomad\Cli\Indexer\Models;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * One entry of a list read from source, or one part of it that could not be read.
 */
final class ListItem
{
    /**
     * @param ?Expr $key The entry's key, when the source gives one
     * @param Expr $value The entry, or the expression that could not be read as a list
     * @param string $source Where it was found: "inline", a method name or a variable name
     * @param bool $isResolved False when the value stands for an unknown number of entries
     * @param string $class FQCN of the class whose source holds the expression
     * @param ?ClassMethod $scope The method that holds the expression
     */
    public function __construct(
        public readonly ?Expr $key,
        public readonly Expr $value,
        public readonly string $source,
        public readonly bool $isResolved,
        public readonly string $class,
        public readonly ?ClassMethod $scope
    ) {
    }
}
