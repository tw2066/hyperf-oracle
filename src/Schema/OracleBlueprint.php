<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\ColumnDefinition;

class OracleBlueprint extends Blueprint
{
    /**
     * Table comment.
     *
     * @var string
     */
    public $comment = '';

    /**
     * Column comments.
     */
    public array $commentColumns = [];

    /**
     * Database prefix variable.
     *
     * @var string
     */
    protected $prefix = '';

    /**
     * Database object max length variable.
     */
    protected int $maxLength = 30;

    /**
     * Set table prefix settings.
     */
    public function setTablePrefix(?string $prefix = ''): void
    {
        $this->prefix = $prefix ?? '';
    }

    /**
     * Set database object max length name settings.
     */
    public function setMaxLength(?int $maxLength = 30): void
    {
        $this->maxLength = $maxLength ?? 30;
    }

    /**
     * Create a new nvarchar2 column on the table.
     */
    public function nvarchar2(string $column, ?int $length = 255): ColumnDefinition
    {
        return $this->addColumn('nvarchar2', $column, compact('length'));
    }

    /**
     * Create a default index name for the table.
     *
     * @param string $type
     */
    protected function createIndexName($type, array $columns): string
    {
        if (count($columns) <= 2) {
            $shortType = [
                'primary' => 'pk',
                'foreign' => 'fk',
                'unique' => 'uk',
            ];

            $type = $shortType[$type] ?? $type;

            $index = strtolower($this->prefix . $this->table . '_' . implode('_', $columns) . '_' . $type);
            $index = str_replace(['-', '.'], '_', $index);

            while (strlen($index) > $this->maxLength) {
                $parts = explode('_', $index);
                $shortened = false;

                for ($i = 0; $i < count($parts); ++$i) {
                    $len = strlen($parts[$i]);
                    if ($len > 2) {
                        $parts[$i] = substr($parts[$i], 0, $len - 1);
                        $shortened = true;
                    }
                }

                if (! $shortened) {
                    $index = substr($index, 0, $this->maxLength);
                    break;
                }

                $index = implode('_', $parts);
            }
        } else {
            $index = substr($this->table, 0, 10) . '_comp_' . str_replace('.', '_', (string) microtime(true));
            if (strlen($index) > $this->maxLength) {
                $index = substr($index, 0, $this->maxLength);
            }
        }

        return $index;
    }
}
