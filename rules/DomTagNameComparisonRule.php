<?php

declare(strict_types=1);

namespace RSSBridge\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Switch_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * Flags comparisons of Dom\Element::$tagName or Dom\Element::$nodeName against
 * literals containing lowercase letters.
 *
 * In PHP 8.4+ \Dom\HTMLDocument, tagName and nodeName are UPPERCASE ('DIV', 'H2')
 * per the WHATWG DOM spec, so `$el->tagName === 'div'` is always false.
 * Use $node->localName (always lowercase).
 *
 * nodeName is flagged only when the variable is typed as \Dom\Element (for elements
 * nodeName === tagName); on broader \Dom\Node it may legitimately be '#text',
 * '#comment', a doctype name, etc. Literals starting with '#' (special node names)
 * are always exempt.
 *
 * Covers: ===, ==, !==, !=, in_array() needles, match() arms, switch() cases,
 * and nullsafe fetches (?->tagName / ?->nodeName).
 * Does NOT track variable indirection ($t = $el->tagName; $t === 'div') — use the grep pass.
 *
 * XML documents (\Dom\XMLDocument) preserve the original tag case, so lowercase
 * comparisons are legitimate there. Such contexts are exempt: classes extending
 * FeedExpander, and any file that references \Dom\XMLDocument. For rare mixed
 * HTML/XML files, suppress individual lines with an ignore comment for the
 * dom.tagNameLowercaseComparison identifier.
 *
 * @implements Rule<Node>
 */
final class DomTagNameComparisonRule implements Rule
{
    /**
     * @var array<string, bool>
     */
    private static array $xmlFiles = [];

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($this->isXmlContext($scope) === true) {
            return [];
        }
        if ($node instanceof BinaryOp) {
            return $this->processBinaryOp($node, $scope);
        }
        if ($node instanceof FuncCall) {
            return $this->processInArray($node, $scope);
        }
        if ($node instanceof Match_) {
            return $this->processMatch($node, $scope);
        }
        if ($node instanceof Switch_) {
            return $this->processSwitch($node, $scope);
        }
        return [];
    }

    private function isXmlContext(Scope $scope): bool
    {
        $classReflection = $scope->getClassReflection();
        while ($classReflection !== null) {
            if ($classReflection->getName() === 'RSSBridge\FeedExpander') {
                return true;
            }
            $classReflection = $classReflection->getParentClass();
        }

        $file = $scope->getFile();
        if (isset(self::$xmlFiles[$file]) === false) {
            $contents = is_readable($file) === true ? file_get_contents($file) : false;
            self::$xmlFiles[$file] = is_string($contents) === true && str_contains($contents, 'Dom\XMLDocument') === true;
        }

        return self::$xmlFiles[$file];
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processBinaryOp(BinaryOp $node, Scope $scope): array
    {
        if (
            $node instanceof BinaryOp\Identical === false
            && $node instanceof BinaryOp\Equal === false
            && $node instanceof BinaryOp\NotIdentical === false
            && $node instanceof BinaryOp\NotEqual === false
        ) {
            return [];
        }

        foreach ([[$node->left, $node->right], [$node->right, $node->left]] as [$fetch, $literal]) {
            if (
                $literal instanceof String_
                && $this->isTagNameFetch($fetch, $scope) === true
                && $this->isFlaggableLiteral($literal->value) === true
            ) {
                return [$this->error($literal->value)];
            }
        }
        return [];
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processInArray(FuncCall $node, Scope $scope): array
    {
        if ($node->name instanceof Name === false || strtolower($node->name->toString()) !== 'in_array') {
            return [];
        }
        $args = $node->getArgs();
        if (count($args) < 2) {
            return [];
        }
        $needle = $args[0]->value;
        $haystack = $args[1]->value;
        if ($this->isTagNameFetch($needle, $scope) === false) {
            return [];
        }
        if ($haystack instanceof Array_ === false) {
            return [];
        }
        foreach ($haystack->items as $item) {
            if ($item->value instanceof String_ && $this->isFlaggableLiteral($item->value->value) === true) {
                return [$this->error($item->value->value)];
            }
        }
        return [];
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processMatch(Match_ $node, Scope $scope): array
    {
        if ($this->isTagNameFetch($node->cond, $scope) === false) {
            return [];
        }
        foreach ($node->arms as $arm) {
            if ($arm->conds === null) {
                continue;
            }
            foreach ($arm->conds as $cond) {
                if ($cond instanceof String_ && $this->isFlaggableLiteral($cond->value) === true) {
                    return [$this->error($cond->value)];
                }
            }
        }
        return [];
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processSwitch(Switch_ $node, Scope $scope): array
    {
        if ($this->isTagNameFetch($node->cond, $scope) === false) {
            return [];
        }
        foreach ($node->cases as $case) {
            if ($case->cond instanceof String_ && $this->isFlaggableLiteral($case->cond->value) === true) {
                return [$this->error($case->cond->value)];
            }
        }
        return [];
    }

    private function isTagNameFetch(Node $node, Scope $scope): bool
    {
        if ($node instanceof PropertyFetch === false && $node instanceof NullsafePropertyFetch === false) {
            return false;
        }
        return $this->isDomTagNameFetch($node, $scope);
    }

    private function isDomTagNameFetch(PropertyFetch|NullsafePropertyFetch $node, Scope $scope): bool
    {
        if ($node->name instanceof Identifier === false) {
            return false;
        }
        $property = $node->name->toString();
        if ($property !== 'tagName' && $property !== 'nodeName') {
            return false;
        }

        $varType = TypeCombinator::removeNull($scope->getType($node->var));
        $element = new ObjectType('Dom\Element');

        if ($property === 'nodeName') {
            return $element->isSuperTypeOf($varType)->yes() === true;
        }

        $domNode = new ObjectType('Dom\Node');
        return $element->isSuperTypeOf($varType)->yes() === true
            || $domNode->isSuperTypeOf($varType)->yes() === true
            || $varType->isSuperTypeOf($element)->yes() === true;
    }

    private function isFlaggableLiteral(string $value): bool
    {
        return $this->hasLowercase($value) === true && str_starts_with($value, '#') === false;
    }

    private function hasLowercase(string $value): bool
    {
        return $value !== '' && $value !== strtoupper($value);
    }

    private function error(string $literal): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(sprintf(
            'Comparing tagName/nodeName to "%s" will always fail for HTML documents: in PHP 8.4+ \Dom\HTMLDocument tag names are UPPERCASE ("%s"). Use $node->localName (always lowercase) instead.',
            $literal,
            strtoupper($literal)
        ))
            ->identifier('dom.tagNameLowercaseComparison')
            ->tip('Replace ->tagName/->nodeName with ->localName, or wrap with strtolower(). See https://wiki.php.net/rfc/domdocument_html5_parser')
            ->build();
    }
}
