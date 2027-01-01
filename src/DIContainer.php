<?php

/**
 * This file is part of Milpa Container — the dependency injection container
 * of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/container
 */

declare(strict_types=1);

namespace Milpa\Container;

use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Milpa\Exceptions\CircularDependencyException;
use Milpa\Exceptions\ContainerResolutionException;
use Milpa\Exceptions\ServiceRedefinitionException;
use Milpa\Exceptions\ServiceNotFoundException;
use Milpa\Interfaces\Di\DIContainerInterface;

/**
 * Reflection-autowiring dependency injection container.
 *
 * This is the maximal implementation of {@see DIContainerInterface}: the
 * interface only guarantees resolution of identifiers explicitly registered
 * via {@see registerService()} and documents auto-resolution of {@see get()}
 * and {@see has()} as a MAY, not a MUST. This class exercises that MAY —
 * it additionally auto-wires and caches unregistered-but-existing classes.
 * Concretely, beyond the interface's baseline, this implementation
 * guarantees:
 *
 * - {@see get()} and {@see has()} auto-resolve any existing, non-abstract,
 *   non-interface class whose constructor dependencies are themselves
 *   resolvable (recursively) — not just identifiers registered via
 *   {@see registerService()}.
 * - Auto-resolved classes are cached as singletons on first resolution:
 *   subsequent {@see get()} calls for the same identifier return the same
 *   instance, unless {@see resolve()} was called directly with
 *   `$singleton = false`.
 * - {@see resolve()} detects circular dependency chains (A needs B needs A,
 *   directly or transitively) and throws {@see CircularDependencyException}
 *   with the full chain of class names that produced the cycle.
 * - {@see tryGet()} never throws: it returns `null` for anything that is
 *   not registered and cannot be auto-resolved, instead of propagating
 *   {@see ServiceNotFoundException} or {@see ContainerResolutionException}.
 * - Classes found to be non-resolvable (interfaces, abstract classes,
 *   classes with unresolvable constructor parameters) are cached as such,
 *   so repeated lookups do not re-run reflection.
 *
 * @example
 * // Traditional usage
 * $container->registerService(MyService::class, new MyService($dep));
 * $service = $container->get(MyService::class);
 *
 * // Auto-wiring (no registration needed)
 * $service = $container->get(MyService::class); // Auto-resolved!
 *
 * // Safe retrieval (returns null if not resolvable)
 * $service = $container->tryGet(MyService::class);
 */
class DIContainer implements DIContainerInterface
{
    private ContainerBuilder $container;

    /**
     * Classes that should not be auto-resolved (interfaces, abstracts).
     *
     * @var array<string, bool>
     */
    private array $nonResolvable = [];

    /**
     * Class names currently being resolved on the current call stack, used to
     * detect circular dependencies during auto-wiring.
     *
     * @var array<string, bool>
     */
    private array $resolving = [];

    /**
     * What was registered under each id, and where from — the two facts a silent overwrite used to
     * destroy. `['huella' => <descripción del servicio>, 'origen' => 'archivo:línea', 'closure' => ?\WeakReference<\Closure>]`.
     *
     * @var array<string, array{huella: string, origen: string, closure?: \WeakReference<\Closure>}>
     */
    private array $registered = [];

    /**
     * Pending lazy singleton factory closures keyed by service id.
     *
     * Each entry is invoked at most once on first {@see get()}, verified against
     * `$id`, cached as a singleton in the underlying container, and removed from
     * this map once materialized.
     *
     * @var array<string, array{closure: \Closure, passContainer: bool}>
     */
    private array $factories = [];

