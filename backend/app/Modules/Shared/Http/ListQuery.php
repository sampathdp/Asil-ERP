<?php

namespace App\Modules\Shared\Http;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Applies the API list conventions to an Eloquent query, using explicit
 * allow-lists only (never raw column names from the client):
 *
 *   ?search=term                 free-text search over allowed columns
 *   ?filter[status]=active       exact filters (or a closure per filter)
 *   ?sort=-created_at,name       comma separated, "-" = descending
 *   ?page=2&per_page=25          pagination (per_page capped)
 *
 * @template TModel of Model
 */
final class ListQuery
{
    /** @var list<string> */
    private array $searchable = [];

    /** @var (Closure(Builder<TModel>, string): mixed)|null */
    private ?Closure $searchCallback = null;

    /** @var array<string, string|Closure(Builder<TModel>, string): mixed> */
    private array $filters = [];

    /** @var array<string, string> public sort name => column */
    private array $sorts = [];

    /** @var list<string> */
    private array $defaultSort = ['-created_at'];

    private bool $constrained = false;

    /**
     * @param  Builder<TModel>  $query
     */
    private function __construct(private readonly Builder $query, private readonly Request $request) {}

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return self<T>
     */
    public static function for(Builder $query, Request $request): self
    {
        return new self($query, $request);
    }

    /**
     * @param  list<string>  $columns
     * @return $this
     */
    public function searchable(array $columns): self
    {
        $this->searchable = $columns;

        return $this;
    }

    /**
     * Custom search (e.g. normalised part numbers). The closure receives a
     * nested where-group and the trimmed term (raw, not LIKE-escaped).
     *
     * @param  Closure(Builder<TModel>, string): mixed  $callback
     * @return $this
     */
    public function searchUsing(Closure $callback): self
    {
        $this->searchCallback = $callback;

        return $this;
    }

    /**
     * Escapes a term for use inside a LIKE pattern.
     */
    public static function likeEscape(string $term): string
    {
        return addcslashes($term, '%_\\');
    }

    /**
     * @param  array<string, string|Closure(Builder<TModel>, string): mixed>  $filters  name => column or closure
     * @return $this
     */
    public function filters(array $filters): self
    {
        $this->filters = $filters;

        return $this;
    }

    /**
     * @param  array<string, string>  $sorts  public name => column
     * @param  list<string>  $default
     * @return $this
     */
    public function sorts(array $sorts, array $default = ['-created_at']): self
    {
        $this->sorts = $sorts;
        $this->defaultSort = $default;

        return $this;
    }

    /**
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(): LengthAwarePaginator
    {
        $this->applyConstraints();
        $this->applySorts();

        $perPage = (int) $this->request->integer('per_page', (int) config('erp.pagination.default_per_page'));
        $perPage = max(1, min($perPage, (int) config('erp.pagination.max_per_page')));

        return $this->query->paginate($perPage)->withQueryString();
    }

    /**
     * A copy of the query with search and filters applied (no sorting or
     * paging), e.g. to compute report totals over every matching row.
     *
     * @return Builder<TModel>
     */
    public function constrainedQuery(): Builder
    {
        $this->applyConstraints();

        return clone $this->query;
    }

    private function applyConstraints(): void
    {
        if ($this->constrained) {
            return;
        }

        $this->applySearch();
        $this->applyFilters();
        $this->constrained = true;
    }

    private function applySearch(): void
    {
        $term = trim((string) $this->request->query('search', ''));

        if ($term === '' || ($this->searchable === [] && $this->searchCallback === null)) {
            return;
        }

        $term = mb_substr($term, 0, 100);

        if ($this->searchCallback !== null) {
            $callback = $this->searchCallback;
            $this->query->where(function (Builder $query) use ($callback, $term): void {
                $callback($query, $term);
            });

            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        $this->query->where(function (Builder $query) use ($like): void {
            foreach ($this->searchable as $column) {
                $query->orWhere($column, 'like', $like);
            }
        });
    }

    private function applyFilters(): void
    {
        $requested = $this->request->query('filter', []);

        if (! is_array($requested)) {
            throw ValidationException::withMessages(['filter' => 'The filter parameter must be an object.']);
        }

        foreach ($requested as $name => $value) {
            if (! array_key_exists($name, $this->filters)) {
                throw ValidationException::withMessages(['filter' => "Filtering by '{$name}' is not supported."]);
            }

            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }

            $filter = $this->filters[$name];

            if ($filter instanceof Closure) {
                $filter($this->query, (string) $value);
            } else {
                $this->query->where($filter, (string) $value);
            }
        }
    }

    private function applySorts(): void
    {
        $raw = $this->request->query('sort');
        $requested = is_string($raw) && $raw !== '' ? explode(',', $raw) : $this->defaultSort;

        foreach ($requested as $sort) {
            $descending = str_starts_with($sort, '-');
            $name = ltrim($sort, '-');

            if (! array_key_exists($name, $this->sorts)) {
                throw ValidationException::withMessages(['sort' => "Sorting by '{$name}' is not supported."]);
            }

            $this->query->orderBy($this->sorts[$name], $descending ? 'desc' : 'asc');
        }

        // Deterministic order for stable pagination.
        $this->query->orderBy($this->query->getModel()->getQualifiedKeyName(), 'desc');
    }
}
