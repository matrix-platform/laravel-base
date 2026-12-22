<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MatrixPlatform\Columns\Column;
use MatrixPlatform\Columns\ColumnType;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\SearchableOptions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Columns\Query\Filtering;
use MatrixPlatform\Exceptions\ServiceException;

class ImportService extends CrudService {

    private const EXCLUDED = [Presentation::Composite, Presentation::DriveFile, Presentation::DriveImage, Presentation::Hidden, Presentation::MultiSelect, Presentation::Password];

    private ?Closure $locator = null;

    /**
     * @var array<string, Closure>
     */
    private array $lookups = [];

    /**
     * @var array<string, array<string, list<int|string>>>
     */
    private array $options = [];

    /**
     * @var array<string, SearchableOptions>
     */
    private array $searchable = [];

    /**
     * @var array<string, array<string, list<int|string>>>
     */
    private array $titled = [];

    /**
     * @return array{count: int}
     */
    public function import(mixed $input): array {
        if ($this->locator !== null && $this->permitted(['update'], $this->prefix()) === []) {
            error('permission-denied', 403);
        }

        $rows = $this->rows($input);

        $form = new Form($this->narrow());
        $fields = $this->fields($form->columns, locales());
        $errors = [];
        $count = 0;

        foreach ($rows as $item) {
            [$data, $failures] = $this->convert($fields, $item['values'], $item['row']);

            if ($this->locator !== null && $data === [] && $failures === []) {
                continue;
            }

            if ($failures === []) {
                $failures = $this->locator === null ? $this->insert($form, $data) : $this->update($form, $this->locator, $item, $data);
            }

            if ($failures === []) {
                $count++;
            } else {
                $errors[] = ['row' => $item['row'], 'fields' => $failures];
            }
        }

        if ($errors !== []) {
            usort($errors, fn (array $a, array $b): int => $a['row'] <=> $b['row']);

            error('import-failed', 422, ['rows' => $errors]);
        }

        return ['count' => $count];
    }

    public function locate(Closure $locator): static {
        $this->locator = $locator;

        return $this;
    }

    public function lookup(string $name, Closure $callback): static {
        $this->lookups[$name] = $callback;

        return $this;
    }

    /**
     * @return array{title: string, columns: list<array<string, mixed>>, rows: array{}}
     */
    public function template(): array {
        $columns = [];

        foreach ($this->fields($this->narrow(), locales()) as $field) {
            $column = $field['column'];
            $map = array_get_value($this->options, $column->name);

            $columns[] = [
                ...$this->shape($column),
                'name' => $field['name'],
                'title' => $field['title'],
                'required' => $column->required,
                'options' => is_array($map) ? array_map(strval(...), array_keys($map)) : null
            ];
        }

        return ['title' => $this->heading(), 'columns' => $columns, 'rows' => []];
    }

    /**
     * @param Closure(): void $write
     * @return array<string, list<string>>
     */
    private function attempt(Closure $write): array {
        try {
            DB::transaction($write);
        } catch (ValidationException $exception) {
            return validation_fields($exception);
        } catch (ServiceException $exception) {
            return $this->failures($exception);
        } catch (QueryException) {
            return ['*' => ['query-failed']];
        }

        return [];
    }

    /**
     * @param list<array{name: string, column: Column, title: string}> $fields
     * @param array<mixed> $values
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>}
     */
    private function convert(array $fields, array $values, int $row): array {
        $data = [];
        $failures = [];

        foreach ($fields as $field) {
            $column = $field['column'];
            $raw = array_get_value($values, $field['name']);
            $text = is_scalar($raw) ? trim(strval($raw)) : '';

            if ($text === '') {
                if ($this->locator === null) {
                    $data[$field['name']] = $column->type === ColumnType::Boolean ? false : null;
                }

                continue;
            }

            try {
                $data[$field['name']] = $this->value($column, $field['name'], $text, $row);
            } catch (ServiceException $exception) {
                $failures = array_merge_recursive($failures, $this->failures($exception));
            }
        }

        return [$data, $failures];
    }