    public function __construct()
    {
        $this->container = new ContainerBuilder();
    }

    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    /**
     * Registers a service under the given identifier.
     *
     * A class-string is registered on the underlying `ContainerBuilder` as a
     * public service definition (resolved and instantiated on first `get()`);
     * a `\Closure` registered under an existing class or interface id (other
     * than `\Closure::class`) that accepts zero required parameters or a single
     * untyped/container-typed parameter is stored as a lazy singleton factory
     * invoked on first `get()`; any other object (including non-factory
     * closures) is set directly, bypassing definition-based resolution
     * entirely. Either way, this takes precedence over on-demand auto-wiring
     * via {@see resolve()} for the same identifier.
     *
     * Registering the SAME service twice is a no-op: the state does not change, so there is nothing
     * to report. Two distinct `\Closure` instances under the same id are treated as different
     * services and throw {@see ServiceRedefinitionException}. Registering a DIFFERENT service under
     * an id already taken throws {@see ServiceRedefinitionException} instead of replacing it
     * silently — see that class for why failing is the honest placeholder while nothing decides
     * cardinality (ADR-0037).
     *
     * Measured on a real boot before choosing this: 96 registrations, 2 duplicates, and BOTH are the
     * same instance registered twice (`HostBoot` and `Kernel` wiring the same dispatcher and the same
     * tool registry). So no live path registers a different service under a taken id, and this
     * refusal breaks nothing that works today.
     *
     * @param string        $id              Service identifier (usually FQCN)
     * @param string|object $classOrInstance A class name, lazy factory closure, or already-built instance
     *
     * @throws ServiceRedefinitionException If `$id` already holds a DIFFERENT service.
     */
    public function registerService(string $id, string|object $classOrInstance): void
    {
        $factory = $this->resolveFactorySpec($id, $classOrInstance);
        $huella = $this->describeService($classOrInstance, $factory !== null);

        if (isset($this->registered[$id])) {
            if ($this->isSameRegistration($this->registered[$id], $huella, $classOrInstance)) {
                return;   // el mismo servicio otra vez: el estado no cambia, no hay nada que decir
            }

            throw ServiceRedefinitionException::of(
                $id,
                $this->registered[$id]['huella'],
                $huella,
                $this->registered[$id]['origen'],
                $this->callerOrigin(),
            );
        }

        $this->storeService($id, $classOrInstance, $huella, $factory, $this->callerOrigin());
    }

    /**
     * Replaces whatever is registered under `$id`, saying so.
     *
     * The escape hatch {@see registerService()} deliberately lacks. Substitution is a legitimate
     * operation — a test installing a double over a plugin's production wiring is the case that
     * forced this method to exist — and the defect was never that it happened. The defect was that
     * it happened WITHOUT SAYING SO, so nobody could tell an intended override from an accident.
     *
     * Replacing something that was never registered is allowed and behaves like a first
     * registration: refusing it would turn "declare your intent" into a rule about ordering, which
     * is a different decision and not one this repair is making. Replacing an existing factory or
     * materialized singleton clears the previously cached entry before registering the replacement.
     *
     * @param string        $id              Service identifier (usually FQCN)
     * @param string|object $classOrInstance A class name, lazy factory closure, or already-built instance
     */
    public function replaceService(string $id, string|object $classOrInstance): void
    {
        $factory = $this->resolveFactorySpec($id, $classOrInstance);
        $huella = $this->describeService($classOrInstance, $factory !== null);

        unset($this->factories[$id]);
        if ($this->container->has($id)) {
            $this->container->set($id, null);
        }

        $this->storeService($id, $classOrInstance, $huella, $factory, $this->callerOrigin());
    }

    /**
     * Persists a validated registration into the tracking table and either the
     * pending factory map or the underlying Symfony container.
     *
     * @param array{closure: \Closure, passContainer: bool}|null $factory
     */
    private function storeService(
        string $id,
        string|object $classOrInstance,
        string $huella,
        ?array $factory,
        string $origin,
    ): void {
        $entry = ['huella' => $huella, 'origen' => $origin];
        if ($classOrInstance instanceof \Closure) {
            $entry['closure'] = \WeakReference::create($classOrInstance);
        }
        $this->registered[$id] = $entry;
        unset($this->nonResolvable[$id]);

        if ($factory !== null) {
            if ($this->container->has($id)) {
                $this->container->set($id, null);
            }
            $this->factories[$id] = $factory;

            return;
        }

        if (is_string($classOrInstance)) {
            $this->container->register($id, $classOrInstance)->setPublic(true);
        } else {
            $this->container->set($id, $classOrInstance);
        }
    }

    private function describeService(string|object $classOrInstance, bool $isFactory): string
    {
        if (is_string($classOrInstance)) {
            return 'the class ' . $classOrInstance;
        }

        if ($isFactory) {
            return 'a factory closure';
        }

        return 'an instance of ' . $classOrInstance::class;
    }

