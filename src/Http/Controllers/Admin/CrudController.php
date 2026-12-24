<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use MatrixPlatform\Attributes\Action;
use MatrixPlatform\Columns\ColumnType;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Http\Controllers\BaseController;
use MatrixPlatform\Models\BaseModel;
use MatrixPlatform\Services\Admin\Crud\ArrangeService;
use MatrixPlatform\Services\Admin\Crud\CopyService;
use MatrixPlatform\Services\Admin\Crud\CrudService;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\ExportService;
use MatrixPlatform\Services\Admin\Crud\GetService;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\NewService;
use MatrixPlatform\Services\Admin\Crud\SortService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\Subject;

abstract class CrudController extends BaseController {

    protected ?bool $arrangeable = null;

    /**
     * @var list<string>
     */
    protected array $counts = [];

    /**
     * @var list<string|array<string, mixed>>|null
     */
    protected ?array $exports = null;

    /**
     * @var list<string|array<string, mixed>>|null
     */
    protected ?array $imports = null;

    /**
     * @var list<string|array<string, mixed>>|null
     */
    protected ?array $inserts = null;

    /**
     * @var list<string|array<string, mixed>>|null
     */
    protected ?array $lists = null;

    /**
     * @var class-string<BaseModel>
     */
    protected string $model;

    protected ?string $mount = null;

    protected bool $movable = false;

    /**
     * @var list<string>
     */
    protected array $readonly = [];

    /**
     * @var list<string>
     */
    protected array $selects = [];

    protected ?bool $sortable = null;

    /**
     * @var list<string>
     */
    protected array $sorting = [];

    protected bool $standalone = false;

    /**
     * @var list<string|array<string, mixed>>
     */
    protected array $updates = [];

