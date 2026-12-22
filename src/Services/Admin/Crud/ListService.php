<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use MatrixPlatform\Columns\Column;
use MatrixPlatform\Columns\ColumnResolver;
use MatrixPlatform\Columns\Options\BundleOptions;
use MatrixPlatform\Columns\Options\SearchableOptions;
use MatrixPlatform\Columns\Query\QueryPlan;
use MatrixPlatform\Columns\Query\Sort;
use MatrixPlatform\Columns\Query\Sorting;
use MatrixPlatform\Columns\Syntax\ColumnParser;
use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\Schedule;
use MatrixPlatform\Support\ScheduleFilter;

class ListService extends CrudService {

    private ?bool $arrangeable = null;

    /**
     * @var array<string, Closure>
     */
    private array $countable = [];

    private ?Closure $fixed = null;

    /**
     * @var list<string|array<string, mixed>>
     */
    private array $optionals = [];

    /**
     * @var list<string|Operation>
     */
    private array $pageActions = ['new', 'delete', 'arrange', 'sort', 'export', 'import'];

    /**
     * @var list<string|Operation>
     */
    private array $rowActions = ['edit', 'copy', 'delete'];

    private ?bool $sortable = null;

    /**
     * @var list<string>
     */
    private array $sorting = [];

    public function arrangeable(bool $arrangeable): static {
        $this->arrangeable = $arrangeable;

        return $this;
    }

    public function countable(string $name, Closure $when): static {
        $this->countable[$name] = $when;

        return $this;
    }