    /**
     * @param array{huella: string, origen: string, closure?: \WeakReference<\Closure>} $existing
     */
    private function isSameRegistration(array $existing, string $huella, string|object $classOrInstance): bool
    {
        if ($classOrInstance instanceof \Closure) {
            return ($existing['closure'] ?? null)?->get() === $classOrInstance;
        }

        if (isset($existing['closure'])) {
            return false;
        }

        return $existing['huella'] === $huella;
    }

    /**
     * Classifies a registration value as a lazy singleton factory when `$id`
     * names an existing class or interface (other than `\Closure`) and the
     * closure accepts zero required parameters or one container-compatible
     * parameter.
     *
     * @return array{closure: \Closure, passContainer: bool}|null
     */
    private function resolveFactorySpec(string $id, string|object $classOrInstance): ?array
    {
        if (!$classOrInstance instanceof \Closure) {
            return null;
        }

        if (strcasecmp(ltrim($id, '\\'), \Closure::class) === 0 || (!class_exists($id) && !interface_exists($id))) {
            return null;
        }

        $reflection = new ReflectionFunction($classOrInstance);
        $required = $reflection->getNumberOfRequiredParameters();
        if ($required > 1) {
            return null;
        }

        $params = $reflection->getParameters();
        $acceptsContainer = $params !== [] && $this->acceptsContainerParameter($params[0]);

        if ($required === 1 && !$acceptsContainer) {
            return null;
        }

        return [
            'closure' => $classOrInstance,
            'passContainer' => $acceptsContainer,
        ];
    }

    private function acceptsContainerParameter(ReflectionParameter $param): bool
    {
        $type = $param->getType();

        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionNamedType) {
            return !$type->isBuiltin() && $this->isContainerTypeName($type->getName());
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && !$member->isBuiltin() && $this->isContainerTypeName($member->getName())) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isContainerTypeName(string $name): bool
    {
        return $name === DIContainerInterface::class
            || $name === ContainerInterface::class
            || $name === self::class;
    }

    private function hasRegistered(string $id): bool
    {
        return isset($this->factories[$id]) || $this->container->has($id);
    }

    private function assertNotResolving(string $id): void
    {
        if (isset($this->resolving[$id])) {
            $chain = array_keys($this->resolving);
            $chain[] = $id;

            throw CircularDependencyException::forChain($chain);
        }
    }

    /**
     * Invokes a pending lazy factory closure once, verifies the returned
     * instance satisfies `$id`, and caches it as a singleton.
     *
     * @throws CircularDependencyException  If the factory re-enters `$id` directly or transitively.
     * @throws ContainerResolutionException If the factory returns a non-object or an instance not matching `$id`.
     */
    private function invokeFactory(string $id): object
    {
        $this->assertNotResolving($id);

        $spec = $this->factories[$id];
        $this->resolving[$id] = true;

        try {
            $result = $spec['passContainer']
                ? ($spec['closure'])($this)
                : ($spec['closure'])();
        } finally {
            unset($this->resolving[$id]);
        }

        if (!is_object($result) || !$result instanceof $id) {
            $actual = get_debug_type($result);

            throw new ContainerResolutionException(
                "Factory for service \"{$id}\" must return an instance of {$id}, got {$actual}."
            );
        }

        $this->container->set($id, $result);
        unset($this->factories[$id]);

        return $result;
    }

    /**
     * Where the caller of {@see registerService()} lives, as `file:line`.
     *
     * Two frames deep and argument-free, so it costs a few microseconds on a path that runs under a
     * hundred times per boot. Without it the exception could name WHAT collided but not WHO wired
     * each side — and «two things registered X» sends a reader to grep for X, which is exactly the
     * search that a silent overwrite made necessary in the first place.
     */
    private function callerOrigin(): string
    {
        $frames = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        foreach ($frames as $frame) {
            $file = $frame['file'] ?? '';
            if ($file !== '' && !str_ends_with($file, 'DIContainer.php')) {
                return basename($file) . ':' . ($frame['line'] ?? 0);
            }
        }

        return '?';
    }

