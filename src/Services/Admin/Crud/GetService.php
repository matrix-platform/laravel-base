<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class GetService extends CrudService {

    /**
     * @var list<string|Operation>
     */
    private array $actions = ['cancel', 'update'];

    /**
     * @var (Closure(Model): bool)|null
     */
    private ?Closure $editable = null;

    /**
     * @param list<string|Operation> $actions
     */
    public function actions(array $actions): static {
        $this->actions = $actions;

        return $this;
    }

    /**
     * @param Closure(Model): bool $editable
     */
    public function editable(Closure $editable): static {
        $this->editable = $editable;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int|string $id): array {
        $model = $this->complete($this->plan($this->columns))->findOrFail($id);

        $form = $this->expandComposites(null, $model);

        $this->inspect($model);

        $parents = $this->subject->parents($model, $model);
        $names = [...$this->names($form->columns), $this->model->getKeyName()];
        $foreign = $this->foreign();

        if ($foreign !== null) {
            $names[] = $foreign;
        }

        return [
            'title' => $this->title(),
            'subtitle' => $this->subject->title($model),
            'breadcrumbs' => $this->breadcrumbs([$model, ...$parents], $model),
            'data' => $this->flattenComposites($form, $this->dated(Arr::only($model->toArray(), $names), $model, $form->columns), $model),
            'columns' => $this->described($form, $model),
            'preference' => $this->formPreference($this->preference()),
            'orderable' => $this->orderable,
            'staged' => $this->staged,
            'actions' => $this->operations($this->passing($this->traceable($this->actions), $model), $this->prefix())
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function described(Form $form, Model $model): array {
        $columns = $this->payload($form->columns, $model);

        if ($this->editable === null || ($this->editable)($model)) {
            return $columns;
        }

        return array_map(fn (array $column): array => [...$column, 'writable' => false], $columns);
    }

}
