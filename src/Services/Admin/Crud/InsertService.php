<?php //>

namespace MatrixPlatform\Services\Admin\Crud;

use Illuminate\Support\Facades\DB;

class InsertService extends CrudService {

    public function check(mixed $input): void {
        DB::beginTransaction();

        try {
            [$model, $form] = $this->fresh($input);

            $this->assign($form, $model, $this->validated($form, $input));
            $this->inspect($model);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function form(mixed $input): array {
        [$model, $form] = $this->fresh($input);

        return $this->payload($form->columns, $model);
    }

    /**
     * @return array{id: mixed}
     */
    public function insert(mixed $input): array {
        $model = $this->model->newInstance();

        $this->attach($model);

        $form = $this->expandComposites($input, $model);

        $this->store($form, $model, $input);

        return ['id' => $model->getKey()];
    }

}
