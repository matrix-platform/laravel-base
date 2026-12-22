<?php //>

namespace MatrixPlatform\Services\Admin\Shared;

use MatrixPlatform\Columns\ColumnResolver;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\SearchableOptions;
use MatrixPlatform\Columns\Syntax\ColumnParser;
use MatrixPlatform\Support\MetadataRegistry;

class LookupService {

    public function __construct(private SharedModelResolver $resolver, private ColumnResolver $columns, private MetadataRegistry $registry) {}

    /**
     * @return list<Option>
     */
    public function query(string $prefix, string $name, string $keyword): array {
        $class = $this->resolver->permitAny($prefix, ['query', 'insert', 'update']);

        if (!array_key_exists($name, $this->registry->requireDefinitions($class))) {
            invalid('name', 'in');
        }

        $options = $this->columns->resolve((new ColumnParser())->parse($name), new $class())->options;

        if (!$options instanceof SearchableOptions) {
            invalid('name', 'in');
        }

        return $options->search($keyword);
    }

}
