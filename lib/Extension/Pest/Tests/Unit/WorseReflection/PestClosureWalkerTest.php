<?php

namespace Phpactor\Extension\Pest\Tests\Unit\WorseReflection;

use PHPUnit\Framework\TestCase;
use Phpactor\Extension\Pest\WorseReflection\PestClosureWalker;
use Phpactor\TestUtils\Workspace;
use Phpactor\TextDocument\TextDocumentBuilder;
use Phpactor\WorseReflection\Core\Inference\Walker\TestAssertWalker;
use Phpactor\WorseReflection\ReflectorBuilder;

class PestClosureWalkerTest extends TestCase
{
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = Workspace::create(__DIR__ . '/../../Workspace');
        $this->workspace->reset();
    }

    public function testDefaultsToPhpunitTestCase(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            test('foo', function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            });
            it('foo', function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            });
            beforeEach(function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            });
            afterEach(function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            });
            EOT);
    }

    public function testArrowFunction(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            it('foo', fn () => wrAssertType('PHPUnit\Framework\TestCase', $this));
            EOT);
    }

    public function testChainedCallsAndFullyQualifiedFunction(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            namespace Foo;

            \Pest\test('foo', function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            })->with([1, 2])->skip();
            EOT);
    }

    public function testInsideDescribe(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            describe('foo', function () {
                wrAssertType('<missing>', $this);
                it('bar', function () {
                    wrAssertType('PHPUnit\Framework\TestCase', $this);
                });
            });
            EOT);
    }

    public function testIgnoresOtherFunctionsAndStaticClosures(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            foo('foo', function () {
                wrAssertType('<missing>', $this);
            });
            it('foo', static function () {
                wrAssertType('<missing>', $this);
            });
            EOT);
    }

    public function testUsesInTestFile(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            use Tests\TestCase;

            uses(TestCase::class);

            it('foo', function () {
                wrAssertType('Tests\TestCase', $this);
            });
            EOT);
    }

    public function testExtendInTestFileSkipsTraits(): void
    {
        $this->resolve(<<<'EOT'
            <?php

            namespace Tests\Feature;

            trait RefreshDatabase {}
            class TestCase {
                public function get(): string {}
            }

            pest()->use(RefreshDatabase::class)->extend(TestCase::class);

            it('foo', function () {
                wrAssertType('Tests\Feature\TestCase', $this);
                wrAssertType('string', $this->get());
            });
            EOT);
    }

    public function testPestFileWithIn(): void
    {
        $this->workspace->put('composer.json', '{}');
        $this->workspace->put('tests/Pest.php', <<<'EOT'
            <?php

            use Tests\TestCase;
            use Illuminate\Foundation\Testing\RefreshDatabase;

            pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
            uses(Tests\BrowserTestCase::class)->in('Browser', 'Other/*/Sub');
            EOT);

        $featureTest = <<<'EOT'
            <?php

            it('foo', function () {
                wrAssertType('Tests\TestCase', $this);
            });
            EOT;
        $this->resolve($featureTest, 'tests/Feature/FooSpec.php');
        $this->resolve($featureTest, 'tests/Feature/Sub/FooSpec.php');

        $this->resolve(<<<'EOT'
            <?php

            it('foo', function () {
                wrAssertType('Tests\BrowserTestCase', $this);
            });
            EOT, 'tests/Other/Bar/Sub/FooSpec.php');

        $this->resolve(<<<'EOT'
            <?php

            it('foo', function () {
                wrAssertType('PHPUnit\Framework\TestCase', $this);
            });
            EOT, 'tests/Unit/FooSpec.php');
    }

    public function testUsesInTestFileOverridesPestFile(): void
    {
        $this->workspace->put('composer.json', '{}');
        $this->workspace->put('tests/Pest.php', <<<'EOT'
            <?php

            uses(Tests\TestCase::class)->in('Feature');
            EOT);

        $this->resolve(<<<'EOT'
            <?php

            uses(Tests\OtherTestCase::class);

            it('foo', function () {
                wrAssertType('Tests\OtherTestCase', $this);
            });
            EOT, 'tests/Feature/FooSpec.php');
    }

    private function resolve(string $sourceCode, ?string $path = null): void
    {
        $builder = TextDocumentBuilder::create($sourceCode);
        if ($path !== null) {
            $this->workspace->put($path, $sourceCode);
            $builder->uri($this->workspace->path($path));
        }
        $document = $builder->build();

        $reflector = ReflectorBuilder::create()
            ->addFrameWalker(new TestAssertWalker($this))
            ->addFrameWalker(new PestClosureWalker())
            ->addSource($document)
            ->build();

        $reflector->reflectOffset($document, mb_strlen($sourceCode));
    }
}
