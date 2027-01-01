<?php

/**
 * This file is part of the Milpa framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/container
 */

declare(strict_types=1);

namespace Milpa\Container\Tests;

use Milpa\Container\DIContainer;
use Milpa\Exceptions\CircularDependencyException;
use Milpa\Exceptions\ContainerResolutionException;
use Milpa\Exceptions\ServiceRedefinitionException;
use Milpa\Interfaces\Di\DIContainerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

interface FactoryTargetInterface
{
    public function label(): string;
}

interface ExtraContainerMarkerInterface
{
}

abstract class AbstractFactoryTarget
{
    abstract public function tag(): string;
}

final class FactoryProduct implements FactoryTargetInterface
{
    public function __construct(public readonly string $label = 'default')
    {
    }

    public function label(): string
    {
        return $this->label;
    }
}

final class ConcreteAbstractTarget extends AbstractFactoryTarget
{
    public function __construct(private readonly string $tag)
    {
    }

    public function tag(): string
    {
        return $this->tag;
    }
}

final class DependentFactoryProduct
{
    public function __construct(
        public readonly FactoryProduct $product,
        public readonly string $source = 'factory',
    ) {
    }
}

final class ControllerUsingFactoryProduct
{
    public function __construct(public readonly FactoryProduct $product)
    {
    }
}

final class ControllerUsingFactoryInterface
{
    public function __construct(public readonly FactoryTargetInterface $target)
    {
    }
}

final class ControllerWithOptionalFactoryProduct
{
    public function __construct(public readonly ?FactoryProduct $product = null)
    {
    }
}

final class ControllerRequiringClosure
{
    public function __construct(public readonly \Closure $callback)
    {
    }
}

final class CycleAutoHost
{
    public function __construct(public readonly CycleFactoryDep $dep)
    {
    }
}

final class CycleFactoryDep
{
    public function __construct(public readonly CycleAutoHost $host)
    {
    }
}

/**
 * Verifies lazy singleton factory closures, redefinition/replacement rules,
 * circular dependency detection inside factories, backward compatibility for
 * non-factory closures, and fail-closed type checks during constructor wiring.
 */