    /**
     * @return array<string, list<string>>
     */
    private function failures(ServiceException $exception): array {
        if ($exception->getError() !== 'validation-failed') {
            throw $exception;
        }

        $fields = array_get_value($exception->getExtra(), 'fields');

        return is_array($fields) ? $fields : [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, list<string>>
     */
    private function insert(Form $form, array $data): array {
        return $this->attempt(fn () => $this->store($form, $this->model->newInstance(), $data));
    }

    /**
     * @return list<Column>
     */
    private function narrow(): array {
        $foreign = $this->foreign();
        $scoped = array_filter($this->local($this->columns), fn (Column $column): bool => $this->writable($column) && $column->name !== $foreign);
        $unsupported = array_filter($scoped, fn (Column $column): bool => $column->required && !$this->supported($column));

        if ($unsupported !== []) {
            error('import-column-unsupported', extra: ['columns' => array_column($unsupported, 'name')]);
        }

        $narrowed = array_values(array_filter($scoped, $this->supported(...)));

        foreach ($narrowed as $column) {
            if ($column->options instanceof SearchableOptions && !array_key_exists($column->name, $this->lookups)) {
                $this->searchable[$column->name] = $column->options;
            } elseif ($column->options !== null && !array_key_exists($column->name, $this->lookups)) {
                $ids = [];

                foreach (Option::flatten($column->options->options($this->model)) as $option) {
                    $ids[$option->title][] = $option->id;
                }

                $this->options[$column->name] = $ids;
            }
        }

        return $narrowed;
    }

    /**
     * @return list<array{row: int, values: array<mixed>}>
     */
    private function rows(mixed $input): array {
        $rows = is_array($input) ? array_get_value($input, 'rows') : null;

        if ($rows === null || $rows === []) {
            invalid('rows', 'required');
        }

        if (!is_array($rows) || !array_is_list($rows)) {
            invalid('rows', 'array');
        }

        $parsed = [];

        foreach ($rows as $item) {
            $row = is_array($item) ? array_get_value($item, 'row') : null;
            $values = is_array($item) ? array_get_value($item, 'values') : null;

            if (!is_int($row) || !is_array($values)) {
                invalid('rows', 'array');
            }

            $parsed[] = ['row' => $row, 'values' => $values];
        }

        return $parsed;
    }

    private function supported(Column $column): bool {
        return $column->type !== ColumnType::Json && !in_array($column->presentation, self::EXCLUDED, true) && $column->expression->field !== $this->model->getKeyName();
    }

    /**
     * @param array{row: int, values: array<mixed>} $item
     * @param array<string, mixed> $data
     * @return array<string, list<string>>
     */
    private function update(Form $form, Closure $locator, array $item, array $data): array {
        return $this->attempt(function () use ($form, $locator, $item, $data): void {
            $model = $locator($this->plain(), $item['values'], $item['row']);

            if (!$model instanceof Model) {
                error('data-not-found', 404);
            }

            $before = $model->toArray();

            $this->assign($form, $model, Validator::make($data, array_intersect_key($this->rules($form, $model->getKey()), $data))->validate());
            $this->inspect($model, $before);

            $model->save();
        });
    }

    private function value(Column $column, string $name, string $text, int $row): mixed {
        $lookup = array_get_value($this->lookups, $column->name);

        if ($lookup instanceof Closure) {
            return $lookup($text, $row);
        }

        $searchable = array_get_value($this->searchable, $column->name);

        if ($searchable instanceof SearchableOptions && !isset($this->titled[$column->name][$text])) {
            $this->titled[$column->name][$text] = array_map(fn (Option $option): int|string => $option->id, $searchable->titled($text));
        }

        $map = $searchable instanceof SearchableOptions ? $this->titled[$column->name] : array_get_value($this->options, $column->name);

        if (is_array($map)) {
            $ids = array_get_value($map, $text);

            if (!is_array($ids) || count($ids) !== 1) {
                invalid($name, 'in');
            }

            return $column->type === ColumnType::Text ? strval($ids[0]) : $ids[0];
        }

        $format = $column->type->format();

        if ($format !== null && !Filtering::formatted($text, $format)) {
            invalid($name, 'date');
        }

        return $text;
    }

}
