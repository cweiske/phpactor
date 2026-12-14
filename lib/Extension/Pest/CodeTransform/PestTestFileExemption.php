<?php

namespace Phpactor\Extension\Pest\CodeTransform;

use Phpactor\CodeTransform\Adapter\TolerantParser\ClassToFile\Transformer\ClassNameFixerExemption;

/**
 * Pest test files contain function calls like it() and test()
 * instead of a test case class, so they do not need a PSR namespace.
 *
 * All files in the "tests" directory next to the closest
 * phpunit.xml (or phpunit.xml.dist) are considered to be Pest test files.
 */
class PestTestFileExemption implements ClassNameFixerExemption
{
    private const PHPUNIT_CONFIG_FILES = ['phpunit.xml', 'phpunit.xml.dist'];
    private const TEST_DIRECTORY = 'tests';

    /**
     * @var array<string,bool> directory => contains a phpunit config file
     */
    private array $hasPhpunitConfig = [];

    public function isExempt(string $path): bool
    {
        $directory = dirname($path);
        while (true) {
            if ($this->hasPhpunitConfig($directory)) {
                return $this->isInTestDirectory($path, $directory);
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                return false;
            }
            $directory = $parent;
        }
    }

    private function isInTestDirectory(string $path, string $projectDirectory): bool
    {
        return str_starts_with($path, rtrim($projectDirectory, '/') . '/' . self::TEST_DIRECTORY . '/');
    }

    private function hasPhpunitConfig(string $directory): bool
    {
        if (isset($this->hasPhpunitConfig[$directory])) {
            return $this->hasPhpunitConfig[$directory];
        }

        foreach (self::PHPUNIT_CONFIG_FILES as $configFile) {
            if (file_exists($directory . '/' . $configFile)) {
                return $this->hasPhpunitConfig[$directory] = true;
            }
        }

        return $this->hasPhpunitConfig[$directory] = false;
    }
}
