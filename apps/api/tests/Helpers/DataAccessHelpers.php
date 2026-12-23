<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Finds queries written outside the repositories (T-185).
 *
 * It reads source text, so it is a net with known holes. Not seen:
 *  - what a loaded model does: `save`, `update`, `delete`, `increment`, `fresh`,
 *    `load`, and reading a relation as a property;
 *  - a model or a query held under another name: `$m = new User; $m->where()`;
 *  - closures given to `with` or `load`, and builders handed in from elsewhere;
 *  - validation rules, and a connection reached without the `DB` facade's name.
 */
if (! function_exists('dataAccessIn')) {
    /** @return list<string> every query found, as written */
    function dataAccessIn(string $source): array
    {
        static $relations = null;
        $relations ??= implode('|', modelRelationNames());

        $code = stripPhpComments($source);
        $in = fn (string $namespace): bool => preg_match('/namespace\s+App\\\\'.$namespace.'\b/', $code) === 1;
        // Same name, no query: a form request's own `place()`, a page's `items()`,
        // a group's roster, the JSON Schema resolver.
        $notRelated = ($in('Http\\\\Requests') ? '(?<!\$this)' : '')
            .'(?<!\$request)(?<!\$paginator)(?<!roster\?)(?!->resolver\(\)\?->register)';
        $signedIn = $in('Models') ? 'request|auth|guard' : 'this|request|auth|guard';

        $found = [];

        // Any static call on a model, unless the model itself declares it: those
        // bodies are in app/Models, which is scanned too.
        $notQueries = ['factory', 'observe', 'withoutEvents', 'withoutSyncingToSearch'];
        foreach (modelsNamedIn($code) as $name => $class) {
            preg_match_all('/\(new\s+\\\\?'.preg_quote($name, '/').'(?:\(\))?\)\s*->\s*(?!get(?:Table|MorphClass|KeyName)\b)\w+\s*\(/', $code, $instances);
            array_push($found, ...$instances[0]);

            preg_match_all('/(?<![\w\\\\$>])\\\\?'.preg_quote($name, '/').'::(\w+)\s*\(/', $code, $calls);
            foreach ($calls[1] as $method) {
                if (! declaredByModel($class, $method) && ! in_array($method, $notQueries, true)) {
                    $found[] = $name.'::'.$method;
                }
            }
        }

        foreach ([
            '/(?:(?<!\w)(?:self|static|\$\w+|\$this->\w+)|\))::(?:query|on|where\w*|with\w*|only\w*|find\w*|first\w*|latest|oldest|count|get|pluck|create|updateOrCreate|insert\w*|upsert|destroy|all)\s*\(/',
            '/\bDB::(?:connection|table|query|select\w*|scalar|insert|update|delete|statement|affectingStatement|unprepared|cursor)\s*\(/',
            '/->new(?:Model)?Query\w*\s*\(/',
            // However it goes on: chained, assigned or passed along. Setting the
            // foreign key of a belongs-to is the exception, it runs nothing.
            '/'.$notRelated.'->(?:'.$relations.')\(\)(?!\s*->\s*(?:associate|dissociate)\b)/',
            // A relation on many models, and the signed-in user on a request.
            '/(?:\$|->)(?!(?:'.$signedIn.')\b)\w+\??->user\(\)(?!\s*->\s*(?:associate|dissociate)\b)/',
        ] as $pattern) {
            preg_match_all($pattern, $code, $matches);
            array_push($found, ...$matches[0]);
        }

        return $found;
    }

    /**
     * Model classes by the name this file calls them, aliases included.
     * Grouped imports are not read: Pint splits them.
     *
     * @return array<string, class-string<Model>>
     */
    function modelsNamedIn(string $code): array
    {
        $inModels = preg_match('/namespace\s+App\\\\Models\s*;/', $code) === 1;
        $names = [];

        foreach (modelClasses() as $class) {
            $names[$class] = $class;
            if (preg_match('/\buse\s+App\\\\Models\s*;/', $code) === 1) {
                $names['Models\\'.class_basename($class)] = $class;
            }
            if ($inModels) {
                $names[class_basename($class)] = $class;
            }
            if (preg_match('/\buse\s+'.preg_quote($class, '/').'(?:\s+as\s+(\w+))?\s*;/', $code, $import) === 1) {
                $names[$import[1] ?? class_basename($class)] = $class;
            }
        }

        return $names;
    }

    /** @return list<class-string<Model>> */
    function modelClasses(): array
    {
        static $classes = null;

        return $classes ??= collect(File::files(app_path('Models')))
            ->map(fn ($file) => 'App\\Models\\'.$file->getBasename('.php'))
            ->filter(fn (string $class) => is_subclass_of($class, Model::class))
            ->values()
            ->all();
    }

    /** @param  class-string<Model>  $class */
    function declaredByModel(string $class, string $method): bool
    {
        return method_exists($class, $method)
            && str_starts_with((string) (new ReflectionMethod($class, $method))->getFileName(), app_path());
    }

    /** @return list<string> relation methods, those that come from a package trait included */
    function modelRelationNames(): array
    {
        $names = [];
        foreach (modelClasses() as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if ($type instanceof ReflectionNamedType && is_a($type->getName(), Relation::class, true)
                    && $method->getNumberOfRequiredParameters() === 0) {
                    $names[] = $method->getName();
                }
            }
        }

        // Declared by Laravel and Sanctum traits, without a return type.
        array_push($names, 'tokens', 'notifications', 'readNotifications', 'unreadNotifications');

        return array_values(array_diff(array_unique($names), ['user']));
    }

    /**
     * What stays outside a repository for good, and why.
     *
     * @return array<string, string> path prefix => reason
     */
    function dataAccessExemptions(): array
    {
        return [
            'app/Repositories/' => 'where queries live',
            'app/Models/Builders/' => 'the query vocabulary repositories are written in',
            'app/Http/Controllers/Api/V1/HealthController.php' => 'asks whether the database answers, reads no data',
            'app/Support/Database/Constraints.php' => 'schema changes, called by migrations',
        ];
    }

    /** @return array<string, int> file, relative to the API root => queries outside a repository */
    function dataAccessOutsideRepositories(): array
    {
        $counts = [];
        foreach (phpSourcesIn([app_path()]) as $path => $source) {
            if (Str::startsWith($path, array_keys(dataAccessExemptions()))) {
                continue;
            }

            $count = count(dataAccessIn($source));
            if ($count > 0) {
                $counts[$path] = $count;
            }
        }
        ksort($counts);

        return $counts;
    }
}
