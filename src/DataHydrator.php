<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2020 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Hydrate;

use Exception;
use Garden\Hydrate\Exception\InvalidHydrateSpecException;
use Garden\Hydrate\Exception\ResolverNotFoundException;
use Garden\Hydrate\Middleware\TransformMiddleware;
use Garden\Hydrate\Middleware\AbstractMiddleware;
use Garden\Hydrate\Resolvers\AbstractDataResolver;
use Garden\Hydrate\Resolvers\LiteralResolver;
use Garden\Hydrate\Resolvers\ParamResolver;
use Garden\Hydrate\Resolvers\RefResolver;
use Garden\Hydrate\Resolvers\SprintfResolver;
use Garden\Hydrate\Schema\JsonSchemaGenerator;
use Garden\Schema\Schema;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

/**
 * Allows data to by hydrated based on a spec that can include data resolvers or literal data.
 *
 * @psalm-suppress ClassMustBeFinal
 * Intentionally not final: entry class meant to be extended by downstream applications.
 */
class DataHydrator {
    use MiddlewareCollectionTrait;

    public const string KEY_HYDRATE = '$hydrate';
    public const string KEY_MIDDLEWARE = '$middleware';
    public const string KEY_MIDDLEWARE_TYPE = 'type';
    public const string KEY_ROOT = '$root';

    /**
     * @var AbstractDataResolver[]
     *
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $resolvers = [];

    /**
     * @var AbstractMiddleware[]
     *
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $middlewares = [];

    /**
     * @var ExceptionHandlerInterface
     *
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $exceptionHandler;

    /**
     * @var DataResolverInterface A combination of the middleware and inner resolver for resolving nodes.
     *
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $resolver;

    /** @var ParamResolver */
    /**
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $paramResolver;

    /** @var LiteralResolver */
    /**
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $literalResolver;

    /** @var array */
    /**
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $layoutCacheNode;

    /** @var ArrayAdapter */
    /**
     * @psalm-suppress UnusedProperty
     * Public-facing state for downstream consumers; not read within this package.
     */
    private $cache;


