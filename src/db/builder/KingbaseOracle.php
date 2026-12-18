<?php

// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006~2025 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
declare(strict_types=1);

namespace think\db\builder;

use think\db\BaseQuery as Query;
use think\db\Connection;
use think\db\exception\DbException;

/**
 * KingbaseES Oracle 兼容模式 SQL 构造器。
 */
class KingbaseOracle extends Oracle
{
    /**
     * 使用 VALUES 语法构造多行 INSERT。
     *
     * PDO_KDB 无法在父 Oracle Builder 的 UNION ALL SELECT 批量写法中稳定推断
     * BLOB 等目标列的占位符类型。以首行解析后的字段为准，后续行按字段名对齐。
     */
    public function insertAll(Query $query, array $dataSet): string
    {
        if (!$dataSet) {
            return '';
        }

        $options = $query->getOptions();
        $bind = $query->getFieldsBindType();

        if (empty($options['field']) || '*' == $options['field']) {
            $allowFields = array_keys($bind);
        } else {
            $allowFields = $options['field'];
        }

        // Issue #6：[防御性增强] Oracle 模式下 insertAll() 用首行定列名却按各行键序拼接 VALUES，
        // 行间键序不同时会静默错列写入。
        // 按首行字段顺序取值，字段不一致时拒绝写入。
        $values = [];
        $firstRow = null;
        $rowNumber = 0;
        $originalBind = $query->getBind(false);

        try {
            foreach ($dataSet as $data) {
                ++$rowNumber;
                $data = $this->parseData($query, $data, $allowFields, $bind);

                if (null === $firstRow) {
                    if (!$data) {
                        throw new DbException('Kingbase Oracle batch insert row 1 has no writable fields');
                    }
                    $firstRow = $data;
                }

                if (count($data) !== count($firstRow) || array_diff_key($firstRow, $data)) {
                    throw new DbException('Kingbase Oracle batch insert row ' . $rowNumber
                        . ' must have the same writable fields as the first row');
                }

                $row = [];
                foreach ($firstRow as $field => $unused) {
                    $row[] = $data[$field];
                }
                $values[] = '( ' . implode(',', $row) . ' )';
            }
        } catch (\Throwable $e) {
            $query->getBind();
            $query->bind($originalBind);

            throw $e;
        }

        $fields = [];
        foreach (array_keys($firstRow) as $field) {
            $fields[] = $this->parseKey($query, $field);
        }

        return str_replace(
            ['%INSERT%', '%TABLE%', '%EXTRA%', '%FIELD%', '%DATA%', '%COMMENT%'],
            [
                !empty($options['replace']) ? 'REPLACE' : 'INSERT',
                $this->parseTable($query, $options['table']),
                $this->parseExtra($query, $options['extra']),
                implode(' , ', $fields),
                'VALUES ' . implode(' , ', $values),
                $this->parseComment($query, $options['comment']),
            ],
            $this->insertAllSql
        );
    }

    /** 使用 VALUES 语法构造固定字段批量 INSERT。 */
    public function insertAllByKeys(Query $query, array $keys, array $datas): string
    {
        $options = $query->getOptions();
        $bind = $query->getFieldsBindType();
        $fields = [];
        $values = [];

        foreach ($keys as $field) {
            $fields[] = $this->parseKey($query, $field);
        }

        foreach ($datas as $data) {
            foreach ($data as $key => &$val) {
                $field = $keys[$key];

                if (!$query->isAutoBind()) {
                    $val = Connection::PARAM_STR == $bind[$field] ? '\'' . $val . '\'' : $val;
                } else {
                    $val = $this->parseDataBind($query, $field, $val, $bind);
                }
            }

            $values[] = '( ' . implode(',', $data) . ' )';
        }

        return str_replace(
            ['%INSERT%', '%TABLE%', '%EXTRA%', '%FIELD%', '%DATA%', '%COMMENT%'],
            [
                !empty($options['replace']) ? 'REPLACE' : 'INSERT',
                $this->parseTable($query, $options['table']),
                $this->parseExtra($query, $options['extra']),
                implode(' , ', $fields),
                'VALUES ' . implode(' , ', $values),
                $this->parseComment($query, $options['comment']),
            ],
            $this->insertAllSql
        );
    }
}
