<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\ConstructorParam;
use PHPNomad\Cli\Indexer\Models\ProjectIndex;
use PHPNomad\Cli\Indexer\Models\ResolvedController;

/**
 * Compares two indexes of one project and says what changed in its structure.
 */
class ChangeFacts
{
    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    public function between(ProjectIndex $before, ProjectIndex $after): array
    {
        return array_merge(
            $this->routes($before, $after),
            $this->tables($before, $after),
            $this->events($before, $after),
            $this->bindings($before, $after),
            $this->constructors($before, $after),
            $this->unusedClasses($before, $after)
        );
    }

    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function routes(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];
        [$old, $new] = [$before->resolvedControllers, $after->resolvedControllers];

        foreach (array_diff_key($new, $old) as $name => $route) {
            $facts[] = $this->fact('route added', $name, $this->route($route) . ($route->hasMiddleware ? '' : ', with no middleware'), $route->file);
        }

        foreach (array_diff_key($old, $new) as $name => $route) {
            $facts[] = $this->fact('route removed', $name, $this->route($route), $route->file);
        }

        foreach (array_intersect_key($new, $old) as $name => $route) {
            if ($this->route($old[$name]) !== $this->route($route)) {
                $facts[] = $this->fact('route changed', $name, $this->route($old[$name]) . ' is now ' . $this->route($route), $route->file);
            }

            foreach (['hasMiddleware' => 'middleware', 'hasValidations' => 'validations'] as $property => $label) {
                if ($old[$name]->$property && !$route->$property) {
                    $facts[] = $this->fact("route lost its $label", $name, $this->route($route), $route->file);
                }
            }
        }