final class LazyFactoryClosureTest extends TestCase
{
    private DIContainer $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container = new DIContainer();
    }

    public function testZeroArgFactoryClosureIsLazyAndCachedAsSingleton(): void
    {
        $calls = 0;

        $this->container->registerService(
            FactoryProduct::class,
            static function () use (&$calls): FactoryProduct {
                ++$calls;

                return new FactoryProduct('v1');
            },
        );

        self::assertSame(0, $calls, 'registerService() must not invoke a lazy factory eagerly');
        self::assertTrue($this->container->has(FactoryProduct::class));
        self::assertSame(0, $calls, 'has() must not invoke a lazy factory');

        $first = $this->container->get(FactoryProduct::class);
        $second = $this->container->get(FactoryProduct::class);

        self::assertInstanceOf(FactoryProduct::class, $first);
        self::assertSame('v1', $first->label);
        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testFactoryClosureWorksForInterfaceAndAbstractClassIds(): void
    {
        $interfaceCalls = 0;
        $abstractCalls = 0;

        $this->container->registerService(
            FactoryTargetInterface::class,
            static function () use (&$interfaceCalls): FactoryTargetInterface {
                ++$interfaceCalls;

                return new FactoryProduct('via-interface');
            },
        );

        $this->container->registerService(
            AbstractFactoryTarget::class,
            static function () use (&$abstractCalls): AbstractFactoryTarget {
                ++$abstractCalls;

                return new ConcreteAbstractTarget('via-abstract');
            },
        );

        self::assertTrue($this->container->has(FactoryTargetInterface::class));
        self::assertTrue($this->container->has(AbstractFactoryTarget::class));
        self::assertSame(0, $interfaceCalls);
        self::assertSame(0, $abstractCalls);

        $iface1 = $this->container->get(FactoryTargetInterface::class);
        $iface2 = $this->container->get(FactoryTargetInterface::class);
        $abs1 = $this->container->get(AbstractFactoryTarget::class);
        $abs2 = $this->container->get(AbstractFactoryTarget::class);

        self::assertInstanceOf(FactoryProduct::class, $iface1);
        self::assertSame('via-interface', $iface1->label());
        self::assertSame($iface1, $iface2);
        self::assertSame(1, $interfaceCalls);

        self::assertInstanceOf(ConcreteAbstractTarget::class, $abs1);
        self::assertSame('via-abstract', $abs1->tag());
        self::assertSame($abs1, $abs2);
        self::assertSame(1, $abstractCalls);
    }

    public function testOneArgUntypedFactoryReceivesContainerAndCachesSingleton(): void
    {
        $calls = 0;
        $received = null;

        $this->container->registerService(
            FactoryProduct::class,
            static fn (): FactoryProduct => new FactoryProduct('dep'),
        );

        $this->container->registerService(
            DependentFactoryProduct::class,
            static function ($c) use (&$calls, &$received): DependentFactoryProduct {
                ++$calls;
                $received = $c;

                return new DependentFactoryProduct($c->get(FactoryProduct::class), 'untyped');
            },
        );

        $first = $this->container->get(DependentFactoryProduct::class);
        $second = $this->container->get(DependentFactoryProduct::class);

        self::assertSame($this->container, $received);
        self::assertInstanceOf(DependentFactoryProduct::class, $first);
        self::assertSame('dep', $first->product->label);
        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testOneArgTypedContainerFactoriesAreInvokedForSupportedTypes(): void
    {
        $this->container->registerService(
            FactoryProduct::class,
            static fn (DIContainerInterface $c): FactoryProduct => new FactoryProduct('di-interface'),
        );
        self::assertSame('di-interface', $this->container->get(FactoryProduct::class)->label);

        $c2 = new DIContainer();
        $c2->registerService(
            FactoryProduct::class,
            static fn (ContainerInterface $c): FactoryProduct => new FactoryProduct('psr-interface'),
        );
        self::assertSame('psr-interface', $c2->get(FactoryProduct::class)->label);

        $c3 = new DIContainer();
        $c3->registerService(
            FactoryProduct::class,
            static fn (DIContainer $c): FactoryProduct => new FactoryProduct('concrete-container'),
        );
        self::assertSame('concrete-container', $c3->get(FactoryProduct::class)->label);

        $c4 = new DIContainer();
        $c4->registerService(
            FactoryProduct::class,
            static fn (DIContainerInterface|string $c): FactoryProduct => new FactoryProduct(
                $c instanceof DIContainerInterface ? 'union-ok' : 'unexpected',
            ),
        );
        self::assertSame('union-ok', $c4->get(FactoryProduct::class)->label);

        $c5 = new DIContainer();
        $c5->registerService(
            FactoryProduct::class,
            static fn (DIContainerInterface $c, string $suffix = 'extra'): FactoryProduct => new FactoryProduct($suffix),
        );
        self::assertSame('extra', $c5->get(FactoryProduct::class)->label);
    }

    public function testZeroRequiredParamFactoriesHandleOptionalContainerAndNonContainerParams(): void
    {
        $received = null;
        $this->container->registerService(
            FactoryProduct::class,
            static function (?DIContainerInterface $c = null) use (&$received): FactoryProduct {
                $received = $c;

                return new FactoryProduct('optional-container');
            },
        );

        $product = $this->container->get(FactoryProduct::class);
        self::assertSame($this->container, $received);
        self::assertSame('optional-container', $product->label);

        $c2 = new DIContainer();
        $c2->registerService(
            FactoryProduct::class,
            static fn (string $prefix = 'from-default'): FactoryProduct => new FactoryProduct($prefix),
        );

        $product2 = $c2->get(FactoryProduct::class);
        self::assertInstanceOf(FactoryProduct::class, $product2);
        self::assertSame('from-default', $product2->label);
    }

    public function testAutowiringResolvesControllerDependingOnFactoryRegisteredService(): void
    {
        $calls = 0;

        $this->container->registerService(
            FactoryTargetInterface::class,
            static function (DIContainerInterface $c) use (&$calls): FactoryTargetInterface {
                ++$calls;

                return new FactoryProduct('injected-via-factory');
            },
        );

        self::assertTrue($this->container->has(ControllerUsingFactoryInterface::class));
        self::assertSame(0, $calls, 'has() on a dependent controller must not invoke the factory');

        $controller = $this->container->get(ControllerUsingFactoryInterface::class);
        self::assertInstanceOf(ControllerUsingFactoryInterface::class, $controller);
        self::assertSame('injected-via-factory', $controller->target->label());
        self::assertSame(1, $calls);

        // Resolving another controller directly via resolve() reuses the cached singleton.
        $resolvedAgain = $this->container->resolve(ControllerUsingFactoryInterface::class, false);
        self::assertSame($controller->target, $resolvedAgain->target);
        self::assertSame(1, $calls);
    }

    public function testFactoryReturningWrongTypeNullOrScalarThrowsContainerResolutionException(): void
    {
        $cases = [
            'null' => [static fn (): mixed => null, 'null'],
            'string' => [static fn (): mixed => 'not-an-object', 'string'],
            'int' => [static fn (): mixed => 42, 'int'],
            'wrong object' => [static fn (): object => new \stdClass(), \stdClass::class],
            'closure' => [static fn (): \Closure => static fn (): string => 'nope', \Closure::class],
        ];

        foreach ($cases as $label => [$factory, $expectedActualType]) {
            $container = new DIContainer();
            $container->registerService(FactoryProduct::class, $factory);

            try {
                $container->get(FactoryProduct::class);
                self::fail("Case '{$label}' must throw ContainerResolutionException");
            } catch (ContainerResolutionException $e) {
                self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
                self::assertStringContainsString($expectedActualType, $e->getMessage());
            }

            // Failed factory must NOT be cleared or fall back to auto-wiring on retry.
            self::assertNull($container->tryGet(FactoryProduct::class));
            try {
                $container->get(FactoryProduct::class);
                self::fail("Retry for '{$label}' must still fail closed");
            } catch (ContainerResolutionException $e) {
                self::assertStringContainsString($expectedActualType, $e->getMessage());
            }
        }
    }

    public function testDirectAndMutualCircularDependenciesInsideFactoriesThrowCircularDependencyException(): void
    {
        $this->container->registerService(
            FactoryProduct::class,
            static fn (DIContainerInterface $c): FactoryProduct => $c->get(FactoryProduct::class),
        );

        try {
            $this->container->get(FactoryProduct::class);
            self::fail('Direct self-recursive factory must throw CircularDependencyException');
        } catch (CircularDependencyException $e) {
            self::assertStringContainsString(FactoryProduct::class . ' -> ' . FactoryProduct::class, $e->getMessage());
        }

        // Stack must be unwound cleanly so subsequent resolutions on the container work.
        self::assertInstanceOf(SimpleService::class, $this->container->get(SimpleService::class));

        $c2 = new DIContainer();
        $c2->registerService(
            FactoryProduct::class,
            static fn (DIContainerInterface $c): FactoryProduct => new FactoryProduct($c->get(DependentFactoryProduct::class)->source),
        );
        $c2->registerService(
            DependentFactoryProduct::class,
            static fn (DIContainerInterface $c): DependentFactoryProduct => new DependentFactoryProduct($c->get(FactoryProduct::class)),
        );

        try {
            $c2->get(FactoryProduct::class);
            self::fail('Mutual factory cycle must throw CircularDependencyException');
        } catch (CircularDependencyException $e) {
            self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
            self::assertStringContainsString(DependentFactoryProduct::class, $e->getMessage());
            self::assertStringContainsString('->', $e->getMessage());
        }
    }

    public function testMixedAutowireAndFactoryCircularDependencyThrowsCircularDependencyException(): void
    {
        $this->container->registerService(
            CycleFactoryDep::class,
            static fn (DIContainerInterface $c): CycleFactoryDep => new CycleFactoryDep($c->get(CycleAutoHost::class)),
        );

        try {
            $this->container->get(CycleAutoHost::class);
            self::fail('Mixed autowire/factory cycle must throw CircularDependencyException');
        } catch (CircularDependencyException $e) {
            self::assertStringContainsString(
                CycleAutoHost::class . ' -> ' . CycleFactoryDep::class . ' -> ' . CycleAutoHost::class,
                $e->getMessage(),
            );
        }
    }

    public function testDistinctClosuresUnderSameIdThrowServiceRedefinitionWhileSameClosureIsNoOp(): void
    {
        $factory = static fn (): FactoryProduct => new FactoryProduct('first');

        $this->container->registerService(FactoryProduct::class, $factory);
        $this->container->registerService(FactoryProduct::class, $factory);

        // Materialize singleton, then re-registering the exact same closure remains a no-op.
        $instance = $this->container->get(FactoryProduct::class);
        $this->container->registerService(FactoryProduct::class, $factory);
        self::assertSame($instance, $this->container->get(FactoryProduct::class));

        // A distinct closure under the same class id must throw and leave state intact.
        try {
            $this->container->registerService(
                FactoryProduct::class,
                static fn (): FactoryProduct => new FactoryProduct('second'),
            );
            self::fail('Distinct factory closure under taken id must throw ServiceRedefinitionException');
        } catch (ServiceRedefinitionException $e) {
            self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
            self::assertStringContainsString('factory closure', $e->getMessage());
        }

        self::assertSame($instance, $this->container->get(FactoryProduct::class));

        // Two distinct non-factory closures under a string id must also throw.
        $hook = static fn (): string => 'a';
        $this->container->registerService('custom.hook', $hook);
        $this->container->registerService('custom.hook', $hook);

        $this->expectException(ServiceRedefinitionException::class);
        $this->container->registerService('custom.hook', static fn (): string => 'b');
    }

    public function testRegisterServiceRejectsMixingFactoryClosureAndInstance(): void
    {
        $this->container->registerService(
            FactoryProduct::class,
            static fn (): FactoryProduct => new FactoryProduct('from-factory'),
        );

        try {
            $this->container->registerService(FactoryProduct::class, new FactoryProduct('direct'));
            self::fail('Instance over factory closure must throw ServiceRedefinitionException');
        } catch (ServiceRedefinitionException) {
            // expected
        }

        $c2 = new DIContainer();
        $c2->registerService(FactoryProduct::class, new FactoryProduct('direct'));

        $this->expectException(ServiceRedefinitionException::class);
        $c2->registerService(
            FactoryProduct::class,
            static fn (): FactoryProduct => new FactoryProduct('from-factory'),
        );
    }

    public function testReplaceServiceReplacesFactoryClosureAndClearsCachedSingleton(): void
    {
        $firstCalls = 0;
        $secondCalls = 0;

        $this->container->registerService(
            FactoryProduct::class,
            static function () use (&$firstCalls): FactoryProduct {
                ++$firstCalls;

                return new FactoryProduct('v1');
            },
        );

        $first = $this->container->get(FactoryProduct::class);
        self::assertSame('v1', $first->label);
        self::assertSame(1, $firstCalls);

        $this->container->replaceService(
            FactoryProduct::class,
            static function () use (&$secondCalls): FactoryProduct {
                ++$secondCalls;

                return new FactoryProduct('v2');
            },
        );

        $second = $this->container->get(FactoryProduct::class);
        $secondAgain = $this->container->get(FactoryProduct::class);

        self::assertSame('v2', $second->label);
        self::assertNotSame($first, $second);
        self::assertSame($second, $secondAgain);
        self::assertSame(1, $firstCalls);
        self::assertSame(1, $secondCalls);

        // Replacing an unmaterialized factory with a direct instance never invokes the old factory.
        $c2 = new DIContainer();
        $neverCalled = 0;
        $c2->registerService(
            FactoryProduct::class,
            static function () use (&$neverCalled): FactoryProduct {
                ++$neverCalled;

                return new FactoryProduct('stale');
            },
        );
        $replacement = new FactoryProduct('direct');
        $c2->replaceService(FactoryProduct::class, $replacement);

        self::assertSame($replacement, $c2->get(FactoryProduct::class));
        self::assertSame(0, $neverCalled);
    }

    public function testLazyFactoryWorksAfterCompileContainer(): void
    {
        $calls = 0;
        $this->container->registerService(
            FactoryProduct::class,
            static function () use (&$calls): FactoryProduct {
                ++$calls;

                return new FactoryProduct('compiled');
            },
        );

        $this->container->compileContainer();

        self::assertTrue($this->container->has(FactoryProduct::class));
        self::assertSame(0, $calls, 'has() after compileContainer() must not invoke a pending lazy factory');

        $first = $this->container->get(FactoryProduct::class);
        $second = $this->container->get(FactoryProduct::class);

        self::assertSame('compiled', $first->label);
        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testMaterializedFactoryClosureIsNotPinnedAfterCallerReleasesIt(): void
    {
        $captured = new \stdClass();
        $weakCaptured = \WeakReference::create($captured);

        $factory = static function () use ($captured): FactoryProduct {
            return new FactoryProduct(spl_object_hash($captured));
        };

        $this->container->registerService(FactoryProduct::class, $factory);
        $instance = $this->container->get(FactoryProduct::class);

        // While the caller still holds $factory, re-registering the exact same closure is a no-op.
        $this->container->registerService(FactoryProduct::class, $factory);
        self::assertSame($instance, $this->container->get(FactoryProduct::class));

        unset($captured, $factory);
        gc_collect_cycles();

        self::assertNull(
            $weakCaptured->get(),
            'Materialized factory closure must be eligible for GC once the caller releases it',
        );

        // After GC, registering a new distinct closure under the same id must still be refused.
        try {
            $this->container->registerService(
                FactoryProduct::class,
                static fn (): FactoryProduct => new FactoryProduct('replacement'),
            );
            self::fail('Distinct closure after GC must still throw ServiceRedefinitionException');
        } catch (ServiceRedefinitionException) {
            // expected
        }

        self::assertSame($instance, $this->container->get(FactoryProduct::class));
    }

    public function testTryGetReturnsNullWhenFactoryThrowsRuntimeExceptionAndKeepsFactoryPending(): void
    {
        $calls = 0;

        $this->container->registerService(
            FactoryProduct::class,
            static function () use (&$calls): FactoryProduct {
                ++$calls;

                throw new \RuntimeException('factory failed');
            },
        );

        self::assertNull($this->container->tryGet(FactoryProduct::class));
        self::assertSame(1, $calls);
        self::assertTrue($this->container->has(FactoryProduct::class));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('factory failed');

        try {
            $this->container->get(FactoryProduct::class);
        } finally {
            self::assertSame(2, $calls, 'Failed factory must stay pending instead of falling back to auto-wiring');
        }
    }

    public function testNonClassKeysClosureClassAndNonContainerTypedClosuresStayUntouched(): void
    {
        $hook = static fn (): string => 'hook-result';
        $this->container->registerService('custom.hook', $hook);
        self::assertSame($hook, $this->container->get('custom.hook'));

        $rawClosure = static fn (): string => 'closure-service';
        $this->container->registerService(\Closure::class, $rawClosure);
        self::assertSame($rawClosure, $this->container->get(\Closure::class));
        $closureConsumer = $this->container->get(ControllerRequiringClosure::class);
        self::assertSame($rawClosure, $closureConsumer->callback);

        // Case-insensitive Closure ids must also bypass factory classification.
        $lowerClosure = static fn (): string => 'lowercase-closure';
        $cLower = new DIContainer();
        $cLower->registerService('closure', $lowerClosure);
        self::assertSame($lowerClosure, $cLower->get('closure'));

        $leadingSlashClosure = static fn (): string => 'leading-slash-closure';
        $cSlash = new DIContainer();
        $cSlash->registerService('\\closure', $leadingSlashClosure);
        self::assertSame($leadingSlashClosure, $cSlash->get('\\closure'));

        $parameterized = static fn (string $root): FactoryProduct => new FactoryProduct($root);
        $this->container->registerService(FactoryProduct::class, $parameterized);
        self::assertSame($parameterized, $this->container->get(FactoryProduct::class));

        $c2 = new DIContainer();
        $mixedParam = static fn (mixed $payload): FactoryProduct => new FactoryProduct((string) $payload);
        $c2->registerService(FactoryProduct::class, $mixedParam);
        self::assertSame($mixedParam, $c2->get(FactoryProduct::class));

        $c3 = new DIContainer();
        $twoRequired = static fn (DIContainerInterface $c, string $root): FactoryProduct => new FactoryProduct($root);
        $c3->registerService(FactoryProduct::class, $twoRequired);
        self::assertSame($twoRequired, $c3->get(FactoryProduct::class));

        $c4 = new DIContainer();
        $nonContainerUnion = static fn (string|int $id): FactoryProduct => new FactoryProduct((string) $id);
        $c4->registerService(FactoryProduct::class, $nonContainerUnion);
        self::assertSame($nonContainerUnion, $c4->get(FactoryProduct::class));

        $c5 = new DIContainer();
        $objectParam = static fn (object $o): FactoryProduct => new FactoryProduct($o::class);
        $c5->registerService(FactoryProduct::class, $objectParam);
        self::assertSame($objectParam, $c5->get(FactoryProduct::class));

        $c6 = new DIContainer();
        $intersectionParam = static fn (DIContainerInterface&ExtraContainerMarkerInterface $c): FactoryProduct => new FactoryProduct('never');
        $c6->registerService(FactoryProduct::class, $intersectionParam);
        self::assertSame($intersectionParam, $c6->get(FactoryProduct::class));
    }

    public function testRegisteringFactoryAfterAutoResolveEvictsAutoResolvedInstance(): void
    {
        $auto = $this->container->get(FactoryProduct::class);
        self::assertSame('default', $auto->label);

        $this->container->registerService(
            FactoryProduct::class,
            static fn (): FactoryProduct => new FactoryProduct('from-factory'),
        );

        $fromFactory = $this->container->get(FactoryProduct::class);
        self::assertSame('from-factory', $fromFactory->label);
        self::assertNotSame($auto, $fromFactory);
    }

    public function testConstructorInjectionWithNonContainerClosureThrowsDescriptiveContainerResolutionException(): void
    {
        $this->container->registerService(
            FactoryProduct::class,
            static fn (string $root): FactoryProduct => new FactoryProduct($root),
        );

        try {
            $this->container->get(ControllerUsingFactoryProduct::class);
            self::fail('Expected ContainerResolutionException, not TypeError or success');
        } catch (ContainerResolutionException $e) {
            self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
            self::assertStringContainsString('$product', $e->getMessage());
            self::assertStringContainsString(ControllerUsingFactoryProduct::class, $e->getMessage());
            self::assertStringContainsString(\Closure::class, $e->getMessage());
        }

        // Optional/nullable parameter must ALSO fail closed on a mismatched explicit registration.
        try {
            $this->container->resolve(ControllerWithOptionalFactoryProduct::class, false);
            self::fail('Mismatched explicit registration must not silently fall back to null');
        } catch (ContainerResolutionException $e) {
            self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
            self::assertStringContainsString('$product', $e->getMessage());
            self::assertStringContainsString(ControllerWithOptionalFactoryProduct::class, $e->getMessage());
            self::assertStringContainsString(\Closure::class, $e->getMessage());
        }
    }

    public function testConstructorInjectionWithWrongRegisteredObjectThrowsContainerResolutionException(): void
    {
        $this->container->registerService(FactoryProduct::class, new \stdClass());

        try {
            $this->container->resolve(ControllerUsingFactoryProduct::class, false);
            self::fail('Wrong registered object type must throw ContainerResolutionException');
        } catch (ContainerResolutionException $e) {
            self::assertStringContainsString(FactoryProduct::class, $e->getMessage());
            self::assertStringContainsString('$product', $e->getMessage());
            self::assertStringContainsString(ControllerUsingFactoryProduct::class, $e->getMessage());
            self::assertStringContainsString(\stdClass::class, $e->getMessage());
        }
    }
}
