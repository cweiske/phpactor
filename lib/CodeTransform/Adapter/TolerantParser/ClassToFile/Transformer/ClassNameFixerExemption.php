<?php

namespace Phpactor\CodeTransform\Adapter\TolerantParser\ClassToFile\Transformer;

/**
 * Excludes files from the namespace and class name checks of
 * the ClassNameFixerTransformer, e.g. test files of frameworks
 * that do not use classes.
 */
interface ClassNameFixerExemption
{
    /**
     * @param string $path Absolute path of the file
     */
    public function isExempt(string $path): bool;
}
