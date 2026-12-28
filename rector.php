<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\BooleanAnd\RepeatedAndNotEqualToNotInArrayRector;
use Rector\CodeQuality\Rector\BooleanNot\NegatedAndsToPositiveOrsRector;
use Rector\CodeQuality\Rector\BooleanNot\SimplifyDeMorganBinaryRector;
use Rector\CodeQuality\Rector\BooleanOr\RepeatedOrEqualToInArrayRector;
use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodeQuality\Rector\If_\SimplifyIfReturnBoolRector;
use Rector\CodeQuality\Rector\NullsafeMethodCall\CleanupUnneededNullsafeOperatorRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\BinaryOp\RemoveRedundantTypeCheckRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedConstructorParamRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector;
use Rector\DeadCode\Rector\If_\ReduceAlwaysFalseIfOrRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\If_\RemoveDeadInstanceOfRector;
use Rector\DeadCode\Rector\If_\RemoveTypedPropertyDeadInstanceOfRector;
use Rector\DeadCode\Rector\StmtsAwareInterface\RemoveDeadInstanceOfAssertRector;
use Rector\Php53\Rector\Ternary\TernaryToElvisRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php73\Rector\FuncCall\StringifyStrNeedlesRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\Php83\Rector\Class_\ReadOnlyAnonymousClassRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector;
use Rector\TypeDeclaration\Rector\Class_\MergeDateTimePropertyTypeDeclarationRector;
use Rector\TypeDeclaration\Rector\Class_\PropertyTypeFromStrictSetterGetterRector;
use Rector\TypeDeclaration\Rector\Class_\TypedPropertyFromDocblockSetUpDefinedRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictConstructorRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictSetUpRector;
use RSSBridge\Rector\Rules\CastFuncCallToCastRector;

$bridgeBases = glob(__DIR__ . '/bridges-v2/*Base.php');
if ($bridgeBases === false) {
    $bridgeBases = [];
}

$extendablePaths = array_merge(
    [
        __DIR__ . '/lib/BridgeAbstract.php',
        __DIR__ . '/lib/FeedExpander.php',
        __DIR__ . '/formats/FormatAbstract.php',
        __DIR__ . '/proxies/ProxyAbstract.php',
    ],
    $bridgeBases,
);

$extendablePropertyRules = [
    TypedPropertyFromAssignsRector::class,
    TypedPropertyFromStrictConstructorRector::class,
    TypedPropertyFromStrictSetUpRector::class,
    PropertyTypeFromStrictSetterGetterRector::class,
    MergeDateTimePropertyTypeDeclarationRector::class,
    TypedPropertyFromDocblockSetUpDefinedRector::class,
    AddTypeToConstRector::class,
    ClassPropertyAssignToConstructorPromotionRector::class,
    NarrowWideUnionReturnTypeRector::class,
];

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/.github',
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
        __DIR__ . '/templates',
        __DIR__ . '/tests',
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
    ->withRules([
        CastFuncCallToCastRector::class,
    ])
    ->withTypeGuardedClasses([
        'RSSBridge\BridgeAbstract',
        'RSSBridge\Formats\FormatAbstract',
        'RSSBridge\Proxies\ProxyAbstract',
    ])
    ->withSkip(array_merge(
        [
            ExplicitNullableObjectInstanceRector::class,
            RepeatedOrEqualToInArrayRector::class,
            RepeatedAndNotEqualToNotInArrayRector::class,
            SimplifyIfReturnBoolRector::class,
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
            PreferPHPUnitThisCallRector::class,
            SimplifyDeMorganBinaryRector::class,
            NegatedAndsToPositiveOrsRector::class,
            CleanupUnneededNullsafeOperatorRector::class,
            StringClassNameToClassConstantRector::class => [
                __DIR__ . '/rules',
            ],
            UseClassKeywordForClassNameResolutionRector::class => [
                __DIR__ . '/rules',
            ],
            StrictArrayParamDimFetchRector::class => [
                __DIR__ . '/lib/dependencies.php',
            ],
        ],
        array_fill_keys($extendablePropertyRules, $extendablePaths),
    ))
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
        phpunitMockToStub: true,
    )
    ->withComposerBased()
    ->withImportNames(importNames: false, importDocBlockNames: false, importShortClasses: false, removeUnusedImports: true);
