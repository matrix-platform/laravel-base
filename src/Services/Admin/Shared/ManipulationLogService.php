<?php //>

namespace MatrixPlatform\Services\Admin\Shared;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use MatrixPlatform\Columns\ColumnResolver;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\SearchableOptions;
use MatrixPlatform\Columns\Syntax\ColumnParser;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\Operator;
use MatrixPlatform\Support\MetadataRegistry;

class ManipulationLogService {

    public function __construct(private SharedModelResolver $resolver, private ColumnResolver $columns, private MetadataRegistry $registry) {}

    /**
     * @return array<string, mixed>
     */
    public function query(string $prefix, mixed $id, int $page, int $size): array {
        $class = $this->resolver->permit($prefix, 'query');

        $model = new $class();
        $key = $this->key($model, $id);

        $this->resolver->visible($prefix, $class, $key);

        $query = ManipulationLog::query()
            ->where('data_type', $model->getTable())
            ->where('data_id', $key)
            ->orderByDesc('id');

        $total = $query->count();
        $logs = $query->forPage($page, $size)->get();
        $creators = Operator::identities($logs->pluck('creator_id'));

        $rows = $logs->map(function (ManipulationLog $log) use ($creators): array {
            $creator = $log->creator_id === null ? null : array_get_value($creators, $log->creator_id);

            return [
                'id' => $log->id,
                'type' => $log->type->name,
                'endpoint' => $log->endpoint,
                'ip' => $log->ip,
                'before' => $log->before,
                'after' => $log->after,
                'creator_id' => $log->creator_id,
                'creator' => $creator?->username,
                'creator_type' => $creator?->type->name,
                'create_time' => $log->create_time->format(config('matrix.datetime-format'))
            ];
        });

        return ['rows' => $rows, 'options' => $this->options($model, $logs), 'pagination' => ['page' => $page, 'size' => $size, 'total' => $total]];
    }

    private function key(Model $model, mixed $id): int|string {
        if ($model->getKeyType() === 'int') {
            $key = filter_var($id, FILTER_VALIDATE_INT);

            return $key === false ? invalid('id', 'integer') : $key;
        }

        return is_string($id) && (!in_array($model->getKeyName(), $model->uniqueIds(), true) || Str::isUuid($id)) ? $id : invalid('id', 'in');
    }

    /**
     * @param Collection<int, ManipulationLog> $logs
     * @return array<string, list<Option>>
     */
    private function options(Model $model, Collection $logs): array {
        $definitions = $this->registry->requireDefinitions($model::class);
        $recorded = $this->recorded($logs);
        $parser = new ColumnParser();
        $options = [];

        foreach (array_diff(array_keys($definitions), array_keys(Definitions::auditings())) as $name) {
            if (!array_key_exists($name, $recorded)) {
                continue;
            }

            $provider = $this->columns->resolve($parser->parse($name), $model)->options;

            if ($provider instanceof SearchableOptions) {
                $pruned = $provider->find(array_map(strval(...), array_keys($recorded[$name])), true);
            } else {
                $pruned = $provider === null ? [] : $this->prune($provider->options(null, true, true), $recorded[$name]);
            }

            if ($pruned !== []) {
                $options[$name] = $pruned;
            }
        }

        return $options;
    }

    /**
     * @param list<Option> $options
     * @param array<string, true> $values
     * @return list<Option>
     */
    private function prune(array $options, array $values): array {
        $kept = [];

        foreach ($options as $option) {
            $children = $this->prune($option->children, $values);

            if ($children !== [] || array_key_exists(strval($option->id), $values)) {
                $kept[] = new Option($children, $option->id, $option->ranking, $option->title, $option->deleted, $option->selectable);
            }
        }

        return $kept;
    }

    /**
     * @param Collection<int, ManipulationLog> $logs
     * @return array<string, array<string, true>>
     */
    private function recorded(Collection $logs): array {
        $recorded = [];

        foreach ($logs as $log) {
            foreach ([$log->before, $log->after] as $snapshot) {
                foreach (is_array($snapshot) ? $snapshot : [] as $field => $value) {
                    foreach (Arr::wrap($value) as $item) {
                        if (is_scalar($item)) {
                            $recorded[strval($field)][strval($item)] = true;
                        }
                    }
                }
            }
        }

        return $recorded;
    }

}
