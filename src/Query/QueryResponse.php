<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Query;

use LogicException;

final readonly class QueryResponse
{
    /**
     * @param array<string, int>|list<array<string, mixed>> $data
     */
    public function __construct(private array $data)
    {
    }

    public function get(string $alias): int
    {
        throw_if(array_is_list($this->data), new LogicException("get() can't read a daily result, use all() to read each day's row."));

        throw_unless(array_key_exists($alias, $this->data), new LogicException(sprintf(
            'This query has no count named [%s]. It has: %s.',
            $alias,
            implode(', ', array_keys($this->data)),
        )));

        /** @var int */
        return $this->data[$alias];
    }

    /** @return array<string, int>|list<array<string, mixed>> */
    public function all(): array
    {
        return $this->data;
    }

    public function __get(string $alias): int
    {
        return $this->get($alias);
    }
}
