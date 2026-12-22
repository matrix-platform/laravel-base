<?php //>

namespace MatrixPlatform\Columns\Options;

interface SearchableOptions extends OptionProvider {

    /**
     * @param list<int|string> $ids
     * @return list<Option>
     */
    public function find(array $ids, bool $trashed = false): array;

    /**
     * @return list<Option>
     */
    public function search(string $keyword): array;

    /**
     * @return list<Option>
     */
    public function titled(string $title): array;

}