    /**
     * Compiles the underlying container, freezing its service definitions.
     *
     * Delegates to Symfony `ContainerBuilder::compile()`: runs the builder's
     * compiler passes and locks the definitions in place. Auto-wired services
     * resolved before this call remain cached as singletons; explicit
     * {@see registerService()} calls made after compiling still work (this
     * container does not otherwise restrict post-compile mutation), but
     * compiling is meant to mark the point past which the service graph is
     * considered final.
     */
    public function compileContainer(): void
    {
        $this->container->compile();
    }

    /**
     * Get a service from the container.
     *
     * If the service is not registered but the class exists,
     * it will be auto-resolved and registered as a singleton.
     *
     * @param string $id Service identifier (usually FQCN)
     *
     * @return mixed Service instance
     *
     * @throws ServiceNotFoundException     If no entry exists for $id and it cannot be auto-resolved.
     * @throws ContainerResolutionException If auto-resolution is attempted but fails.
     */
    public function get(string $id): mixed
    {
        // Pending lazy singleton factory
        if (isset($this->factories[$id])) {
            return $this->invokeFactory($id);
        }

        // Already registered - return directly
        if ($this->container->has($id)) {
            return $this->container->get($id);
        }

        // Try auto-wiring
        if (class_exists($id) && !isset($this->nonResolvable[$id])) {
            return $this->resolve($id, true);
        }

        throw ServiceNotFoundException::forId($id);
    }

    /**
     * Checks whether an identifier is resolvable.
     *
     * True for anything registered via {@see registerService()}. For an
     * unregistered identifier, this implementation additionally returns true
     * when it names an existing, non-abstract, non-interface class whose
     * constructor dependencies are (recursively) resolvable — the auto-wiring
     * guarantee documented on the class. The check never instantiates
     * anything; it walks constructor parameter types to decide resolvability.
     *
     * @param string $id Service identifier
     *
     * @return bool True if registered or auto-resolvable
     */
    public function has(string $id): bool
    {
        // Check if registered (including pending lazy factories)
        if ($this->hasRegistered($id)) {
            return true;
        }

        // Check if it's a resolvable class
        if (class_exists($id) && !isset($this->nonResolvable[$id])) {
            return $this->canResolve($id);
        }

        return false;
    }

    /**
     * Get a service or return null if not available.
     *
     * @param string $id Service identifier
     *
     * @return mixed|null Service instance or null
     */
    public function tryGet(string $id): mixed
    {
        try {
            if ($this->has($id)) {
                return $this->get($id);
            }
        } catch (\Exception) {
            // Silently fail
        }

        return null;
    }

    /**
     * Resolve a class with auto-wiring.
     *
     * @param string $className Fully qualified class name
     * @param bool   $singleton Register as singleton (default: true)
     *
     * @return mixed Class instance
     *
     * @throws CircularDependencyException  If resolving $className re-enters itself via its own dependency chain.
     * @throws ContainerResolutionException If the class does not exist, is abstract/an interface, or a
     *                                      constructor dependency cannot be resolved.
     */
    public function resolve(string $className, bool $singleton = true): mixed
    {
        $this->assertNotResolving($className);

        // Check for interfaces first (interface_exists is separate from class_exists)
        if (interface_exists($className)) {
            $this->nonResolvable[$className] = true;
            throw new ContainerResolutionException("Cannot auto-resolve abstract class or interface: {$className}");
        }

        if (!class_exists($className)) {
            throw new ContainerResolutionException("Class {$className} does not exist");
        }

        $reflection = new ReflectionClass($className);

        // Cannot instantiate abstract classes
        if ($reflection->isAbstract()) {
            $this->nonResolvable[$className] = true;
            throw new ContainerResolutionException("Cannot auto-resolve abstract class or interface: {$className}");
        }

        $this->resolving[$className] = true;

        try {
            $instance = $this->instantiate($reflection);
        } finally {
            unset($this->resolving[$className]);
        }

        // Register as singleton for future use
        if ($singleton) {
            $this->container->set($className, $instance);
        }

        return $instance;
    }

