<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2020 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Hydrate\Resolvers;

use Garden\Hydrate\DataHydrator;
use Garden\Hydrate\Schema\HydrateableSchema;
use Garden\Hydrate\Schema\JsonSchemaGenerator;
use Garden\Schema\Schema;

/**
 * A resolver that allows for a literal value.
 *
 * @psalm-suppress UnusedClass
 * Public API consumed downstream by type name; not referenced directly in this package.
 */
final class LiteralResolver extends AbstractDataResolver {

    public const string TYPE = "literal";

    /**
     * LiteralResolver constructor.
     *
     * @psalm-suppress PossiblyUnusedMethod
     * Public API for downstream consumers; not called within this package.
     */
    public function __construct() {
        $this->schema = new Schema([
            'description' => 'A literal returns it\'s exact data value before any other processing.',
            'type' => 'object',
            'properties' => [
                'data' => [
                    HydrateableSchema::X_NO_HYDRATE => true,
                    'description' => 'The value of the literal',
                    'type' => HydrateableSchema::ALL_SCHEMA_TYPES,
                ],
            ],
            'required' => ['data'],
        ]);
    }

    /**
     * Resolve by returning the data key.
     *
     * @param array $data
     * @param array $params
     * @return mixed
     */
    #[\Override]
    public function resolveInternal(array $data, array $params) {
        return $data['data'];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getType(): string {
        return self::TYPE;
    }
}
