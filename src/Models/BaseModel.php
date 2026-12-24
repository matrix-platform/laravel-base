<?php //>

namespace MatrixPlatform\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\Generators\Creator;
use MatrixPlatform\Models\Generators\Generates;
use MatrixPlatform\Models\Generators\Regenerates;
use MatrixPlatform\Models\Generators\Updater;
use MatrixPlatform\Support\MetadataRegistry;

abstract class BaseModel extends Model {

    const CREATED_AT = 'create_time';
    const CREATED_BY = 'creator_id';
    const TRACEABLE = true;
    const UPDATED_AT = 'update_time';
    const UPDATED_BY = 'updater_id';

    protected static function booted(): void {
        static::creating(fn (BaseModel $model) => $model->applyCreatingGenerators());
        static::updating(fn (BaseModel $model) => $model->applyUpdatingGenerators());

        if (static::TRACEABLE) {
            static::created(fn (BaseModel $model) => $model->traceAttributes(ManipulationType::Created));
            static::deleted(fn (BaseModel $model) => $model->traceDeleted());
            static::updated(fn (BaseModel $model) => $model->traceUpdated());

            if (method_exists(static::class, 'restored')) {
                static::restored(fn (BaseModel $model) => $model->traceAttributes(ManipulationType::Restored));
            }
        }
    }

    /**
     * @var array<string, class-string>
     */
    protected array $generators = [];

    /**
     * @var list<string>
     */
    protected array $untraceable = [];

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function creator(): BelongsTo {
        return $this->belongsTo(Operator::class, static::CREATED_BY);
    }

    public function lock(): static {
        $data = static::newQueryWithoutScopes()
            ->whereKey($this->getKey())
            ->lockForUpdate()
            ->firstOrFail();
        $latest = $data->getOriginal();
        $reserved = $this->reserved();

        foreach ($this->getOriginal() as $key => $value) {
            if (!in_array($key, $reserved, true) && array_get_value($latest, $key) != $value) {
                error('data-conflicted');
            }
        }

        return $this;
    }

    /**
     * @return BaseBuilder<*>
     */
    public function newEloquentBuilder($query): BaseBuilder {
        return new BaseBuilder($query);
    }

    /**
     * @return BelongsTo<Operator, $this>
     */
    public function updater(): BelongsTo {
        return $this->belongsTo(Operator::class, static::UPDATED_BY);
    }

    /**
     * What the history may show of a snapshot; a model that holds secrets masks them here.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    protected function redacted(array $snapshot): array {
        return $snapshot;
    }

    protected function serializeDate(DateTimeInterface $date): string {
        return $date->format(config('matrix.datetime-format'));
    }

    private function applyCreatingGenerators(): void {
        if (static::CREATED_BY !== null) {
            $this->setAttribute(static::CREATED_BY, app(Creator::class)->generate(null, $this));
        }

        if (static::UPDATED_AT !== null) {
            $this->setAttribute(static::UPDATED_AT, null);
        }

        if (static::UPDATED_BY !== null) {
            $this->setAttribute(static::UPDATED_BY, null);
        }

        foreach ($this->generators as $name => $class) {
            if (is_a($class, Generates::class, true)) {
                $this->setAttribute($name, app($class)->generate($this->getAttribute($name), $this));
            }
        }
    }

    private function applyUpdatingGenerators(): void {
        if (static::UPDATED_BY !== null) {
            $this->setAttribute(static::UPDATED_BY, app(Updater::class)->regenerate(null, $this));
        }

        foreach ($this->generators as $name => $class) {
            if (is_a($class, Regenerates::class, true)) {
                $this->setAttribute($name, app($class)->regenerate($this->getAttribute($name), $this));
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function decoded(array $data): array {
        foreach (array_intersect_key($data, $this->getCasts()) as $name => $value) {
            $cast = $this->castAttribute($name, $value);
            $data[$name] = $cast instanceof DateTimeInterface ? $this->serializeDate($cast) : $cast;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function getTraceables(array $data, bool $truncate = true): array {
        $ranking = app(MetadataRegistry::class)->of(static::class)?->ranking;

        Arr::forget($data, $this->untraceable);
        Arr::forget($data, Arr::whereNotNull([...$this->reserved(), $ranking]));

        return $truncate ? Arr::whereNotNull($data) : $data;
    }

    /**
     * @return list<string>
     */
    private function reserved(): array {
        return array_values(Arr::whereNotNull([
            $this->getKeyName(),
            static::CREATED_AT,
            static::CREATED_BY,
            static::UPDATED_AT,
            static::UPDATED_BY
        ]));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function serialized(array $data): array {
        foreach ($data as $name => $value) {
            if ($value instanceof DateTimeInterface) {
                $data[$name] = $this->serializeDate($value);
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function trace(ManipulationType $type, ?array $before, ?array $after): void {
        $before = $before === null ? null : $this->redacted($before);
        $after = $after === null ? null : $this->redacted($after);
        $log = new ManipulationLog();

        $log->type = $type;
        $log->data_type = $this->getTable();
        $log->data_id = strval($this->getKey());
        $log->before = $before === [] ? (object) [] : $before;
        $log->after = $after === [] ? (object) [] : $after;

        $log->save();
    }

    private function traceAttributes(ManipulationType $type): void {
        $this->trace($type, null, $this->decoded($this->getTraceables($this->getAttributes())));
    }

    private function traceDeleted(): void {
        $original = Arr::map($this->getTraceables($this->getRawOriginal(), false), fn (mixed $_, string $name) => $this->getOriginal($name));

        $this->trace(ManipulationType::Deleted, $this->serialized(Arr::whereNotNull($original)), null);
    }

    private function traceUpdated(): void {
        $changes = $this->getTraceables($this->getChanges(), false);

        if ($changes === []) {
            return;
        }

        $before = Arr::map($changes, fn (mixed $_, string $name) => $this->getOriginal($name));

        $this->trace(ManipulationType::Updated, $this->serialized($before), $this->decoded($changes));
    }

}