    /**
     * Check if a class can be auto-resolved.
     *
     * @param class-string $className Class name to check
     *
     * @return bool True if resolvable
     */
    private function canResolve(string $className): bool
    {
        if (!$this->canResolveType($className)) {
            return false;
        }

        try {
            $constructor = (new ReflectionClass($className))->getConstructor();
            if ($constructor === null) {
                return true;
            }

            foreach ($constructor->getParameters() as $param) {
                if (!$this->canResolveParameter($param)) {
                    return false;
                }
            }

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private function canResolveParameter(ReflectionParameter $param): bool
    {
        $type = $param->getType();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $typeName = $type->getName();
            if ($this->hasRegistered($typeName) || $this->canResolveType($typeName)) {
                return true;
            }
        }

        return $param->isDefaultValueAvailable() || $param->allowsNull();
    }

    /**
     * Check if a type can be resolved (without actually resolving).
     */
    private function canResolveType(string $typeName): bool
    {
        if (isset($this->nonResolvable[$typeName])) {
            return false;
        }

        // Interfaces cannot be resolved
        if (interface_exists($typeName)) {
            $this->nonResolvable[$typeName] = true;
            return false;
        }

        if (!class_exists($typeName)) {
            return false;
        }

        try {
            $reflection = new ReflectionClass($typeName);

            // isInstantiable(), not isAbstract(). Abstract is one of several reasons PHP will refuse
            // `new`: a trait, an enum, a private constructor, and internal classes like Closure all
            // report isAbstract() === false while being impossible to construct. Asking the narrower
            // question let Closure through as "resolvable", and the fatal that followed is the bug
            // this predicate exists to prevent.
            if (!$reflection->isInstantiable()) {
                $this->nonResolvable[$typeName] = true;
                return false;
            }

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Instantiate a class resolving constructor dependencies.
     *
     * @param ReflectionClass<object> $reflection Class reflection
     *
     * @return object Class instance
     *
     * @throws ContainerResolutionException If a constructor dependency cannot be resolved
     */
    private function instantiate(ReflectionClass $reflection): object
    {
        $constructor = $reflection->getConstructor();

        // No constructor - simple instantiation
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $args = [];
        $className = $reflection->getName();

        foreach ($constructor->getParameters() as $param) {
            $args[] = $this->resolveParameter($param, $className);
        }

        return $reflection->newInstanceArgs($args);
    }

    /**
     * Resolves a single constructor parameter for {@see instantiate()}.
     *
     * @throws CircularDependencyException  If resolving the dependency forms a cycle.
     * @throws ContainerResolutionException If the dependency cannot be resolved or has an incompatible type.
     */
    private function resolveParameter(ReflectionParameter $param, string $className): mixed
    {
        $type = $param->getType();
        $cause = null;

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $typeName = $type->getName();

            if ($this->hasRegistered($typeName)) {
                return $this->resolveRegisteredDependency($typeName, $param->getName(), $className);
            }

            // canResolveType() rather than bare class_exists(): it answers whether PHP allows `new`.
            if ($this->canResolveType($typeName)) {
                try {
                    return $this->resolve($typeName, true);
                } catch (CircularDependencyException $e) {
                    // Surface real cycles instead of falling through to default/null handling.
                    throw $e;
                } catch (\Throwable $e) {
                    // Throwable, not Exception: internal classes like Generator throw \Error on new.
                    $cause = $e;
                }
            }
        }

        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }

        if ($param->allowsNull()) {
            return null;
        }

        throw new ContainerResolutionException(
            "Cannot resolve parameter \${$param->getName()} "
            . "for class {$className}",
            0,
            $cause,
        );
    }

    /**
     * Fetches a registered dependency (invoking any pending lazy factory) and
     * verifies it matches the expected constructor parameter type.
     *
     * @throws CircularDependencyException  If a lazy factory re-enters the resolution stack.
     * @throws ContainerResolutionException If the resolved value is not an instance of `$typeName`.
     */
    private function resolveRegisteredDependency(string $typeName, string $paramName, string $className): object
    {
        $value = $this->get($typeName);

        if (!is_object($value) || !$value instanceof $typeName) {
            $actual = get_debug_type($value);

            throw new ContainerResolutionException(
                "Cannot resolve parameter \${$paramName} for class {$className}: "
                . "expected {$typeName}, but container entry resolved to {$actual}."
            );
        }

        return $value;
    }
}
