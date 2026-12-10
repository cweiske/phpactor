<?php

namespace Phpactor\Extension\Pest\WorseReflection;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\Expression\CallExpression;
use Microsoft\PhpParser\Node\Expression\MemberAccessExpression;
use Microsoft\PhpParser\Node\Expression\ScopedPropertyAccessExpression;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\Node\SourceFileNode;
use Microsoft\PhpParser\Node\Statement\ExpressionStatement;
use Microsoft\PhpParser\Node\Statement\NamespaceDefinition;
use Microsoft\PhpParser\Node\StringLiteral;
use Microsoft\PhpParser\Parser;
use Microsoft\PhpParser\Token;
use Phpactor\TextDocument\TextDocumentUri;
use Phpactor\WorseReflection\Core\Exception\NotFound;
use Phpactor\WorseReflection\Core\Reflection\ReflectionClass;
use Phpactor\WorseReflection\Reflector;
use Throwable;

/**
 * Determine the class that Pest binds to test closures (i.e. the type of $this).
 *
 * The test case class is configured with either
 *
 * - `uses(Foo::class)` or `pest()->extend(Foo::class)` in the test file itself, or
 * - `uses(Foo::class)->in('Feature')` or `pest()->extend(Foo::class)->in('Feature')`
 *   in the `Pest.php` file of the test directory.
 *
 * Pest's default test case class is used if nothing has been configured.
 */
class PestTestCaseResolver
{
    public const DEFAULT_TEST_CASE = 'PHPUnit\Framework\TestCase';
    private const PEST_FILE = 'Pest.php';

    /**
     * @var array<string,array{int,list<array{list<string>,list<string>}>}>
     */
    private array $pestFileCache = [];

    public function __construct(private Parser $parser = new Parser())
    {
    }

    public function resolve(Reflector $reflector, Node $node): string
    {
        foreach ($this->configurationCalls($node->getRoot()) as $call) {
            if ($call['in'] !== []) {
                continue;
            }
            if (null !== $class = $this->selectClass($reflector, $call['classes'])) {
                return $class;
            }
        }

        $path = $this->pathOf($node);
        if (null === $path) {
            return self::DEFAULT_TEST_CASE;
        }

        $pestFile = $this->findPestFile(dirname($path));
        if (null === $pestFile) {
            return self::DEFAULT_TEST_CASE;
        }

        foreach ($this->pestFileConfiguration($pestFile) as [$classes, $directories]) {
            if (!$this->pathMatches(dirname($pestFile), $directories, $path)) {
                continue;
            }
            if (null !== $class = $this->selectClass($reflector, $classes)) {
                return $class;
            }
        }

        return self::DEFAULT_TEST_CASE;
    }

    /**
     * Return the configuration calls at the top level of the given file.
     *
     * @return list<array{classes:list<string>,in:list<string>}>
     */
    private function configurationCalls(SourceFileNode $root): array
    {
        $calls = [];
        foreach ($this->topLevelStatements($root) as $statement) {
            if (!$statement instanceof ExpressionStatement) {
                continue;
            }
            $expression = $statement->expression;
            if (!$expression instanceof CallExpression) {
                continue;
            }
            $call = $this->parseCallChain($expression);
            if ($call['classes'] === []) {
                continue;
            }
            $calls[] = $call;
        }

        return $calls;
    }

    /**
     * @return iterable<Node>
     */
    private function topLevelStatements(SourceFileNode $root): iterable
    {
        foreach ($root->statementList as $statement) {
            if ($statement instanceof NamespaceDefinition) {
                if ($statement->compoundStatementOrSemicolon instanceof Node) {
                    yield from $statement->compoundStatementOrSemicolon->getChildNodes();
                }
                continue;
            }
            yield $statement;
        }
    }

    /**
     * Walk a call chain such as `pest()->extend(A::class)->use(B::class)->in('Feature')`
     * and collect the classes and directories.
     *
     * @return array{classes:list<string>,in:list<string>}
     */
    private function parseCallChain(CallExpression $call): array
    {
        $classes = [];
        $directories = [];
        $isPest = false;

        $expression = $call;
        while ($expression instanceof CallExpression) {
            $callable = $expression->callableExpression;

            if ($callable instanceof QualifiedName) {
                $name = strtolower(ltrim((string) $callable->getText(), '\\'));
                if (in_array($name, ['uses', 'pest\\uses'], true)) {
                    $classes = array_merge($this->classArguments($expression), $classes);
                    $isPest = true;
                }
                if (in_array($name, ['pest', 'pest\\pest'], true)) {
                    $isPest = true;
                }
                break;
            }

            if (!$callable instanceof MemberAccessExpression) {
                break;
            }

            $method = strtolower((string) $callable->memberName->getText($callable->getFileContents()));
            if ($method === 'extend' || $method === 'use') {
                $classes = array_merge($this->classArguments($expression), $classes);
            }
            if ($method === 'in') {
                $directories = array_merge($directories, $this->stringArguments($expression));
            }

            $expression = $callable->dereferencableExpression;
        }

        if (!$isPest) {
            return ['classes' => [], 'in' => []];
        }

        return ['classes' => $classes, 'in' => $directories];
    }

