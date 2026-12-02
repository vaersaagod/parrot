<?php

namespace vaersaagod\tortugaclient\collectors;

use Throwable;

/**
 * Base class for the report's collectors. A failing part of a collector is
 * recorded as an error and left out of the report, so the rest still arrives.
 * On the hub, a key that is left out means "could not be collected, keep the
 * last value", which is different from an empty value.
 *
 * Plain PHP with no Craft dependencies, so collectors can be unit tested.
 *
 * @author Værsågod
 * @since 1.0.0
 */
abstract class Collector
{
    // Private Properties
    // =========================================================================

    /**
     * @var array<int, array{collector: string, message: string}>
     */
    private array $_errors = [];

    // Public Methods
    // =========================================================================

    /**
     * Collects this collector's part of the report.
     *
     * @return array<mixed> a keyed section, or a list (plugins)
     *
     * @author Værsågod
     * @since 1.0.0
     */
    abstract public function collect(): array;

    /**
     * The parts that could not be collected during the last collect().
     *
     * @return array<int, array{collector: string, message: string}>
     *
     * @author Værsågod
     * @since 1.0.0
     */
    public function getErrors(): array
    {
        return $this->_errors;
    }

    // Protected Methods
    // =========================================================================

    /**
     * Sets `$data[$key]` to what the callback returns. If it throws, the key
     * is left out and the error recorded under the part's name.
     *
     * @param array<string, mixed> $data
     * @param string $key
     * @param string $part e.g. "server.upgrades"
     * @param callable(): mixed $callback
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function addIfCollected(array &$data, string $key, string $part, callable $callback): void
    {
        try {
            $data[$key] = $callback();
        } catch (Throwable $e) {
            $this->addError($part, $e->getMessage());
        }
    }

    /**
     * @param string $part
     * @param string $message
     *
     * @author Værsågod
     * @since 1.0.0
     */
    protected function addError(string $part, string $message): void
    {
        $this->_errors[] = [
            'collector' => $part,
            'message' => mb_substr($message, 0, 1000),
        ];
    }
}
