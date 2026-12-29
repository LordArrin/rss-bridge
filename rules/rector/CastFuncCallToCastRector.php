<?php

declare(strict_types=1);

namespace RSSBridge\Rector\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Cast\Double;
use PhpParser\Node\Expr\Cast\Int_;
use PhpParser\Node\Expr\Cast\String_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Rector\Rector\AbstractRector;
use Rector\RuleDoc\CodeSample\CodeSample;
use Rector\RuleDoc\RuleDefinition;

final class CastFuncCallToCastRector extends AbstractRector
{
    /** @api */
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Replace intval()/strval()/floatval()/doubleval() calls with native casts', [
            new CodeSample(
                <<<'CODE_SAMPLE'
$int = intval($value);
$string = strval($value);
$float = floatval($value);
$double = doubleval($value);
CODE_SAMPLE
                ,
                <<<'CODE_SAMPLE'
$int = (int) $value;
$string = (string) $value;
$float = (float) $value;
$double = (float) $value;
CODE_SAMPLE
            ),
        ]);
    }

    public function getNodeTypes(): array
    {
        return [FuncCall::class];
    }

    public function refactor(Node $node): ?Node
    {
        if (($node instanceof FuncCall) === false) {
            return null;
        }
        if ($node->isPartialFunctionApplication() === true) {
            return null;
        }
        if (($node->name instanceof Name) === false) {
            return null;
        }
        $args = $node->getArgs();
        if (count($args) !== 1) {
            return null;
        }
        if ($args[0]->unpack === true) {
            return null;
        }
        $expr = $args[0]->value;
        if ($this->isName($node, 'intval') === true) {
            return new Int_($expr);
        }
        if ($this->isName($node, 'strval') === true) {
            return new String_($expr);
        }
        if ($this->isName($node, 'floatval') === true || $this->isName($node, 'doubleval') === true) {
            return new Double($expr, ['kind' => Double::KIND_FLOAT]);
        }
        return null;
    }
}
