<?php

// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2025 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
declare(strict_types=1);

namespace think\db\concern;

use PDO;
use PDOStatement;
use WeakReference;

/**
 * 按实际数据库对象定位和缓存 KingbaseES 字段元数据。
 */
trait KingbaseMetadata
{
    /** @var array<string, array{string, string, string, string, int}> */
    private array $kingbaseMetadataLookups = [];

    /** @var string[] */
    private array $kingbaseInternalMetadataSql = [];

    /** @var array{WeakReference, WeakReference, mixed}|null */
    private ?array $kingbaseInsertIdentity = null;

    /**
     * 解析单表引用。引号内部的点和空格是名称的一部分，别名不参与目录定位。
     *
     * @return array<int, string>|null
     */
    private function kingbaseMetadataNameParts(string $tableName): ?array
    {
        $bare = '[\pL_#][\pL\pM\pN_@$#]*';
        $doubleQuoted = '"(?:[^"]|"")+"';
        $delimiters = match ($this->getExpectedKingbaseMode()) {
            'mysql' => '|\x60(?:[^\x60]|\x60\x60)+\x60',
            'sqlserver' => '|\[(?:[^\]]|\]\])+\]',
            default => '',
        };
        $name = '(?:' . $bare . '|' . $doubleQuoted . $delimiters . ')';
        $reference = '(' . $name . ')(?:\s*\.\s*(' . $name . '))?';
        if ('sqlserver' === $this->getExpectedKingbaseMode()) {
            $reference .= '(?:\s*\.\s*(' . $name . '))?';
        }

        if (1 !== preg_match('~\A\s*' . $reference . '(?:\s+(?:AS\s+)?' . $name . ')?\s*\z~iu', $tableName, $matches)) {
            return null;
        }

        return array_values(array_filter(array_slice($matches, 1), static fn (string $part): bool => '' !== $part));
    }

    /**
     * 使用当前会话定位名称。Schema 和表名取自目录，不在 PHP 侧折叠大小写。
     *
     * @return array{string, string, string, string, int}|null Schema、表名、OID、数据库、PDO 标识
     */
    protected function resolveKingbaseMetadataTable(string $tableName): ?array
    {
        // Issue #2：三模式 getFields() 表定位策略不统一，受 search_path 多 Schema 与 enable_ci 大小写规则影响。
        // 统一使用服务端 to_regclass 定位实际对象，并按实际对象隔离字段缓存。
        if (isset($this->kingbaseMetadataLookups[$tableName])) {
            return $this->kingbaseMetadataLookups[$tableName];
        }

        $parts = $this->kingbaseMetadataNameParts($tableName);
        if (null === $parts) {
            return null;
        }

        $relation = implode('.', $parts);
        $lookup = 'pg_catalog.to_regclass(:relation)';
        $bind = ['relation' => [$relation, PDO::PARAM_STR]];
        if ('oracle' === $this->getExpectedKingbaseMode() && !str_contains($relation, '"')) {
            // Oracle Builder 会为普通标识符加双引号。先按生成 SQL 的大小写定位，
            // 精确名称不存在时，再交由服务端按未加引号的规则查找。
            $quoted = implode('.', array_map(static fn (string $part): string => '"' . $part . '"', $parts));
            $lookup = 'COALESCE(pg_catalog.to_regclass(:quoted), pg_catalog.to_regclass(:relation))';
            $bind['quoted'] = [$quoted, PDO::PARAM_STR];
        }

        return $this->readKingbaseMetadata(
            'SELECT n.nspname, c.relname, c.oid, pg_catalog.current_database() '
            . 'FROM pg_catalog.pg_class AS c JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace '
            . 'WHERE c.oid = ' . $lookup,
            $bind,
            function (PDOStatement $statement): ?array {
                $resolved = $statement->fetch(PDO::FETCH_NUM);
                if (false === $resolved) {
                    return null;
                }

                $target = array_map('strval', $resolved);
                $target[] = $this->linkID instanceof PDO ? spl_object_id($this->linkID) : 0;

                return $target;
            }
        );
    }

