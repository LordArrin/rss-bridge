<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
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
use Rector\Php53\Rector\Ternary\TernaryToElvisRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php73\Rector\FuncCall\StringifyStrNeedlesRector;
use Rector\Php74\Rector\Closure\ClosureToArrowFunctionRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php83\Rector\Class_\ReadOnlyAnonymousClassRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\BoolReturnTypeFromBooleanConstReturnsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\PrivateMethodReturnTypeFromStrictNewArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnCastRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnDirectArrayRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedPropertyRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StringReturnTypeFromStrictScalarReturnsRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;

$extendablePaths = [
    __DIR__ . '/lib',
    __DIR__ . '/formats/FormatAbstract.php',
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
    ->withPhpSets(php86: true)
    ->withSkip([
        SimplifyBoolIdenticalTrueRector::class,
        TernaryToElvisRector::class,
        StringifyStrNeedlesRector::class,
        ReadOnlyPropertyRector::class,
        ReadOnlyClassRector::class,
        ReadOnlyAnonymousClassRector::class,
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
        StringClassNameToClassConstantRector::class => [
            __DIR__ . '/rules',
        ],
        FunctionFirstClassCallableRector::class => [
            __DIR__ . '/bridges-v2/WirecutterDealsBridge.php',
        ],
        AddVoidReturnTypeWhereNoReturnRector::class => $extendablePaths,
        ReturnTypeFromReturnDirectArrayRector::class => $extendablePaths,
        StringReturnTypeFromStrictScalarReturnsRector::class => $extendablePaths,
        BoolReturnTypeFromBooleanConstReturnsRector::class => $extendablePaths,
        ReturnTypeFromReturnNewRector::class => $extendablePaths,
        ReturnTypeFromReturnCastRector::class => $extendablePaths,
        ReturnTypeFromStrictTypedPropertyRector::class => $extendablePaths,
        NarrowWideUnionReturnTypeRector::class => $extendablePaths,
        ReturnNeverTypeRector::class => $extendablePaths,
        AddTypeToConstRector::class => $extendablePaths,
        ClassPropertyAssignToConstructorPromotionRector::class => $extendablePaths,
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
    ])
    ->withParallel();