        return $facts;
    }

    protected function route(ResolvedController $route): string
    {
        $path = $route->endpoint ?? ($route->usesEndpointBase ? '{base}' . $route->endpointTail : '(path not resolved)');

        return $route->method . ' ' . $path;
    }

    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function tables(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];
        [$old, $new] = [$before->resolvedTables, $after->resolvedTables];

        foreach (array_diff_key($new, $old) as $name => $table) {
            $facts[] = $this->fact('table added', $name, ($table->tableName ?? 'name not resolved') . ', ' . count($table->columns) . ' columns', $table->file);
        }

        foreach (array_diff_key($old, $new) as $name => $table) {
            $facts[] = $this->fact('table removed', $name, $table->tableName ?? 'name not resolved', $table->file);
        }

        foreach (array_intersect_key($new, $old) as $name => $table) {
            $was = $this->columns($old[$name]->columns);
            $is = $this->columns($table->columns);

            foreach (array_diff_key($is, $was) as $column => $definition) {
                $facts[] = $this->fact('column added', $name, trim("$column $definition"), $table->file);
            }

            foreach (array_diff_key($was, $is) as $column => $definition) {
                $facts[] = $this->fact('column removed', $name, trim("$column $definition"), $table->file);
            }

            foreach (array_intersect_key($is, $was) as $column => $definition) {
                if ($was[$column] !== $definition) {
                    $facts[] = $this->fact('column changed', $name, "$column: {$was[$column]} is now $definition", $table->file);
                }
            }
        }

        return $facts;
    }

    /**
     * @param array<array<string, mixed>> $columns
     * @return array<string, string> Definitions keyed by column name
     */
    protected function columns(array $columns): array
    {
        $definitions = [];

        foreach ($columns as $column) {
            $type = ($column['type'] ?? '') . (($column['typeArgs'] ?? null) === null ? '' : json_encode($column['typeArgs']));
            $attributes = array_map(fn($value) => is_string($value) ? $value : (string) json_encode($value), $column['attributes'] ?? []);
            $definitions[(string) ($column['name'] ?? $column['factory'] ?? '?')] = trim($type . ' ' . implode(' ', $attributes));
        }

        return $definitions;
    }

    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function events(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];
        [$old, $new] = [$before->resolvedEvents, $after->resolvedEvents];

        foreach (array_diff_key($new, $old) as $name => $event) {
            $facts[] = $this->fact('event added', $name, $event->eventId ?? 'id not resolved', $event->file);
        }

        foreach (array_diff_key($old, $new) as $name => $event) {
            $facts[] = $this->fact('event removed', $name, $event->eventId ?? 'id not resolved', $event->file);
        }

        foreach (array_intersect_key($new, $old) as $name => $event) {
            if ($old[$name]->eventId !== $event->eventId) {
                $facts[] = $this->fact('event id changed', $name, "{$old[$name]->eventId} is now {$event->eventId}", $event->file);
            }

            if ($old[$name]->properties != $event->properties) {
                $facts[] = $this->fact('event payload changed', $name, $event->eventId ?? 'id not resolved', $event->file);
            }
        }

        return $facts;
    }

    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function bindings(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];
        [$old, $new] = [$this->boundClasses($before), $this->boundClasses($after)];

        foreach ($new + $old as $abstract => $ignored) {
            $was = $old[$abstract] ?? null;
            $is = $new[$abstract] ?? null;

            if ($was === $is) {
                continue;
            }

            $facts[] = match (null) {
                $was => $this->fact('binding added', $abstract, "to $is"),
                $is => $this->fact('binding removed', $abstract, "was $was"),
                default => $this->fact('binding changed', $abstract, "$was is now $is"),
            };
        }

        return $facts;
    }

    /**
     * @return array<string, string> Concrete names keyed by what they're bound to
     */
    protected function boundClasses(ProjectIndex $index): array
    {
        $concretes = [];

        foreach ($index->initializers as $initializer) {
            foreach ($initializer->classDefinitions as $binding) {
                foreach ($binding->abstracts as $abstract) {
                    $concretes[$abstract][$binding->concrete] = true;
                }
            }
        }

        foreach ($concretes as $abstract => $names) {
            ksort($names);
            $concretes[$abstract] = implode(' or ', array_keys($names));
        }

        return $concretes;
    }

    /**
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function constructors(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];
        $describe = fn(ConstructorParam $param): string => trim(($param->type ?? '') . ' $' . $param->name);

        // An event's constructor is its payload, which events() covers.
        foreach (array_diff_key(array_intersect_key($after->classes, $before->classes), $after->resolvedEvents) as $name => $class) {
            $was = array_map($describe, $before->classes[$name]->constructorParams);
            $is = array_map($describe, $class->constructorParams);

            if ($was === $is) {
                continue;
            }

            $parts = [];

            foreach (['gained' => array_diff($is, $was), 'lost' => array_diff($was, $is)] as $verb => $params) {
                if ($params !== []) {
                    $parts[] = $verb . ' ' . implode(', ', $params);
                }
            }

            $users = count($this->users($after, $name));
            $facts[] = $this->fact('constructor changed', $name, ($parts === [] ? 'new order' : implode(', ', $parts)) . ". Classes that use it: $users", $class->file);
        }

        return $facts;
    }

    /**
     * A new class nothing uses, such as a controller no initializer names, and
     * a class whose last use this change removed.
     *
     * @return list<array{kind: string, subject: string, detail: string, file: ?string}>
     */
    protected function unusedClasses(ProjectIndex $before, ProjectIndex $after): array
    {
        $facts = [];

        foreach ($after->classes as $name => $class) {
            if ($this->users($after, $name) !== []) {
                continue;
            }

            if (!isset($before->classes[$name])) {
                $facts[] = $this->fact('new class nothing uses', $name, '', $class->file);
            } elseif ($this->users($before, $name) !== []) {
                $facts[] = $this->fact('class nothing uses any more', $name, 'used before by ' . implode(', ', $this->users($before, $name)), $class->file);
            }
        }

        return $facts;
    }

    /**
     * @return string[]
     */
    protected function users(ProjectIndex $index, string $name): array
    {
        return array_values(array_unique(array_map(fn($edge) => $edge->fqcn, $index->dependentsMap[$name]->edges ?? [])));
    }

    /**
     * @return array{kind: string, subject: string, detail: string, file: ?string}
     */
    protected function fact(string $kind, string $subject, string $detail, ?string $file = null): array
    {
        return ['kind' => $kind, 'subject' => $subject, 'detail' => $detail, 'file' => $file];
    }
}