    /** 目录探测仍由框架选择读写连接，不替换应用当前的 SQL、绑定和语句。 */
    protected function readKingbaseMetadata(string $sql, array $bind, callable $read)
    {
        $original = $this->PDOStatement;
        $link = $this->linkID;
        $previousSql = $this->queryStr;
        $previousBind = $this->bind;
        $previousStartTime = $this->queryStartTime;
        $statement = null;

        // PDO_KDB 的后续 SELECT 可能改写 lastInsertId。记录的是这次已成功执行的
        // INSERT / REPLACE 在原 PDO 上的结果，不将目录结果或别的连接的值当作生成键。
        if ($link instanceof PDO && $original instanceof PDOStatement
            && in_array($this->getExpectedKingbaseMode(), ['mysql', 'sqlserver'], true)
            && 1 === preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $previousSql)
            && !$this->kingbaseInsertIdentityIsCurrent()
            && $original->rowCount() > 0) {
            $this->kingbaseInsertIdentity = [WeakReference::create($link), WeakReference::create($original), parent::getAutoID()];
        }

        $this->kingbaseInternalMetadataSql[] = $sql;
        try {
            $statement = $this->getPDOStatement($sql, $bind);

            return $read($statement);
        } finally {
            try {
                if (null !== $statement && $statement !== $original) {
                    $statement->closeCursor();
                }
            } finally {
                array_pop($this->kingbaseInternalMetadataSql);
                $this->queryStr = $previousSql;
                $this->bind = $previousBind;
                $this->queryStartTime = $previousStartTime;

                if ($link === $this->linkID || (null !== $link && in_array($link, $this->links, true))) {
                    $this->linkID = $link;
                    $this->PDOStatement = $original;
                } else {
                    // 目录查询触发重连时，不恢复旧连接关联的游标。
                    $this->PDOStatement = null;
                }
            }
        }
    }

    /** 保留正常 SQL 和连接监控，只隐去适配层内部目录语句。 */
    protected function trigger(string $sql = '', bool $master = false): void
    {
        if ('' !== $sql || !in_array($this->queryStr, $this->kingbaseInternalMetadataSql, true)) {
            parent::trigger($sql, $master);
        }
    }

    public function getAutoID(?string $sequence = null)
    {
        if (null === $sequence && $this->kingbaseInsertIdentityIsCurrent()) {
            return $this->kingbaseInsertIdentity[2];
        }

        return parent::getAutoID($sequence);
    }

    private function kingbaseInsertIdentityIsCurrent(): bool
    {
        return null !== $this->kingbaseInsertIdentity
            && $this->linkID instanceof PDO
            && $this->PDOStatement instanceof PDOStatement
            && $this->kingbaseInsertIdentity[0]->get() === $this->linkID
            && $this->kingbaseInsertIdentity[1]->get() === $this->PDOStatement;
    }

    /**
     * 保留原接口的返回形状，但不在读取目录前把带引号的名称按空格截断。
     */
    public function getTableInfo(array|string $tableName, string $fetch = '')
    {
        if (is_array($tableName)) {
            $tableName = key($tableName) ?: current($tableName);
        }

        if (!is_string($tableName) || null === $this->kingbaseMetadataNameParts($tableName)) {
            return [];
        }

        $info = $this->getSchemaInfo($tableName);

        return $fetch && array_key_exists($fetch, $info) ? $info[$fetch] : $info;
    }

    /**
     * 先定位实际对象，再查字段缓存；切换 search_path 或重建同名表不会复用旧对象元数据。
     */
    public function getSchemaInfo(string $tableName, bool $force = false): array
    {
        $target = $this->resolveKingbaseMetadataTable($tableName);
        if (null === $target) {
            return ['fields' => [], 'type' => [], 'bind' => [], 'pk' => null, 'autoinc' => null];
        }

        $identity = hash('sha256', serialize([$this->getExpectedKingbaseMode(), array_slice($target, 0, 4), $this->attrCase]));
        $link = $target[4];
        $key = $link . '_' . $identity;

        if (isset($this->info[$key]) && !$force) {
            return $this->info[$key];
        }

        // getCachedSchemaInfo 会在缺失时通过 getFields 读取目录；本次查询无需再次定位。
        $this->kingbaseMetadataLookups[$tableName] = $target;
        try {
            $cacheKey = $this->getSchemaCacheKey('kingbase_metadata_' . $identity);
            $info = $this->getCachedSchemaInfo($cacheKey, $tableName, $force);
        } finally {
            unset($this->kingbaseMetadataLookups[$tableName]);
        }

        $pk = $info['_pk'] ?? null;
        $autoinc = $info['_autoinc'] ?? null;
        unset($info['_pk'], $info['_autoinc']);

        return $this->info[$key] = [
            'fields' => array_keys($info),
            'type' => $info,
            'bind' => array_map(fn ($type) => $this->getFieldBindType($type), $info),
            'pk' => $pk,
            'autoinc' => $autoinc,
        ];
    }
}
