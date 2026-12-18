<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2020 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Hydrate;

/**
 * A basic exception handler that just re-throws all exceptions.
 *
 * @psalm-suppress UnusedClass
 * Public API consumed downstream by type name; not referenced directly in this package.
 */
final class NullExceptionHandler implements ExceptionHandlerInterface {
    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function handleException(\Throwable $ex, array $data, array $params) {
        throw $ex;
    }
}
