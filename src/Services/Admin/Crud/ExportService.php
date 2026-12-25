<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use MatrixPlatform\Columns\Column;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\SearchableOptions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Columns\Query\Sorting;
use MatrixPlatform\Jobs\ExportJob;
use MatrixPlatform\Models\Export;
use MatrixPlatform\Models\ExportStatus;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Support\CurrentUnit;
use MatrixPlatform\Support\ExportWriter;
use MatrixPlatform\Support\ScheduleFilter;
use Throwable;

class ExportService extends CrudService {

    private const BATCH = 2000;

    /**
     * @var array<string, Closure>
     */
    private array $cells = [];

    private ?string $fileTitle = null;

    /**
     * @var list<string|array<string, mixed>>
     */
    private array $filterColumns = [];

    /**
     * @var list<string>|null
     */
    private ?array $locales = null;

    /**
     * @var list<string|array<string, mixed>>
     */
    private array $optionals = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $options = [];

    /**
     * @var array<string, SearchableOptions>
     */
    private array $searchable = [];

    private bool $selectable = false;

    private ?string $sheet = null;

    /**
     * @var list<string>
     */
    private array $sorting = [];

    public function cell(string $name, Closure $callback): static {
        $this->cells[$name] = $callback;

        return $this;
    }

    /**
     * @return array{queued: true, id: int, title: string}|null
     */
    public function enqueue(mixed $input): ?array {
        $values = is_array($input) ? $input : [];

        if (!$this->queueable()) {
            return null;
        }

        [$query] = $this->prepared($values);

        if ($query->count() <= config()->integer('matrix.export-sync-limit')) {
            return null;
        }

        return ['queued' => true, 'id' => $this->queue($values)->id, 'title' => $this->heading()];
    }

    /**
     * @return array{title: string, columns: list<array<string, mixed>>, rows: list<array<string, string>>, sheet?: string}
     */
    public function export(mixed $input): array {
        $values = is_array($input) ? $input : [];
        [$query, $fields] = $this->prepared($values);
        $rows = [];

        foreach ($this->stream($query, $fields) as $row) {
            $rows[] = $row;
        }

        return [
            'title' => $this->fileTitle === null ? $this->heading() : $this->fileTitle,
            ...($this->sheet === null ? [] : ['sheet' => $this->sheet]),
            'columns' => array_map(fn (array $field): array => [...$this->shape($field['column']), 'name' => $field['name'], 'title' => $field['title']], $fields),
            'rows' => $rows
        ];
    }

    /**
     * @param list<string|array<string, mixed>> $columns
     */
    public function filterColumns(array $columns): static {
        $this->filterColumns = $columns;

        return $this;
    }

    /**
     * @param list<string>|null $locales
     */
    public function locales(?array $locales): static {
        $this->locales = $locales;

        return $this;
    }

    /**
     * @param list<string|array<string, mixed>> $optionals
     */
    public function optionals(array $optionals): static {
        $this->optionals = $optionals;

        return $this;
    }

