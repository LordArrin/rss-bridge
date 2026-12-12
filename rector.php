<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveUnusedVariableAssignRector;
use Rector\DeadCode\Rector\BinaryOp\RemoveRedundantTypeCheckRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedConstructorParamRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector;
use Rector\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\If_\RemoveDeadInstanceOfRector;
use Rector\DeadCode\Rector\If_\RemoveTypedPropertyDeadInstanceOfRector;
use Rector\DeadCode\Rector\Stmt\RemoveNextSameValueConditionRector;
use Rector\DeadCode\Rector\StmtsAwareInterface\RemoveDeadInstanceOfAssertRector;
use Rector\Php56\Rector\FuncCall\PowToExpRector;
use Rector\Php70\Rector\If_\IfToSpaceshipRector;
use Rector\Php70\Rector\StmtsAwareInterface\IfIssetToCoalescingRector;
use Rector\Php70\Rector\Ternary\TernaryToNullCoalescingRector;
use Rector\Php70\Rector\Ternary\TernaryToSpaceshipRector;
use Rector\Php71\Rector\List_\ListToArrayDestructRector;
use Rector\Php74\Rector\Assign\NullCoalescingOperatorRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php74\Rector\If_\IfToNullCoalescingAssignRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\PrivateMethodReturnTypeFromStrictNewArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnCastRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StringReturnTypeFromStrictScalarReturnsRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;

$extendablePaths = [
    __DIR__ . '/lib',
    __DIR__ . '/bridges-v2/GelbooruBase.php',
    __DIR__ . '/bridges-v2/HoyoBase.php',
    __DIR__ . '/bridges-v2/MoebooruBase.php',
    __DIR__ . '/bridges-v2/NginxBase.php',
    __DIR__ . '/bridges-v2/PepperBase.php',
    __DIR__ . '/bridges-v2/PhilomenaBase.php',
];

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/actions',
        __DIR__ . '/bridges-v2',
        __DIR__ . '/caches',
        __DIR__ . '/config',
        __DIR__ . '/formats',
        __DIR__ . '/lib',
        __DIR__ . '/middlewares',
        __DIR__ . '/proxies',
        __DIR__ . '/quirks',
        __DIR__ . '/rules',
        __DIR__ . '/index.php',
        __DIR__ . '/bin/bench-cache',
        __DIR__ . '/bin/cache-bridge-metadata',
        __DIR__ . '/bin/cache-clear',
        __DIR__ . '/bin/cache-prune',
        __DIR__ . '/bin/check-opcache',
        __DIR__ . '/bin/load-env',
        __DIR__ . '/bin/test',
        __DIR__ . '/bin/test-bridges',
    ])
    ->withSkip([
        SimplifyBoolIdenticalTrueRector::class,
        RemoveUnusedPrivateMethodRector::class,
        RemoveUnusedPublicMethodParameterRector::class,
        RemoveUnusedConstructorParamRector::class,
        RemoveEmptyClassMethodRector::class,
        RemoveDeadInstanceOfRector::class,
        RemoveTypedPropertyDeadInstanceOfRector::class,
        RemoveDeadInstanceOfAssertRector::class,
        RemoveAlwaysTrueIfConditionRector::class,
        ReduceAlwaysFalseIfOrRector::class,
        RemoveRedundantTypeCheckRector::class,
        AddVoidReturnTypeWhereNoReturnRector::class => $extendablePaths,
        ReturnTypeFromReturnDirectArrayRector::class => $extendablePaths,
        StringReturnTypeFromStrictScalarReturnsRector::class => $extendablePaths,
        BoolReturnTypeFromBooleanConstReturnsRector::class => $extendablePaths,
        ReturnTypeFromReturnNewRector::class => $extendablePaths,
        ReturnTypeFromReturnCastRector::class => $extendablePaths,
        ReturnTypeFromStrictTypedPropertyRector::class => $extendablePaths,
        NarrowWideUnionReturnTypeRector::class => $extendablePaths,
        RemoveUnusedVariableAssignRector::class => [
            __DIR__ . '/bridges-v2/GettrBridge.php',
        ],
        RemoveUnusedPrivateMethodParameterRector::class => [
            __DIR__ . '/bridges-v2/GettrBridge.php',
        ],
    ])
    ->withPreparedSets(deadCode: true)
    ->withRules([
        AddVoidReturnTypeWhereNoReturnRector::class,
        PrivateMethodReturnTypeFromStrictNewArrayRector::class,
        ReturnTypeFromReturnDirectArrayRector::class,
        StringReturnTypeFromStrictScalarReturnsRector::class,
        BoolReturnTypeFromBooleanConstReturnsRector::class,
        ReturnTypeFromReturnNewRector::class,
        ReturnTypeFromReturnCastRector::class,
        ReturnTypeFromStrictTypedPropertyRector::class,
        AddArrowFunctionReturnTypeRector::class,
        ClosureReturnTypeRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        ClosureToArrowFunctionRector::class,
        IfToNullCoalescingAssignRector::class,
        NullCoalescingOperatorRector::class,
        TernaryToNullCoalescingRector::class,
        IfIssetToCoalescingRector::class,
        ListToArrayDestructRector::class,
        PowToExpRector::class,
        ChangeSwitchToMatchRector::class,
        IfToSpaceshipRector::class,
        TernaryToSpaceshipRector::class,
    ])
    ->withParallel();
