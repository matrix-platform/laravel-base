<?php //>

namespace MatrixPlatform\Columns\Options;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\Subject;

class LookupOptions implements SearchableOptions {

    /**
     * @param class-string<Model> $related
     * @param list<string> $columns
     */
    public function __construct(private string $related, private array $columns, private int $limit = 20) {}

    /**
     * @param list<int|string> $ids
     * @return list<Option>
     */
    public function find(array $ids, bool $trashed = false): array {
        if ($ids === []) {
            return [];
        }

        $query = $this->related::query()->whereKey(array_values(array_unique($ids)));

        if ($trashed) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $this->listed($query->get()->all());
    }

    /**
     * @return list<Option>
     */
    public function options(?Model $model = null, bool $trashed = false, bool $historic = false): array {
        return [];
    }

    /**
     * @return list<Option>
     */
    public function search(string $keyword): array {
        $query = $this->related::query();
        $schedule = app(MetadataRegistry::class)->requireMetadata($this->related)->schedule();
        $pattern = '%' . addcslashes(trim($keyword), '\\%_') . '%';

        if ($schedule !== null && $query instanceof BaseBuilder) {
            $query->whereActive(...$schedule);
        }

        if (trim($keyword) !== '') {
            $query->where(function (Builder $query) use ($pattern): void {
                foreach ($this->columns as $column) {
                    $query->orWhere($query->qualifyColumn($column), 'ilike', $pattern);
                }
            });
        }

        foreach ($this->columns as $column) {
            $query->orderBy($query->qualifyColumn($column));
        }

        return $this->listed($query->orderBy($query->getModel()->getQualifiedKeyName())->limit($this->limit)->get()->all());
    }

    /**
     * @return list<Option>
     */
    public function titled(string $title): array {
        $model = new $this->related();
        $registry = app(MetadataRegistry::class);
        $field = $registry->requireMetadata($this->related)->title;
        $definition = array_get_value($registry->definitions($this->related), $field);
        $column = $definition instanceof Definition && $definition->translatable ? "{$field}__" . app()->getLocale() : $field;

        return $this->listed($model->newQuery()->where($model->qualifyColumn($column), $title)->get()->all());
    }

    /**
     * @param array<int, Model> $items
     * @return list<Option>
     */
    private function listed(array $items): array {
        $subject = app(Subject::class);

        return array_map(function (Model $item, int $ranking) use ($subject): Option {
            $key = $item->getKey();
            $title = $subject->title($item);

            return new Option([], is_int($key) || is_string($key) ? $key : '', $ranking, $title === null ? '' : $title, method_exists($item, 'trashed') && $item->trashed());
        }, array_values($items), array_keys(array_values($items)));
    }

}