    public function selectable(bool $selectable): static {
        $this->selectable = $selectable;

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
     * Ask for a typed workbook: numbers and dates become real cells, under a styled header, on a sheet of the given name.
     */
    public function workbook(string $sheet, string $title): static {
        $this->sheet = $sheet;
        $this->fileTitle = $title;

        return $this;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function write(array $input, ExportWriter $writer): int {
        [$query, $fields] = $this->prepared($input);
        $count = 0;

        $writer->open(array_column($fields, 'title'));

        foreach ($this->stream($query, $fields) as $row) {
            $writer->add(array_values($row));
            $count++;
        }

        $writer->close();

        return $count;
    }

    private function format(mixed $value, Column $column): string {
        if ($value === null) {
            return '';
        }

        if ($column->presentation === Presentation::MultiSelect || ($column->options !== null && is_array($value))) {
            return implode($this->sheet === null ? ', ' : '、', array_map(fn (mixed $item): string => $this->label($item, $column->name), $this->many($value)));
        }

        if ($column->options !== null) {
            return $this->label($value, $column->name);
        }

        $format = $column->type->format();

        return $format === null ? $this->text($value) : $this->moment($value, $format);
    }

    /**
     * @param list<Model> $models
     * @param list<array{name: string, column: Column, title: string}> $fields
     * @return list<array<string, string>>
     */
    private function formatted(array $models, array $fields): array {
        $this->prefetch($models);

        return array_map(function (Model $row) use ($fields): array {
            $this->inspect($row);

            $data = [];

            foreach ($fields as $field) {
                $column = $field['column'];
                $raw = $row->getAttribute($field['name']);
                $override = array_get_value($this->cells, $column->name);

                $data[$field['name']] = $override instanceof Closure ? $this->text($override($raw, $row)) : $this->format($raw, $column);
            }

            return $data;
        }, $models);
    }

    private function label(mixed $value, string $name): string {
        $key = $this->text($value);
        $map = array_get_value($this->options, $name);
        $title = is_array($map) ? array_get_value($map, $key) : null;

        return is_string($title) ? $title : $key;
    }

    /**
     * @return list<mixed>
     */
    private function many(mixed $value): array {
        if (is_array($value)) {
            return array_values($value);
        }

        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? array_values($decoded) : [$value];
    }

    private function moment(mixed $value, string $format): string {
        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        return is_string($value) ? Carbon::parse($value)->format($format) : '';
    }

    /**
     * @param list<Column> $declared
     * @param list<Column> $pooled
     * @return list<Column>
     */
    private function outputs(array $declared, array $pooled, mixed $requested): array {
        if (!$this->selectable) {
            return $declared;
        }

        $keyed = array_column($pooled, null, 'name');
        $names = is_array($requested) ? array_filter(array_unique(array_filter($requested, is_string(...))), fn (string $name): bool => array_key_exists($name, $keyed)) : [];

        if ($names === []) {
            $names = array_intersect(array_keys($keyed), array_column($declared, 'name'));
        }

        return array_values(array_map(fn (string $name): Column => $keyed[$name], $names));
    }

    /**
     * @param list<Model> $models
     */
    private function prefetch(array $models): void {
        foreach ($this->searchable as $name => $options) {
            $missing = [];

            foreach ($models as $model) {
                foreach ($this->many($model->getAttribute($name)) as $value) {
                    $key = $this->text($value);

                    if ($value !== null && $key !== '' && !array_key_exists($key, $this->options[$name])) {
                        $missing[$key] = $key;
                    }
                }
            }

            if ($missing === []) {
                continue;
            }

            foreach ($options->find(array_values($missing), true) as $option) {
                $this->options[$name][strval($option->id)] = $option->title;
            }

            foreach ($missing as $key) {
                if (!array_key_exists($key, $this->options[$name])) {
                    $this->options[$name][$key] = $key;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     * @return array{Builder<Model>, list<array{name: string, column: Column, title: string}>}
     */
    private function prepared(array $values): array {
        $declared = $this->columns;
        $pooled = $this->pool($this->resolved($this->filterColumns), $this->optionals)->columns;
        $filterable = array_column($pooled, 'name');
        $outputs = $this->visible($this->outputs($declared, $pooled, array_get_value($values, 'columns')));
        $fields = $this->fields($outputs, $this->locales);
        $filters = Arr::only(Arr::wrap(array_get_value($values, 'filters')), [...$filterable, ScheduleFilter::NAME]);
        $sorts = array_values(array_filter(Arr::wrap(array_get_value($values, 'sort')), fn (mixed $sort): bool => is_array($sort) && in_array(array_get_value($sort, 'name'), $filterable, true)));
        $used = [...array_keys($filters), ...array_column($sorts, 'name'), ...array_map(fn (string $sort): string => ltrim($sort, '-'), $this->sorting)];
        $names = array_column($outputs, 'name');

        $queried = [...$outputs, ...array_values(array_filter($pooled, fn (Column $column): bool => in_array($column->name, $used, true) && !in_array($column->name, $names, true)))];

        $this->attach($this->model);

        $items = Arr::wrap(array_get_value($values, 'id'));
        $plan = $this->plan($queried);
        $query = $this->projection($plan);

        $this->select($query, $plan, $this->selects);
        $this->filter($query, $plan, $filters);

        if ($items !== []) {
            $query->whereKey($items);
        }

        (new Sorting($this->sorting))->apply($query, $plan, $sorts);

        $query->orderBy($this->model->getQualifiedKeyName());

        return [$query, $fields];
    }

    /**
     * @param list<array{name: string, column: Column, title: string}> $fields
     */
    private function prime(array $fields): void {
        foreach (array_column(array_column($fields, 'column'), null, 'name') as $name => $column) {
            if ($column->options instanceof SearchableOptions) {
                $this->options[$name] = [];
                $this->searchable[$name] = $column->options;
            } elseif ($column->options !== null) {
                $titles = [];

                foreach (Option::flatten($column->options->options($this->model, true)) as $option) {
                    $titles[strval($option->id)] = $option->title;
                }

                $this->options[$name] = $titles;
            }
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function queue(array $values): Export {
        $export = new Export();

        $export->forceFill([
            'prefix' => $this->prefix(),
            'params' => $this->params,
            'input' => $values,
            'title' => $this->heading(),
            'unit_id' => app(CurrentUnit::class)->known(),
            'status' => ExportStatus::Queued
        ]);
        $export->save();

        ExportJob::dispatch($export->id);

        return $export;
    }

    private function queueable(): bool {
        return config('matrix.export-queue') === true && actor()->user() !== null && ActionRoutes::controller($this->prefix()) !== null;
    }

    /**
     * @param Builder<Model> $query
     * @param list<array{name: string, column: Column, title: string}> $fields
     * @return Generator<int, array<string, string>>
     */
    private function stream(Builder $query, array $fields): Generator {
        $this->prime($fields);

        $base = $query->toBase();
        $connection = $query->getConnection();
        $cursor = 'matrix_export_' . spl_object_id($this);

        $connection->beginTransaction();

        try {
            $connection->statement("declare {$cursor} no scroll cursor for {$base->toSql()}", $base->getBindings());

            do {
                $models = array_values($query->hydrate($connection->select('fetch ' . self::BATCH . " from {$cursor}"))->all());

                yield from $this->formatted($models, $fields);
            } while (count($models) === self::BATCH);

            $connection->statement("close {$cursor}");
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    private function text(mixed $value): string {
        if ($value instanceof DateTimeInterface) {
            return $this->moment($value, config('matrix.datetime-format'));
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? strval($value) : '';
    }

    /**
     * @param list<Column> $columns
     * @return list<Column>
     */
    private function visible(array $columns): array {
        $hidden = $this->model->getHidden();

        return array_values(array_filter($columns, fn (Column $column): bool => !Presentation::concealed($column->presentation) && !in_array($column->name, $hidden, true)));
    }

}
