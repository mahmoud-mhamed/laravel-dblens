<?php

namespace MahmoudMhamed\DbLens\Support;

use MahmoudMhamed\DbLens\Services\SchemaInspector;

/** Which input the inline editor uses for a column. */
final class CellKind
{
    /**
     * @param  array{name:string,type:string,nullable:bool}  $column
     * @param  ?array  $foreignKey  the column's foreign key
     * @param  ?array  $cases  cases of the PHP enum the model casts it to
     * @return array{name:string,kind:string,nullable:bool,masked:bool,computed:bool,options:array}
     */
    public static function describe(array $column, ?array $foreignKey, ?array $cases): array
    {
        $type = strtolower($column['type']);
        $masked = MaskedColumns::has($column['name']);
        $options = [];

        $kind = match (true) {
            // Its value is never sent, so there is nothing to choose an input by.
            $masked => 'text',
            $foreignKey !== null => 'fk',
            ! empty($cases) => 'select',
            (bool) preg_match('/^enum\((.*)\)$/s', $column['type'], $m) => 'select',
            (bool) preg_match('/tinyint\(1\)|^bool|^bit$/', $type) => 'select',
            str_starts_with($type, 'json') => 'json',
            str_contains($type, 'text') => 'textarea',
            (bool) preg_match('/datetime|timestamp/', $type) => 'datetime',
            (bool) preg_match('/^date($|[^t])/', $type) => 'date',
            (bool) preg_match('/^((tiny|small|medium|big)?int(eger|\d)?|decimal|numeric|float\d?|double|real)\b/', $type) => 'number',
            default => 'text',
        };

        if ($kind === 'select') {
            if (! empty($cases)) {
                foreach ($cases as $case) $options[] = [(string) $case['value'], (string) $case['label']];
            } elseif (isset($m[1])) {
                preg_match_all("/'((?:[^']|'')*)'/", $m[1], $values);
                foreach ($values[1] as $value) $options[] = array_fill(0, 2, str_replace("''", "'", $value));
            } else {
                $options = [['0', '0'], ['1', '1']];
            }
        }

        return ['name' => $column['name'], 'kind' => $kind, 'nullable' => (bool) $column['nullable'], 'masked' => $masked, 'computed' => SchemaInspector::isGenerated($column), 'options' => $options];
    }
}