    /**
     * @return list<string>
     */
    private function classArguments(CallExpression $call): array
    {
        $classes = [];
        foreach ($this->arguments($call) as $argument) {
            $expression = $argument->expression;
            if ($expression instanceof ScopedPropertyAccessExpression) {
                $qualifier = $expression->scopeResolutionQualifier;
                $memberName = $expression->memberName;
                if (!$qualifier instanceof QualifiedName || !$memberName instanceof Token) {
                    continue;
                }
                if (strtolower((string) $memberName->getText($expression->getFileContents())) !== 'class') {
                    continue;
                }
                $classes[] = ltrim((string) $qualifier->getResolvedName(), '\\');
                continue;
            }
            if ($expression instanceof StringLiteral) {
                $classes[] = ltrim($expression->getStringContentsText(), '\\');
            }
        }

        return $classes;
    }

    /**
     * @return list<string>
     */
    private function stringArguments(CallExpression $call): array
    {
        $strings = [];
        foreach ($this->arguments($call) as $argument) {
            if ($argument->expression instanceof StringLiteral) {
                $strings[] = $argument->expression->getStringContentsText();
            }
        }

        return $strings;
    }

    /**
     * @return list<ArgumentExpression>
     */
    private function arguments(CallExpression $call): array
    {
        if (null === $call->argumentExpressionList) {
            return [];
        }

        return array_values(array_filter(
            iterator_to_array($call->argumentExpressionList->getElements(), false),
            fn ($element) => $element instanceof ArgumentExpression
        ));
    }

    /**
     * Pick the first argument which is a class (and not a trait or interface).
     * If none of the classes can be reflected, fall back to the first one.
     *
     * @param list<string> $classes
     */
    private function selectClass(Reflector $reflector, array $classes): ?string
    {
        $unknown = null;
        foreach ($classes as $class) {
            try {
                if ($reflector->reflectClassLike($class) instanceof ReflectionClass) {
                    return $class;
                }
            } catch (NotFound) {
                $unknown ??= $class;
            }
        }

        return $unknown;
    }

    private function pathOf(Node $node): ?string
    {
        $uri = $node->getUri();
        if (null === $uri || $uri === '') {
            return null;
        }

        try {
            $uri = TextDocumentUri::fromString($uri);
        } catch (Throwable) {
            return null;
        }

        if ($uri->scheme() !== 'file') {
            return null;
        }

        return $uri->path();
    }

    private function findPestFile(string $directory): ?string
    {
        while (true) {
            $candidate = $directory . '/' . self::PEST_FILE;
            if (is_file($candidate)) {
                return $candidate;
            }

            // do not leave the project
            if (file_exists($directory . '/composer.json')) {
                return null;
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                return null;
            }
            $directory = $parent;
        }
    }

    /**
     * @return list<array{list<string>,list<string>}>
     */
    private function pestFileConfiguration(string $pestFile): array
    {
        $mtime = (int) @filemtime($pestFile);
        if (isset($this->pestFileCache[$pestFile]) && $this->pestFileCache[$pestFile][0] === $mtime) {
            return $this->pestFileCache[$pestFile][1];
        }

        $contents = @file_get_contents($pestFile);
        $configuration = [];
        if (false !== $contents) {
            $root = $this->parser->parseSourceFile($contents);
            foreach ($this->configurationCalls($root) as $call) {
                if ($call['in'] === []) {
                    continue;
                }
                $configuration[] = [$call['classes'], $call['in']];
            }
        }

        $this->pestFileCache[$pestFile] = [$mtime, $configuration];

        return $configuration;
    }

    /**
     * @param list<string> $directories
     */
    private function pathMatches(string $baseDirectory, array $directories, string $path): bool
    {
        foreach ($directories as $directory) {
            $pattern = str_starts_with($directory, '/')
                ? rtrim($directory, '/')
                : $baseDirectory . '/' . trim($directory, '/');

            if ($path === $pattern || str_starts_with($path, $pattern . '/')) {
                return true;
            }
            if (fnmatch($pattern, $path) || fnmatch($pattern . '/*', $path)) {
                return true;
            }
        }

        return false;
    }
}
