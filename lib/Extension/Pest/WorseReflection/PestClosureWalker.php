<?php

namespace Phpactor\Extension\Pest\WorseReflection;

use Microsoft\PhpParser\Node;
use Microsoft\PhpParser\Node\DelimitedList\ArgumentExpressionList;
use Microsoft\PhpParser\Node\Expression\AnonymousFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\ArgumentExpression;
use Microsoft\PhpParser\Node\Expression\ArrowFunctionCreationExpression;
use Microsoft\PhpParser\Node\Expression\CallExpression;
use Microsoft\PhpParser\Node\QualifiedName;
use Microsoft\PhpParser\TokenKind;
use Phpactor\WorseReflection\Core\Inference\Frame;
use Phpactor\WorseReflection\Core\Inference\FrameResolver;
use Phpactor\WorseReflection\Core\Inference\Variable;
use Phpactor\WorseReflection\Core\Inference\Walker;
use Phpactor\WorseReflection\Core\TypeFactory;

/**
 * Pest binds the closures passed to test(), it(), beforeEach() and afterEach()
 * to the test case instance. Tell the static analyser what $this is.
 */
class PestClosureWalker implements Walker
{
    private const FUNCTIONS = [
        'test',
        'it',
        'beforeeach',
        'aftereach',
    ];

    public function __construct(private PestTestCaseResolver $testCaseResolver = new PestTestCaseResolver())
    {
    }

    public function nodeFqns(): array
    {
        return [
            AnonymousFunctionCreationExpression::class,
            ArrowFunctionCreationExpression::class,
        ];
    }

    public function enter(FrameResolver $resolver, Frame $frame, Node $node): Frame
    {
        assert(
            $node instanceof AnonymousFunctionCreationExpression ||
            $node instanceof ArrowFunctionCreationExpression
        );

        if ($node->staticModifier && $node->staticModifier->kind === TokenKind::StaticKeyword) {
            return $frame;
        }

        if (!$this->isPestClosure($node)) {
            return $frame;
        }

        $className = $this->testCaseResolver->resolve($resolver->reflector(), $node);

        $frame->locals()->set(
            (new Variable(
                'this',
                $node->getStartPosition(),
                TypeFactory::reflectedClass($resolver->reflector(), $className),
            ))->asDefinition()
        );

        return $frame;
    }

    public function exit(FrameResolver $resolver, Frame $frame, Node $node): Frame
    {
        return $frame;
    }

    private function isPestClosure(Node $node): bool
    {
        $argument = $node->parent;
        if (!$argument instanceof ArgumentExpression) {
            return false;
        }

        $argumentList = $argument->parent;
        if (!$argumentList instanceof ArgumentExpressionList) {
            return false;
        }

        $call = $argumentList->parent;
        if (!$call instanceof CallExpression) {
            return false;
        }

        $callable = $call->callableExpression;
        if (!$callable instanceof QualifiedName) {
            return false;
        }

        $name = strtolower(ltrim((string) $callable->getText(), '\\'));
        if (str_starts_with($name, 'pest\\')) {
            $name = substr($name, 5);
        }

        return in_array($name, self::FUNCTIONS, true);
    }
}
