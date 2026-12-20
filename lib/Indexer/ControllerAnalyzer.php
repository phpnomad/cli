<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\IndexedClass;
use PHPNomad\Cli\Indexer\Models\ResolvedController;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

class ControllerAnalyzer
{
    protected const METHOD_MAP = [
        'Get' => 'GET',
        'Post' => 'POST',
        'Put' => 'PUT',
        'Delete' => 'DELETE',
        'Patch' => 'PATCH',
        'Options' => 'OPTIONS',
    ];

    protected const WITH_ENDPOINT_BASE = 'PHPNomad\\Rest\\Traits\\WithEndpointBase';
    protected const HAS_MIDDLEWARE = 'PHPNomad\\Rest\\Interfaces\\HasMiddleware';
    protected const HAS_VALIDATIONS = 'PHPNomad\\Rest\\Interfaces\\HasValidations';
    protected const HAS_INTERCEPTORS = 'PHPNomad\\Rest\\Interfaces\\HasInterceptors';

    /**
     * Read a controller's endpoint and method, its own or its parents'.
     */
    public function analyze(IndexedClass $class, ClassSource $source): ResolvedController
    {
        if ($source->node($class->fqcn) === null) {
            return $this->unresolved($class);
        }

        $interfaces = $source->interfaces($class->fqcn);
        $usesEndpointBase = in_array(self::WITH_ENDPOINT_BASE, $source->traits($class->fqcn), true);
        $hasMiddleware = in_array(self::HAS_MIDDLEWARE, $interfaces, true);
        $hasValidations = in_array(self::HAS_VALIDATIONS, $interfaces, true);
        $hasInterceptors = in_array(self::HAS_INTERCEPTORS, $interfaces, true);

        $endpoint = null;
        $endpointTail = null;

        if ($usesEndpointBase) {
            $endpointTail = $this->extractEndpoint($source->method($class->fqcn, 'getEndpointTail'), $class->fqcn, $source);
        } else {
            $endpoint = $this->extractEndpoint($source->method($class->fqcn, 'getEndpoint'), $class->fqcn, $source);
        }

        $method = $this->extractMethod($source->method($class->fqcn, 'getMethod'));

        return new ResolvedController(
            $class->fqcn,
            $class->file,
            $endpoint,
            $endpointTail,
            $method,
            $usesEndpointBase,
            $hasMiddleware,
            $hasValidations,
            $hasInterceptors
        );
    }

    /**
     * Extract an endpoint from the first return that gives a string.
     */
    protected function extractEndpoint(?Stmt\ClassMethod $method, string $class, ClassSource $source): ?string
    {
        foreach ($method->stmts ?? [] as $stmt) {
            if (!$stmt instanceof Stmt\Return_ || $stmt->expr === null) {
                continue;
            }

            $endpoint = $this->stringValue($stmt->expr, $class, $source);

            if ($endpoint !== null) {
                return $endpoint;
            }
        }

        return null;
    }

    /**
     * A string literal, a class constant that holds one, or the last readable
     * part of a concatenation. `$this->config->getEndpointBase() . '/generate'`
     * gives '/generate'.
     */
    protected function stringValue(Expr $expr, string $class, ClassSource $source): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = $this->stringValue($expr->left, $class, $source);
            $right = $this->stringValue($expr->right, $class, $source);

            // Two readable halves make the whole string, as `self::BASE . '/rules'` does.
            return $left !== null && $right !== null ? $left . $right : ($right ?? $left);
        }

        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier) {
            $owner = $expr->class->isSpecialClassName() ? $class : $expr->class->toString();
            $constant = $source->constant($owner, $expr->name->name);

            return $constant === null ? null : $this->stringValue($constant, $owner, $source);
        }

        return null;
    }

    /**
     * Extract the HTTP method from getMethod() return value.
     */
    protected function extractMethod(?Stmt\ClassMethod $method): string
    {
        if ($method === null || $method->stmts === null) {
            return 'UNKNOWN';
        }

        foreach ($method->stmts as $stmt) {
            if (!$stmt instanceof Stmt\Return_ || $stmt->expr === null) {
                continue;
            }

            // String literal: return 'GET';
            if ($stmt->expr instanceof Node\Scalar\String_) {
                return strtoupper($stmt->expr->value);
            }

            // Class constant: return Method::Get;
            if ($stmt->expr instanceof Expr\ClassConstFetch
                && $stmt->expr->name instanceof Node\Identifier
            ) {
                $constName = $stmt->expr->name->name;

                return self::METHOD_MAP[$constName] ?? strtoupper($constName);
            }
        }

        return 'UNKNOWN';
    }

    protected function unresolved(IndexedClass $class): ResolvedController
    {
        return new ResolvedController(
            $class->fqcn,
            $class->file,
            null,
            null,
            'UNKNOWN',
            false,
            false,
            false,
            false
        );
    }
}