    public function fixed(Closure $fixed): static {
        $this->fixed = $fixed;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function list(mixed $input): array {
        $context = $this->model;

        $this->attach($context);

        $defaults = array_column($this->columns, 'name');
        $pool = $this->pool($this->columns, $this->optionals);
        $values = is_array($input) ? $input : [];
        $preference = $this->preference();
        $parents = $this->subject->parents($context, $this->params);
        $prefix = $this->prefix();
        $schedule = app(MetadataRegistry::class)->of($context::class)?->schedule();
        $arrangeable = $schedule !== null;
        [$page, $size] = $this->page($values, $preference);
        $plan = $this->plan($pool->columns, $page > 0 && $size > 0 ? $this->deferrable($pool->columns, $values) : []);
        $query = $this->projection($plan);

        $this->select($query, $plan, $schedule === null ? $this->selects : [...$this->selects, ...$schedule]);

        $this->filter($query, $plan, array_get_value($values, 'filters'));

        $total = $query->count();
        $sorted = (new Sorting($this->sorting))->apply($query, $plan, array_get_value($values, 'sort'));

        $query->orderBy($this->model->getQualifiedKeyName());

        $pagination = $this->paginate($query, $page, $size, $total);
        $rowActions = $this->permitted($this->traceable($this->rowActions), $prefix);
        $rows = $this->rows($query, $plan, $pool->columns, $rowActions, $schedule);
        $columns = $schedule === null ? $pool->columns : array_values(array_filter($pool->columns, fn (Column $column): bool => !in_array($column->name, $schedule, true)));
        $data = [...$this->params, ...$context->toArray()];

        return [
            'title' => $this->title(),
            'subtitle' => $this->subtitle($parents),
            'breadcrumbs' => $this->breadcrumbs($this->foreign() === null ? [null, ...$parents] : $parents, $context),
            'context' => $data === [] ? (object) [] : $data,
            'rows' => $rows,
            'columns' => array_map(fn (array $column): array => [...$column, 'default' => in_array($column['name'], $defaults, true), 'replaces' => array_get_value($pool->replaced, $column['name'])], $this->named($this->payload($columns, $context), $columns, $rows)),
            'filters' => $arrangeable ? $this->payload([$this->scheduleColumn()], $context) : [],
            'features' => $arrangeable && $this->arrangeable !== false ? $this->arrangeFeatures($prefix) : [],
            'preference' => $this->columnPreference($preference),
            'sorting' => array_map(fn (Sort $sort): array => ['name' => $sort->name, 'direction' => $sort->direction->value], $sorted),
            'pagination' => $pagination,
            'actions' => [
                'page' => $this->operations($this->offered($context), $prefix),
                'row' => $this->normalized($rowActions, $prefix)
            ]
        ];
    }

    /**
     * @param list<string|array<string, mixed>> $optionals
     */
    public function optionals(array $optionals): static {
        $this->optionals = $optionals;

        return $this;
    }

    /**
     * @param list<string|Operation> $actions
     */
    public function pageActions(array $actions): static {
        $this->pageActions = $actions;

        return $this;
    }

    /**
     * @param list<string|Operation> $actions
     */
    public function rowActions(array $actions): static {
        $this->rowActions = $actions;

        return $this;
    }

    public function sortable(bool $sortable): static {
        $this->sortable = $sortable;

        return $this;
    }

    /**
     * @param list<string> $sorting
     */
    public function sorting(array $sorting): static {
        $this->sorting = $sorting;

        return $this;
    }

    /**
     * @return list<string>
     */
    private function arrangeFeatures(string $prefix): array {
        return $this->permitted(['update'], $prefix) === [] ? ['arrange'] : ['arrange', 'schedule'];
    }

    /**
     * @param list<Column> $columns
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private function deferrable(array $columns, array $values): array {
        $filters = array_get_value($values, 'filters');
        $sorts = array_get_value($values, 'sort');
        $used = [
            ...(is_array($filters) ? array_keys($filters) : []),
            ...array_map(fn (mixed $sort): mixed => is_array($sort) ? array_get_value($sort, 'name') : null, is_array($sorts) ? $sorts : []),
            ...array_map(fn (string $sort): string => ltrim($sort, '-'), $this->sorting)
        ];
        $aggregated = array_filter($columns, fn (Column $column): bool => $column->expression->aggregate !== null && !in_array($column->name, $used, true));

        return array_column($aggregated, 'name');
    }

    /**
     * @param list<array<string, mixed>> $payload
     * @param list<Column> $columns
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function named(array $payload, array $columns, array $rows): array {
        foreach ($columns as $index => $column) {
            if ($column->options instanceof SearchableOptions) {
                $ids = array_filter(array_column($rows, $column->name), fn (mixed $id): bool => is_int($id) || is_string($id));

                $payload[$index]['options'] = $column->options->find(array_values($ids), true);
            }
        }

        return $payload;
    }

    /**
     * @return list<Operation>
     */
    private function offered(Model $context): array {
        $hidden = array_keys(array_filter(['sort' => $this->sortable === false, 'arrange' => $this->arrangeable === false]));

        return array_values(array_filter($this->passing($this->pageActions, $context), fn (Operation $operation): bool => !in_array($operation->type, $hidden, true)));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $preference
     * @return array{int, int}
     */
    private function page(array $values, array $preference): array {
        return [
            intval(array_get_value($values, 'page', 1)),
            intval(array_get_value($values, 'size', array_get_value($preference, 'listSize', 10)))
        ];
    }

    /**
     * @param Builder<Model> $query
     * @return array{page: int, size: int, total: int}
     */
    private function paginate(Builder $query, int $page, int $size, int $total): array {
        if ($page > 0 && $size > 0) {
            $query->forPage($page, $size);

            return ['page' => $page, 'size' => $size, 'total' => $total];
        }

        return ['page' => 1, 'size' => $total, 'total' => $total];
    }

    /**
     * @param Builder<Model> $query
     * @param list<Column> $columns
     * @param list<Operation> $rowActions
     * @param array{string, string}|null $schedule
     * @return list<array<string, mixed>>
     */
    private function rows(Builder $query, QueryPlan $plan, array $columns, array $rowActions, ?array $schedule): array {
        $rows = [];
        $models = $query->get();

        $plan->fill($models);

        foreach ($models as $row) {
            $this->inspect($row);

            $data = $this->dated(array_intersect_key($row->toArray(), $row->getAttributes()), $row, $columns);

            if ($schedule !== null) {
                [$enable, $disable] = $schedule;
                $data = Arr::except($data, $schedule);
                $data['enabled'] = Schedule::isEnabled($row, $enable, $disable);

                if ($this->fixed !== null) {
                    $data['fixed'] = ($this->fixed)($row) === true;
                }
            }

            foreach ($this->countable as $name => $when) {
                if (array_key_exists($name, $data) && !$when($row)) {
                    $data[$name] = null;
                }
            }

            $data['actions'] = array_map(fn (Operation $operation): string => $operation->type, $this->passing($rowActions, $row));

            $rows[] = $data;
        }

        return $rows;
    }

    private function scheduleColumn(): Column {
        return app(ColumnResolver::class)->resolve((new ColumnParser())->parse([
            'name' => '+' . ScheduleFilter::NAME,
            'op' => 'eq',
            'options' => new BundleOptions(ScheduleFilter::NAME),
            'readonly' => true
        ]), $this->model);
    }

}
