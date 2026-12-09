<?php

namespace Phpactor\ClassMover;

use Phpactor\ClassMover\Domain\Name\FullyQualifiedName;
use Phpactor\ClassMover\Domain\ClassFinder;
use Phpactor\ClassMover\Domain\ClassReplacer;
use Phpactor\ClassMover\Domain\Reference\ClassReference;
use Phpactor\ClassMover\Domain\Reference\ImportedNameReference;
use Phpactor\CodeBuilder\Domain\Builder\SourceCodeBuilder;
use Phpactor\CodeBuilder\Domain\Updater;
use Phpactor\ClassMover\Adapter\TolerantParser\TolerantClassFinder;
use Phpactor\ClassMover\Adapter\TolerantParser\TolerantClassReplacer;
use Phpactor\CodeBuilder\Adapter\TolerantParser\TolerantUpdater;
use Phpactor\CodeBuilder\Adapter\Twig\TwigRenderer;
use Phpactor\TextDocument\TextDocumentBuilder;
use Phpactor\TextDocument\TextEdit;
use Phpactor\TextDocument\TextEdits;

class ClassMover
{
    private const NON_CLASS_NAMES = ['self', 'static', 'parent', 'true', 'false', 'null', 'array', 'callable', 'iterable', 'object', 'mixed', 'void', 'never', 'int', 'float', 'string', 'bool'];

    public function __construct(
        private ClassFinder $finder = new TolerantClassFinder(),
        private ClassReplacer $replacer = new TolerantClassReplacer(new TolerantUpdater(new TwigRenderer())),
        private Updater $updater = new TolerantUpdater(new TwigRenderer()),
    ) {
    }

    public function findReferences(string $source, string $fullyQualifiedName): FoundReferences
    {
        $source = TextDocumentBuilder::create($source)->build();
        $name = FullyQualifiedName::fromString($fullyQualifiedName);
        $references = $this->finder->findIn($source)->filterForName($name);

        return new FoundReferences($source, $name, $references);
    }

    public function replaceReferences(FoundReferences $foundReferences, string $newFullyQualifiedName): TextEdits
    {
        $newName = FullyQualifiedName::fromString($newFullyQualifiedName);
        $edits = $this->replacer->replaceReferences(
            $foundReferences->source(),
            $foundReferences->references(),
            $foundReferences->targetName(),
            $newName
        );

        $imports = $this->namesLeavingScope($foundReferences, $newName);
        if ($imports === []) {
            return $edits;
        }

        // the imports have to be added to the source *after* the namespace
        // has changed, otherwise the updater considers them to be in scope.
        $source = $foundReferences->source();
        $moved = TextDocumentBuilder::create($edits->apply($source->__toString()))->build();
        $builder = SourceCodeBuilder::create();
        foreach ($imports as $import) {
            $builder->use($import);
        }
        $updated = $this->updater->textEditsFor($builder->build(), $moved)->apply($moved->__toString());

        return TextEdits::one(TextEdit::create(0, strlen($source->__toString()), $updated));
    }

    /**
     * When the class declaration moves to another namespace, any unqualified
     * and non-imported names in the file that resolved relative to the old
     * namespace must be imported.
     */
    /**
     * @return list<string>
     */
    private function namesLeavingScope(FoundReferences $foundReferences, FullyQualifiedName $newName): array
    {
        $references = $foundReferences->references();
        $declaresTarget = false;
        foreach ($references as $reference) {
            if ($reference->isClassDeclaration()) {
                $declaresTarget = true;
                break;
            }
        }

        $oldNamespace = (string) $references->namespaceRef()->namespace();
        if (!$declaresTarget || $oldNamespace === (string) $newName->parentNamespace()) {
            return [];
        }

        $imports = [];
        foreach ($this->finder->findIn($foundReferences->source()) as $reference) {
            if (!$this->mustBeImported($reference, $oldNamespace)) {
                continue;
            }
            $imports[(string) $reference->fullName()] = true;
        }

        return array_map('strval', array_keys($imports));
    }

    private function mustBeImported(ClassReference $reference, string $oldNamespace): bool
    {
        if ($reference->isClassDeclaration() || $reference->isImport() || $reference->hasAlias()) {
            return false;
        }
        if ($reference->importedNameRef() != ImportedNameReference::none()) {
            return false;
        }

        $name = (string) $reference->name();
        if (str_contains($name, '\\')) {
            return false;
        }
        if (in_array(strtolower($name), self::NON_CLASS_NAMES, true) || strtoupper($name) === $name) {
            return false;
        }

        return (string) $reference->fullName()->parentNamespace() === $oldNamespace;
    }
}
