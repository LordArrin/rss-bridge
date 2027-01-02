<?php

declare(strict_types=1);

namespace RSSBridge\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Expr\ShellExec;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<Node>
 */
final class ForbidLanguageConstructsRule implements Rule
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Eval_) {
            return [
                RuleErrorBuilder::message('eval() is forbidden.')
                    ->identifier('php.forbiddenLanguageConstruct')
                    ->build(),
            ];
        }
        if ($node instanceof ShellExec) {
            return [
                RuleErrorBuilder::message('Shell execution via backticks is forbidden.')
                    ->identifier('php.forbiddenLanguageConstruct')
                    ->build(),
            ];
        }
        if ($node instanceof Print_) {
            return [
                RuleErrorBuilder::message('print is forbidden; use echo instead.')
                    ->identifier('php.forbiddenLanguageConstruct')
                    ->build(),
            ];
        }
        return [];
    }
}
