<?php

declare(strict_types=1);

namespace JourneyTracker\JourneyTrackerLaravel\Query;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JourneyTracker\JourneyTrackerLaravel\Exceptions\QueryFailed;
use DateTimeInterface;
use LogicException;

class QueryBuilder
{
    private ?string $from = null;

    private ?string $to = null;

    private bool $daily = false;

    /** @var list<QueryDescriptor> */
    private array $descriptors = [];

    public function from(string|DateTimeInterface $date): static
    {
        $this->from = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;

        return $this;
    }

    public function to(string|DateTimeInterface $date): static
    {
        $this->to = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;

        return $this;
    }

    public function between(string|DateTimeInterface $from, string|DateTimeInterface $to): static
    {
        return $this->from($from)->to($to);
    }

    public function today(string|DateTimeInterface|null $today = null): static
    {
        $today ??= 'today';

        return $this->from($today)->to($today);
    }

    public function daily(): static
    {
        $this->daily = true;

        return $this;
    }

    public function count(string $alias, ?Closure $configure = null): static
    {
        $descriptor = new QueryDescriptor($alias);

        if ($configure instanceof Closure) {
            $configure($descriptor);
        }

        $this->descriptors[] = $descriptor;

        return $this;
    }

    public function withEvent(Closure $filter): static
    {
        $eventFilter = new EventFilter();
        $filter($eventFilter);

        $this->lastDescriptor()->addEventFilter($eventFilter);

        return $this;
    }

    public function withPage(Closure $filter): static
    {
        $pageFilter = new PageFilter();
        $filter($pageFilter);

        $this->lastDescriptor()->addPageFilter($pageFilter);

        return $this;
    }

    public function get(): QueryResponse
    {
        return $this->send($this->buildPayload());
    }

    /** @param array<string, mixed> $payload */
    public function raw(array $payload): QueryResponse
    {
        return $this->send($payload);
    }

    /** @param array<string, mixed> $payload */
    private function send(array $payload): QueryResponse
    {
        try {
            /** @var array<string, int>|list<array<string, mixed>> $data */
            $data = Http::journeyTracker()->throw()->post('/api/v1/query', $payload)->json('data');
        } catch (RequestException $exception) {
            throw QueryFailed::fromRequestException($exception);
        } catch (ConnectionException $exception) {
            throw QueryFailed::fromConnectionException($exception);
        }

        return new QueryResponse($data);
    }

    private function lastDescriptor(): QueryDescriptor
    {
        $key = array_key_last($this->descriptors);

        throw_if($key === null, new LogicException('Add a count() to the query before filtering it with withEvent() or withPage().'));

        return $this->descriptors[$key];
    }

    /** @return array<string, mixed> */
    private function buildPayload(): array
    {
        $payload = ['type' => 'count'];

        if ($this->daily) {
            $payload['interval'] = 'daily';
        }

        if ($this->from !== null) {
            $payload['from'] = $this->from;
        }

        if ($this->to !== null) {
            $payload['to'] = $this->to;
        }

        $payload['data'] = array_map(
            fn (QueryDescriptor $descriptor): array => $descriptor->toArray(),
            $this->descriptors,
        );

        return $payload;
    }
}
