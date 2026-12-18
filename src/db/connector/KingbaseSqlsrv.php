<?php

// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2025 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
declare(strict_types=1);

namespace think\db\connector;

use PDO;
use think\db\BaseQuery;
use think\db\concern\KingbaseConnection;

/**
 * KingbaseES SQL Server 兼容模式数据库连接器。
 * 表名列表及事务控制继承原 Sqlsrv/PDOConnection。
 */
class KingbaseSqlsrv extends Sqlsrv
{
    use KingbaseConnection;

    /**
     * 读取目标 Schema 内的字段，目录筛选值始终通过 PDO 参数传递。
     * 未指定 Schema 时使用实际查询会话解析表名，不假定表位于搜索路径的第一个 Schema。
     * 保持原 Sqlsrv 字段结构，从真实列和主键约束读取对应标记。
     */
    public function getFields(string $tableName): array
    {
        $target = $this->resolveKingbaseMetadataTable($tableName);
        if (null === $target) {
            return [];
        }

        [$schema, $table] = $target;
        $bind = ['schema_name' => [$schema, PDO::PARAM_STR], 'table_name' => [$table, PDO::PARAM_STR]];
        // Issue #1：SQL Server 模式下 getFields() 存在 notnull/autoinc 恒为 false、
        // 主键未过滤 PRIMARY KEY 且仅取首行。
        // 按目录识别非空、自增和全部真实主键列。
        $sql = <<<'SQL'
SELECT c.column_name, c.data_type, c.character_maximum_length, c.column_default, c.is_nullable,
       CASE WHEN EXISTS (
           SELECT 1
           FROM pg_catalog.pg_constraint AS pk
           WHERE pk.conrelid = rel.oid AND pk.contype = 'p' AND a.attnum = ANY(pk.conkey)
       ) THEN 1 ELSE 0 END AS is_primary,
       CASE
           WHEN a.attname IS NULL THEN 0
           WHEN a.attidentity <> '' THEN 1
           WHEN pg_catalog.pg_get_serial_sequence(
               pg_catalog.format('%I.%I', ns.nspname, rel.relname), a.attname
           ) IS NOT NULL THEN 1
           ELSE 0
       END AS is_autoinc
FROM information_schema.tables AS t
JOIN information_schema.columns AS c
  ON t.table_catalog = c.table_catalog
 AND t.table_schema = c.table_schema
 AND t.table_name = c.table_name
LEFT JOIN pg_catalog.pg_namespace AS ns ON ns.nspname = c.table_schema
LEFT JOIN pg_catalog.pg_class AS rel ON rel.relnamespace = ns.oid AND rel.relname = c.table_name
LEFT JOIN pg_catalog.pg_attribute AS a
  ON a.attrelid = rel.oid AND a.attname = c.column_name AND a.attnum > 0 AND NOT a.attisdropped
WHERE t.table_schema = :schema_name AND t.table_name = :table_name
ORDER BY c.ordinal_position
SQL;
        $rows = $this->readKingbaseMetadata($sql, $bind, static fn (\PDOStatement $statement) => $statement->fetchAll(PDO::FETCH_ASSOC));

        $info = [];
        foreach ($rows as $row) {
            $row = array_change_key_case($row);
            $field = $row['column_name'];
            $info[$field] = [
                'name' => $field,
                'type' => $this->completeKingbaseBitType($row['data_type'], $row['character_maximum_length'] ?? null),
                'notnull' => 'NO' === strtoupper((string) $row['is_nullable']),
                'default' => $row['column_default'],
                'primary' => 1 === (int) $row['is_primary'],
                'autoinc' => 1 === (int) $row['is_autoinc'],
            ];
        }

        return $this->fieldCase($info);
    }

    /** 保留 SQL Server 模式自动发现的生成键的字符串返回。 */
    protected function autoInsIDType(BaseQuery $query, string $insertId)
    {
        $field = $query->getAutoInc();
        if (is_string($field) && $field === $this->getAutoInc($query->getTable())) {
            return $insertId;
        }

        return parent::autoInsIDType($query, $insertId);
    }

    /**
     * 返回本连接器要求的 KingbaseES 兼容模式。
     *
     * @return string 固定返回 sqlserver
     */
    protected function getExpectedKingbaseMode(): string
    {
        return 'sqlserver';
    }
}