    /**
     * DataHydrator constructor.
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function __construct() {
        $this->cache = $this->createCache();
        $this->setExceptionHandler(new NullExceptionHandler());
        $this->literalResolver = new LiteralResolver();
        $this->addResolver($this->literalResolver);
        $this->paramResolver = new ParamResolver();
        $this->addResolver($this->paramResolver);
        $this->addResolver(new RefResolver());
        $this->addResolver(new SprintfResolver());

        $this->addMiddleware(new TransformMiddleware());
    }

    /**
     * @return AbstractMiddleware[]
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getMiddlewares(): array {
        return $this->middlewares;
    }

    /**
     * @return ParamResolver
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getParamResolver(): ParamResolver {
        return $this->paramResolver;
    }

    /**
     * Create a schema generator from all of our registered resolvers.
     * @return JsonSchemaGenerator
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getSchemaGenerator(): JsonSchemaGenerator {
        $generator = new JsonSchemaGenerator($this->resolvers, $this);
        return $generator;
    }

    /**
     * Add a new resolver.
     *
     * @param AbstractDataResolver $resolver
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function addResolver(AbstractDataResolver $resolver) {
        $this->resolvers[$resolver->getType()] = $resolver;
        return $this;
    }

    /**
     * Remove an existing resolver.
     *
     * @param string $type
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function removeResolver(string $type) {
        unset($this->resolvers[$type]);
        return $this;
    }

    /**
     * Returns whether or not a resolver is registered.
     *
     * @param string $type
     * @return bool
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function hasResolver(string $type): bool {
        return isset($this->resolvers[$type]);
    }

    /**
     * Hydrate a data specification.
     *
     * This is the main
     *
     * @param array $data The specification that defines the data.
     * @param array $params Additional contextual data.
     * @param boolean $clearCache Don't clear resolved node cache at end of Request (for PHPUnit Tests cache checks)
     * @return mixed Returns the hydrated data.
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function resolve(array $data, array $params = [], $clearCache = true) {
        $params[self::KEY_ROOT] = $data;

        $this->resolver = self::makeMiddlewareResolver(
            $this->middlewares,
            self::makeResolver(function (array $data, array $params) {
                return $this->resolveNode($data, $params);
            })
        );
        $result = $this->resolveInternal($data, $params);
        if ($clearCache) {
            $this->clearResolverCache();
        }
        return $result;
    }

    /**
     * Internal implementation of the hydration.
     *
     * @param array $data The data to hydrate.
     * @param array $params Additional contextual data.
     * @return mixed Returns the mixed data.
     *
     * @psalm-suppress UnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    private function resolveInternal(array $data, array $params) {
        $result = [];
        try {
            $result = $this->resolveChildren($data, $params);
            $result = $this->resolver->resolve($result, $params);
        } catch (Exception $ex) {
            $result = $this->exceptionHandler->handleException($ex, $result, $params);
        }

        return $result;
    }

    /**
     * Resolve the data at a node.
     *
     * @param array $data A data node with all children resolved.
     * @param array $params
     * @return array|mixed
     * @throws ResolverNotFoundException Throws an exception when there isn't a resolver registered.
     * @throws InvalidHydrateSpecException Throws if the hydrate key field is invalid.
     *
     * @psalm-suppress UnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    private function resolveNode(array $data, array $params) {
        if (isset($data[self::KEY_HYDRATE])) {
            $type = $data[self::KEY_HYDRATE];
            if (!is_string($type)) {
                $json = json_encode($type, JSON_PRETTY_PRINT);
                $hydrateKey = self::KEY_HYDRATE;
                throw new InvalidHydrateSpecException("The {$hydrateKey} must be a string. Instead got: $json");
            }
            $resolver = $this->getResolver($type);
            $encodedData = json_encode($data);
            $layoutCacheNodeKey = hash('sha256', $encodedData === false ? '' : $encodedData);
            $cacheData = $this->cache->getItem($layoutCacheNodeKey);
            $cacheHit = $cacheData->get();
            if (is_null($cacheHit) && !$this->cache->hasItem($layoutCacheNodeKey)) {
                $data = $resolver->resolve($data, $params);
                $cacheData->set($data);
                $this->cache->save($cacheData);
            } else {
                $data = $cacheHit;
            }
        }
        if (is_array($data)) {
            unset($data[self::KEY_MIDDLEWARE]);
        }
        return $data;
    }

    /**
     * Return the current cache item
     *
     * @param string $key The cache key for the node
     * @return CacheItem
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getCache($key) {
        return $this->cache->getItem($key);
    }

    /**
     * Create cache instance
     *
     * @return ArrayAdapter
     *
     * @psalm-suppress UnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    private function createCache() {
        return new ArrayAdapter();
    }

    /**
     * Empty the cache of hydrated nodes and nodes hydrated count (for tests)
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function clearResolverCache() {
        $this->cache->clear();
    }

    /**
     * Get the exception handler.
     *
     * @return ExceptionHandlerInterface
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getExceptionHandler(): ExceptionHandlerInterface {
        return $this->exceptionHandler;
    }

    /**
     * Set the exception handler.
     *
     * @param ExceptionHandlerInterface $exceptionHandler
     * @return self
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function setExceptionHandler(ExceptionHandlerInterface $exceptionHandler): self {
        $this->exceptionHandler = $exceptionHandler;
        return $this;
    }

    /**
     * Get a resolver from the registered resolvers.
     *
     * @param string $type
     * @return AbstractDataResolver
     * @throws ResolverNotFoundException Throws an exception if the resolver isn't registered.
     *
     * @psalm-suppress UnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    private function getResolver(string $type): AbstractDataResolver {
        if (!$this->hasResolver($type)) {
            throw new ResolverNotFoundException("Resolver not registered: $type");
        }
        $resolver = $this->resolvers[$type];
        return $resolver;
    }

    /**
     * Get a resolvers.
     *
     * @return array
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function getResolvers(): array {
        return $this->resolvers;
    }

    /**
     * Resolve the child nodes of the current node.
     *
     * @param array $data
     * @param array $params
     * @return array
     *
     * @psalm-suppress UnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    private function resolveChildren(array $data, array $params): array {
        $result = [];
        try {
            // First resolve as much static data as possible in case there are exceptions.
            $recurse = [];
            foreach ($data as $key => $value) {
                if (in_array($key, [self::KEY_HYDRATE, self::KEY_MIDDLEWARE], true) || !is_array($value)) {
                    $result[$key] = $value;
                } else {
                    $result[$key] = null; // placeholder to maintain order
                    $recurse[$key] = $value;
                }
            }
            // Handle the special case for a literal value.
            if (isset($data[self::KEY_HYDRATE]) && $data[self::KEY_HYDRATE] === LiteralResolver::TYPE) {
                $result['data'] = $this->literalResolver->resolve($data);
                $result['data'] = $data['data'];
                unset($recurse['data']);
            }

            // Resolve any recursive items.
            foreach ($recurse as $key => $value) {
                $result[$key] = $this->resolveInternal($value, $params);
            }
        } catch (Exception $ex) {
            $result = $this->exceptionHandler->handleException($ex, $result, $params);
        }
        return $result;
    }

    /**
     * Make a data resolver out of a collection of middleware and an inner resolver.
     *
     * @param AbstractMiddleware[] $middlewares
     * @param DataResolverInterface $inner
     * @return DataResolverInterface
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public static function makeMiddlewareResolver(array $middlewares, DataResolverInterface $inner): DataResolverInterface {
        $resolver = $inner;
        foreach ($middlewares as $middleware) {
            $resolver = new class($middleware, $resolver) implements DataResolverInterface {
                /**
                 * @var AbstractMiddleware
                 */
                private $middleware;

