<?php

namespace Phpactor\Extension\Pest;

use Phpactor\Container\Container;
use Phpactor\Container\ContainerBuilder;
use Phpactor\Container\OptionalExtension;
use Phpactor\Extension\CodeTransform\CodeTransformExtension;
use Phpactor\Extension\Pest\CodeTransform\PestTestFileExemption;
use Phpactor\Extension\Pest\WorseReflection\PestClosureWalker;
use Phpactor\Extension\Pest\WorseReflection\PestTestCaseResolver;
use Phpactor\Extension\WorseReflection\WorseReflectionExtension;
use Phpactor\MapResolver\Resolver;

class PestExtension implements OptionalExtension
{
    public const PARAM_ENABLED = 'pest.enabled';

    public function load(ContainerBuilder $container): void
    {
        $container->register(PestTestCaseResolver::class, function (Container $container) {
            return new PestTestCaseResolver();
        });

        $container->register('pest.frame_walker.closure', function (Container $container) {
            return new PestClosureWalker($container->get(PestTestCaseResolver::class));
        }, [ WorseReflectionExtension::TAG_FRAME_WALKER => [] ]);

        $container->register(PestTestFileExemption::class, function (Container $container) {
            return new PestTestFileExemption();
        }, [ CodeTransformExtension::TAG_CLASS_NAME_FIXER_EXEMPTION => [] ]);
    }

    public function configure(Resolver $schema): void
    {
    }

    public function name(): string
    {
        return 'pest';
    }
}
