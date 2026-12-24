<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class NewService extends CrudService {

    /**
     * @var list<string|Operation>
     */
    private array $actions = ['cancel', 'insert'];

    /**
     * @param list<string|Operation> $actions
     */
    public function actions(array $actions): static {
        $this->actions = $actions;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function new(mixed $input = null): array {
        $model = $this->model->newInstance();

        $this->attach($model);

        $form = $this->expandComposites($input, $model);
        $parents = $this->subject->parents($model, $model);

        return [
            'title' => $this->title(),
            'subtitle' => $this->subtitle($parents),
            'breadcrumbs' => $this->breadcrumbs([$model, ...$parents], $model),
            'data' => $this->initial($form, $model, $input),
            'columns' => $this->payload($form->columns, $model),
            'preference' => $this->formPreference($this->preference()),
            'orderable' => $this->orderable,
            'staged' => $this->staged,
            'actions' => $this->operations($this->passing($this->actions, $model), $this->prefix())
        ];
    }

    /**
     * What the form of a new record starts with, also before its parent exists.
     *
     * @return array<string, mixed>
     */
    public function values(mixed $input): array {
        [$model, $form] = $this->fresh($input);

        return Arr::only($this->initial($form, $model, $input), $this->names($this->local($form->columns)));
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(Form $form, mixed $input): array {
        $values = is_array($input) ? $input : [];
        $presets = [];

        foreach ($form->presets as $name => $defaults) {
            $presets = [...$presets, ...Arr::prependKeysWith($defaults, "{$name}__")];
        }

        $values = [...$presets, ...$values];
        $writable = array_values(array_filter($this->local($form->columns), $this->writable(...)));

        return Arr::only($values, $this->names($writable));
    }

    /**
     * @return array<string, mixed>
     */
    private function initial(Form $form, Model $model, mixed $input): array {
        $blank = array_fill_keys($this->names($this->local($form->columns)), null);

        return array_merge($blank, $model->toArray(), $this->defaults($form, $input));
    }

}