                /**
                 * @var DataResolverInterface
                 */
                private $next;

                /**
                 * Construct a pointer for a middleware.
                 *
                 * @param AbstractMiddleware $middleware
                 * @param DataResolverInterface $next
                 */
                public function __construct(AbstractMiddleware $middleware, DataResolverInterface $next) {
                    $this->middleware = $middleware;
                    $this->next = $next;
                }

                /**
                 * Resolve the middleware against the next resolver.
                 *
                 * @param array $data
                 * @param array $params
                 * @return mixed
                 */
                #[\Override]
                public function resolve(array $data, array $params = []) {
                    $r = $this->middleware->process($data, $params, $this->next);
                    return $r;
                }

                /**
                 * @inheritDoc
                 */
                #[\Override]
                public function getType(): string {
                    $class = get_class($this->middleware);
                    return "middleware($class)";
                }
            };
        }
        return $resolver;
    }

    /**
     * Make a data resolver out of a function that implements the `resolve()` method.
     *
     * This is a convenience function to avoid having to create a new class everytime you want a resolver.
     *
     * @param callable $resolver
     * @return DataResolverInterface
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public static function makeResolver(callable $resolver): DataResolverInterface {
        return new class($resolver) implements DataResolverInterface {
            private $resolver;

            /**
             * Constructor.
             *
             * @param callable $resolver
             */
            public function __construct(callable $resolver) {
                $this->resolver = $resolver;
            }

            /**
             * {@inheritDoc}
             */
            #[\Override]
            public function resolve(array $data, array $params = []) {
                $r = ($this->resolver)($data, $params);
                return $r;
            }

            /**
             * @inheritDoc
             */
            #[\Override]
            public function getType(): string {
                $name = DataHydrator::getCallableName($this->resolver);
                return "callable($name)";
            }
        };
    }

    /**
     * Get the name of a callable.
     *
     * @param callable $callable
     * @return string
     */
    public static function getCallableName(callable $callable): string {
        if (is_string($callable)) {
            return trim($callable);
        } elseif (is_array($callable)) {
            if (is_object($callable[0])) {
                return sprintf("%s::%s", get_class($callable[0]), trim($callable[1]));
            } else {
                return sprintf("%s::%s", trim($callable[0]), trim($callable[1]));
            }
        } elseif ($callable instanceof \Closure) {
            return 'closure';
        } else {
            return 'unknown';
        }
    }
}
