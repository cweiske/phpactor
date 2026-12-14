<?php

namespace Phpactor\Extension\Pest\Tests\Unit\CodeTransform;

use Generator;
use Phpactor\Extension\Pest\CodeTransform\PestTestFileExemption;
use Phpactor\TestUtils\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PestTestFileExemptionTest extends TestCase
{
    #[DataProvider('provideFiles')]
    public function testIsExempt(string $manifest, string $path, bool $expected): void
    {
        $workspace = Workspace::create(__DIR__ . '/../../Workspace/exemption');
        $workspace->reset();
        $workspace->loadManifest($manifest);

        self::assertSame(
            $expected,
            (new PestTestFileExemption())->isExempt($workspace->path($path))
        );
    }

    /**
     * @return Generator<string,array{string,string,bool}>
     */
    public static function provideFiles(): Generator
    {
        $phpunitProject = <<<'EOT'
            // File: phpunit.xml
            <phpunit/>
            EOT;

        yield 'file in tests/' => [$phpunitProject, 'tests/Feature/Models/UserTest.php', true];
        yield 'file directly in tests/' => [$phpunitProject, 'tests/Pest.php', true];
        yield 'file in Tests/' => [$phpunitProject, 'Tests/Unit/FooTest.php', false];
        yield 'file in src/' => [$phpunitProject, 'src/Models/User.php', false];
        yield 'nested tests directory' => [$phpunitProject, 'src/tests/Foo.php', false];
        yield 'similar directory name' => [$phpunitProject, 'tests-old/Foo.php', false];
        yield 'phpunit.xml.dist' => [
            <<<'EOT'
                // File: phpunit.xml.dist
                <phpunit/>
                EOT,
            'tests/FooTest.php',
            true,
        ];
        yield 'closest phpunit.xml wins' => [
            <<<'EOT'
                // File: phpunit.xml
                <phpunit/>
                // File: packages/foo/phpunit.xml
                <phpunit/>
                EOT,
            'packages/foo/tests/FooTest.php',
            true,
        ];
        yield 'tests of outer project when inner package has phpunit.xml' => [
            <<<'EOT'
                // File: tests/phpunit.xml
                <phpunit/>
                EOT,
            'tests/FooTest.php',
            false,
        ];
        yield 'no phpunit.xml' => [
            <<<'EOT'
                // File: composer.json
                {}
                EOT,
            'tests/FooTest.php',
            false,
        ];
    }
}