    /**
     * @var BaseModel|null
     */
    private ?Model $instance = null;

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function arrange(Request $request): array {
        return $this->arranger($request)->items();
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('arrange/save')]
    public function arrangeSave(Request $request): array {
        return $this->arranger($request)->save($request->all());
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('{id}/copy')]
    public function copy(Request $request): array {
        return $this->onCopy($this->service(CopyService::class))->copy($this->identifier($request));
    }

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function delete(Request $request): array {
        return $this->onDelete($this->service(DeleteService::class))->delete($request->all());
    }

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function export(Request $request): array {
        $service = $this->onExport($this->service(ExportService::class));
        $queued = $service->enqueue($request->all());

        return $queued === null ? $service->export($request->all()) : $queued;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function exporter(string $mount, array $params): ExportService {
        return $this->onExport($this->service(ExportService::class, $mount, $params));
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('{id}')]
    public function get(Request $request): array {
        return $this->onGet($this->service(GetService::class)->editable($this->editable(...)))->get($this->identifier($request));
    }

    public function historyVisible(int|string $id): bool {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function insert(Request $request): array {
        $service = $this->onInsert($this->service(InsertService::class));

        return $this->persist($request, fn (): array => $service->insert($request->all()));
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('')]
    public function list(Request $request): array {
        return $this->onList($this->service(ListService::class))->list($request->all());
    }

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function new(Request $request): array {
        return $this->onNew($this->service(NewService::class))->new($request->all());
    }

    /**
     * @return Builder<BaseModel>
     */
    public function scopedQuery(): Builder {
        $query = $this->instance()->newQuery();

        foreach ($this->restrictions() as $restriction) {
            $restriction($query);
        }

        return $query;
    }

    /**
     * @template TService of CrudService
     * @param class-string<TService> $class
     * @param ?array<string, mixed> $params
     * @return TService
     */
    public function service(string $class, ?string $mount = null, ?array $params = null): CrudService {
        $service = $this->prepare(new $class($this->model), request());

        if ($mount !== null) {
            $service->mount($mount);
        }

        if ($params !== null) {
            $service->params($params);
        }

        return $service;
    }

    /**
     * @return array<string, mixed>
     */
    #[Action]
    public function sort(Request $request): array {
        return $this->sorter($request)->items();
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('sort/save')]
    public function sortSave(Request $request): array {
        return $this->sorter($request)->sort($request->all());
    }

    /**
     * @return array<string, mixed>
     */
    #[Action('{id}/update')]
    public function update(Request $request): array {
        $service = $this->onUpdate($this->service(UpdateService::class)->movable($this->movable));

        return $this->persist($request, fn (): array => $service->update($this->identifier($request), $request->all()));
    }

    /**
     * Whether the form of this record takes changes at all; it shows, it does not refuse a write.
     */
    protected function editable(Model $model): bool {
        return true;
    }

    /**
     * @return array<string, Closure>
     */
    protected function filters(): array {
        return [];
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    protected function forming(): array {
        return $this->inserts === null ? $this->updates() : $this->inserts;
    }

    protected function identifier(Request $request): string {
        return strval($request->route('id'));
    }

    /**
     * @return BaseModel
     */
    protected function instance(): Model {
        if ($this->instance === null) {
            $this->instance = new $this->model();
        }

        return $this->instance;
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    protected function listing(): array {
        if ($this->lists !== null) {
            return $this->withCounts($this->lists);
        }

        if ($this->updates !== []) {
            return $this->withCounts($this->updates);
        }

        $definitions = app(MetadataRegistry::class)->definitions($this->model) ?: [];
        $excluded = $this->arranging();
        $names = [];

        foreach ($this->derived() as $name) {
            if (in_array($name, $excluded, true)) {
                continue;
            }

            if (Presentation::listable($definitions[$name]->presentation)) {
                $names[] = $this->joined($name);
            }
        }

        return [...$names, ...$this->counted()];
    }

    protected function onArrange(ArrangeService $service): ArrangeService {
        return $service->rankable($this->sortable())->descending($this->descending());
    }

    protected function onCopy(CopyService $service): CopyService {
        return $service;
    }

    protected function onDelete(DeleteService $service): DeleteService {
        return $service;
    }

    protected function onExport(ExportService $service): ExportService {
        $listing = $this->listing();

        return $this->filtered($service)
            ->columns($this->exports === null ? $listing : $this->exports)
            ->filterColumns($listing)
            ->optionals($this->optionals())
            ->selectable($this->exports === null)
            ->selects($this->selects)
            ->sorting($this->sorting());
    }

    protected function onGet(GetService $service): GetService {
        return $service->columns([...$this->updates(), ...$this->audited()])->orderable($this->updates());
    }

    protected function onImport(ImportService $service): ImportService {
        return $this->writing($service->columns($this->imports === null ? $this->forming() : $this->imports));
    }

    protected function onInsert(InsertService $service): InsertService {
        return $this->writing($service->columns($this->forming()));
    }

    protected function onList(ListService $service): ListService {
        return $this->filtered($service)
            ->columns($this->listing())
            ->optionals($this->optionals())
            ->sorting($this->sorting())
            ->selects($this->selects)
            ->sortable($this->sortable())
            ->arrangeable($this->arrangeable());
    }

    protected function onNew(NewService $service): NewService {
        return $service->columns($this->forming())->orderable($this->updates());
    }

    protected function onSort(SortService $service): SortService {
        return $service->descending($this->descending());
    }

    protected function onUpdate(UpdateService $service): UpdateService {
        return $this->writing($service->columns($this->updates()));
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    protected function optionals(): array {
        return $this->updates();
    }

    /**
     * @param Closure(): array<string, mixed> $write
     * @return array<string, mixed>
     */
    protected function persist(Request $request, Closure $write): array {
        return $write();
    }

    /**
     * @template TService of CrudService
     * @param TService $service
     * @return TService
     */
    protected function prepare(CrudService $service, Request $request): CrudService {
        $route = $request->route();
        $mount = $route instanceof Route ? $route->getAction('mount') : null;

        return $this->restrict($service
            ->standalone($this->standalone)
            ->mount(is_string($mount) ? $mount : $this->mount)
            ->params($route instanceof Route ? $route->parameters() : []));
    }

    protected function ranking(): ?string {
        return app(MetadataRegistry::class)->of($this->model)?->ranking;
    }

    protected function sortable(): bool {
        if ($this->sortable !== null) {
            return $this->sortable;
        }

        $ranking = $this->ranking();

        return $ranking !== null && ($this->sorting === [] || $this->sorting === [$ranking] || $this->sorting === ["-{$ranking}"]);
    }

    protected function standalone(): bool {
        return $this->standalone;
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    protected function updates(): array {
        if ($this->updates !== []) {
            return $this->updates;
        }

        return array_map(fn (string $name): string => in_array($name, $this->readonly, true) ? "!{$name}" : $name, $this->derived());
    }

    /**
     * @return (Closure(Builder<BaseModel>): void)|null
     */
    protected function visibility(): ?Closure {
        return null;
    }

    /**
     * @template TService of InsertService|UpdateService|ImportService
     * @param TService $service
     * @return TService
     */
    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return $service;
    }

    private function arrangeable(): bool {
        if ($this->arrangeable !== null) {
            return $this->arrangeable;
        }

        return app(MetadataRegistry::class)->of($this->model)?->schedule() !== null;
    }

    private function arranger(Request $request): ArrangeService {
        if (!$this->arrangeable()) {
            error('data-not-found', 404);
        }

        return $this->onArrange($this->service(ArrangeService::class));
    }

    /**
     * @return list<string>
     */
    private function arranging(): array {
        if (!$this->arrangeable()) {
            return [];
        }

        $metadata = app(MetadataRegistry::class)->of($this->model);

        return array_values(Arr::whereNotNull([$metadata?->enable, $metadata?->disable]));
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    private function audited(): array {
        $definitions = app(MetadataRegistry::class)->definitions($this->model);

        if ($definitions === null) {
            return [];
        }

        $columns = [];

        foreach (array_intersect(array_keys($definitions), array_keys(Definitions::auditings())) as $name) {
            $relation = substr($name, 0, -3);

            $columns[] = str_ends_with($name, '_id') ? ['name' => "{$relation}={$relation}.username", 'readonly' => true, 'section' => 'other'] : "!{$name}";
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function counted(): array {
        return array_map(fn (string $name): string => "count({$name})", $this->counts);
    }

    /**
     * @return list<string>
     */
    private function derived(): array {
        $definitions = app(MetadataRegistry::class)->definitions($this->model);

        if ($definitions === null) {
            return [];
        }

        $foreign = app(Subject::class)->foreign($this->instance());
        $reserved = [...array_keys(Definitions::primaryKey()), ...array_keys(Definitions::auditings())];
        $excluded = Arr::whereNotNull([...$reserved, $this->ranking(), $foreign]);
        $names = array_diff(array_keys($definitions), $excluded);

        return array_values(array_filter($names, fn (string $name): bool => $this->shown($definitions[$name])));
    }

    private function descending(): bool {
        $ranking = $this->ranking();

        return $ranking !== null && $this->sorting === ["-{$ranking}"];
    }

    /**
     * @template T of CrudService
     * @param T $service
     * @return T
     */
    private function filtered(CrudService $service): CrudService {
        foreach ($this->filters() as $name => $apply) {
            $service->filterUsing($name, $apply);
        }

        return $service;
    }

    private function joined(string $name): string {
        if (!str_ends_with($name, '_id')) {
            return $name;
        }

        $relation = substr($name, 0, -3);
        $related = app(Subject::class)->belongsTo($this->instance(), $relation);

        if ($related === null) {
            return $name;
        }

        $metadata = app(MetadataRegistry::class)->of($related->getRelated()::class);

        return $metadata === null ? $name : "{$relation}.{$metadata->title}";
    }

    /**
     * @return (Closure(Builder<BaseModel>): void)|null
     */
    private function lineage(): ?Closure {
        $subject = app(Subject::class);
        $model = $this->instance();
        $foreign = $subject->recursive($model) ? $subject->foreign($model) : null;

        if ($foreign === null) {
            return null;
        }

        $standalone = $this->standalone();

        return function (Builder $query) use ($foreign, $standalone): void {
            $column = $query->qualifyColumn($foreign);

            if ($standalone) {
                $query->whereNull($column);
            } else {
                $query->whereNotNull($column);
            }
        };
    }

    /**
     * @template TService of CrudService
     * @param TService $service
     * @return TService
     */
    private function restrict(CrudService $service): CrudService {
        foreach ($this->restrictions() as $restriction) {
            $service->scope($restriction);
        }

        return $service;
    }

    /**
     * @return list<Closure(Builder<BaseModel>): void>
     */
    private function restrictions(): array {
        return array_values(array_filter([$this->lineage(), $this->visibility()]));
    }

    private function shown(Definition $definition): bool {
        if ($definition->presentation === Presentation::Hidden) {
            return false;
        }

        return $definition->presentation !== null || $definition->type !== ColumnType::Json;
    }

    private function sorter(Request $request): SortService {
        if (!$this->sortable()) {
            error('data-not-found', 404);
        }

        return $this->onSort($this->service(SortService::class));
    }

    /**
     * @return list<string>
     */
    private function sorting(): array {
        if ($this->sorting !== []) {
            return $this->sorting;
        }

        $ranking = $this->ranking();

        return $ranking === null ? [$this->instance()->getKeyName()] : [$ranking];
    }

    /**
     * @param list<string|array<string, mixed>> $columns
     * @return list<string|array<string, mixed>>
     */
    private function withCounts(array $columns): array {
        return [...$columns, ...array_values(array_filter($this->counted(), fn (string $count): bool => !in_array($count, $columns, true)))];
    }

}
