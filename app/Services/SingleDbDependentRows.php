<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The rows of a gym move's data package that have no gym_id of their own but
 * belong to rows that do, found by walking the database's foreign keys: a
 * support ticket's messages, a transaction's items, an SMS add-on's messages
 * and ledger. Both ends of a move use this, so a gym leaving the admin node
 * carries the same child rows as one leaving a client node.
 */
class SingleDbDependentRows
{
    public function __construct(
        private SingleDbTenantPackageImporter $importer,
    ) {}

    /**
     * Start from the gym_id-scoped rows already in the package and follow
     * foreign keys to their child rows, until no new rows turn up. Tables
     * already in the package are left as they are.
     *
     * @param  array<string,array<int,array<string,mixed>>>  $exportTables
     * @param  array<int,string>  $excludedTables
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function export(string $dbName, array $exportTables, array $excludedTables): array
    {
        if ($exportTables === []) {
            return [];
        }

        $relations = $this->importer->foreignKeyRelations($dbName, $excludedTables);
        if ($relations === []) {
            return [];
        }

        $requiredParentColumnsByTable = [];
        foreach ($relations as $relation) {
            $parentTable = (string) ($relation['parent_table'] ?? '');
            $parentColumn = (string) ($relation['parent_column'] ?? '');
            if ($parentTable === '' || $parentColumn === '') {
                continue;
            }
            $requiredParentColumnsByTable[$parentTable][$parentColumn] = true;
        }

        $selectedRowsByTable = [];
        $knownValues = [];

        foreach ($exportTables as $table => $rows) {
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $rowKey = $this->rowKey($row);
                $selectedRowsByTable[$table][$rowKey] = $row;

                $requiredColumns = array_keys($requiredParentColumnsByTable[$table] ?? []);
                foreach ($requiredColumns as $column) {
                    if (! array_key_exists($column, $row)) {
                        continue;
                    }
                    $this->importer->addKnownValue($knownValues, $table, $column, $row[$column]);
                }
            }
        }

        $processedRelationValues = [];
        $maxPasses = max(1, count($relations) * 4);

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $newRowsAdded = 0;

            foreach ($relations as $relation) {
                $childTable = (string) ($relation['child_table'] ?? '');
                $childColumn = (string) ($relation['child_column'] ?? '');
                $parentTable = (string) ($relation['parent_table'] ?? '');
                $parentColumn = (string) ($relation['parent_column'] ?? '');

                if ($childTable === '' || $childColumn === '' || $parentTable === '' || $parentColumn === '') {
                    continue;
                }

                $parentValues = $this->importer->knownValues($knownValues, $parentTable, $parentColumn);
                if ($parentValues === []) {
                    continue;
                }

                $relationKey = $childTable.':'.$childColumn.':'.$parentTable.':'.$parentColumn;
                $seenValues = $processedRelationValues[$relationKey] ?? [];
                $unprocessedValues = [];

                foreach ($parentValues as $value) {
                    $valueKey = $this->importer->valueKey($value);
                    if ($valueKey === null || isset($seenValues[$valueKey])) {
                        continue;
                    }

                    $unprocessedValues[$valueKey] = $value;
                }

                if ($unprocessedValues === []) {
                    continue;
                }

                foreach (array_chunk(array_values($unprocessedValues), 1000) as $chunk) {
                    $childRows = DB::table($childTable)->whereIn($childColumn, $chunk)->get();

                    foreach ($childRows as $record) {
                        $row = (array) $record;
                        $rowKey = $this->rowKey($row);

                        if (isset($selectedRowsByTable[$childTable][$rowKey])) {
                            continue;
                        }

                        $selectedRowsByTable[$childTable][$rowKey] = $row;
                        $newRowsAdded++;

                        $requiredColumns = array_keys($requiredParentColumnsByTable[$childTable] ?? []);
                        foreach ($requiredColumns as $column) {
                            if (! array_key_exists($column, $row)) {
                                continue;
                            }
                            $this->importer->addKnownValue($knownValues, $childTable, $column, $row[$column]);
                        }
                    }
                }

                foreach (array_keys($unprocessedValues) as $valueKey) {
                    $processedRelationValues[$relationKey][$valueKey] = true;
                }
            }

            if ($newRowsAdded === 0) {
                break;
            }
        }

        $dependentTables = [];
        foreach ($selectedRowsByTable as $table => $rowsByKey) {
            if (array_key_exists($table, $exportTables)) {
                continue;
            }

            $dependentTables[$table] = array_values($rowsByKey);
        }

        return $dependentTables;
    }

    /**
     * @param  array<string,mixed>  $row
     */
    private function rowKey(array $row): string
    {
        if (array_key_exists('id', $row)) {
            $idValue = $row['id'];
            if ($idValue !== null && (is_scalar($idValue) || $idValue instanceof \Stringable)) {
                return 'id:'.(string) $idValue;
            }
        }

        ksort($row);

        try {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $encoded = serialize($row);
        }

        return 'hash:'.sha1((string) $encoded);
    }
}
