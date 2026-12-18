# ThinkORM 4 KingbaseES 访问示例

请先按 [KingbaseES 连接配置指南](KingbaseES连接配置指南.md) 准备运行环境并验证连接。以下示例只使用测试库和示例表。要使用另一种兼容模式，请将连接配置指向已启用所需模式的 KingbaseES 实例；配置不会改变实例本身的模式。普通增删改查仍使用 ThinkORM 原有接口。

## 1. 获取连接并准备示例表

独立使用 ThinkORM：

```php
<?php

require __DIR__ . '/vendor/autoload.php';

$db = new \think\DbManager();
$db->setConfig(require __DIR__ . '/database.php');
$connection = $db->connect('kingbase');
```

在已有 ThinkPHP 应用中，改用以下入口：

```php
use think\facade\Db;

$connection = Db::connect('kingbase');
```

用测试账号在目标库创建示例表。以下例子显式传入普通整数主键，不依赖自增或序列：

```sql
CREATE TABLE kes_demo_user (
    id INTEGER PRIMARY KEY,
    name VARCHAR(64) NOT NULL
);
```

## 2. 新增、查询、更新、删除

```php
$connection->table('kes_demo_user')->insert(['id' => 1, 'name' => '张三']);

$user = $connection->table('kes_demo_user')->where('id', 1)->find();
print_r($user);

$connection->table('kes_demo_user')->where('id', 1)->update(['name' => '李四']);

$users = $connection->table('kes_demo_user')->order('id', 'asc')->page(1, 10)->select();
print_r($users->toArray());

$connection->table('kes_demo_user')->where('id', 1)->delete();
```

批量新增时，传入多条记录：

```php
$connection->table('kes_demo_user')->insertAll([
    ['id' => 2, 'name' => '王五'],
    ['id' => 3, 'name' => '赵六'],
]);
```

如果表使用数据库生成的主键，可用 `insertGetId()` 获取生成值。Oracle 模式使用序列时，在查询构造器上用 `sequence('序列名称')` 指定序列，且插入语句、列默认值或触发器需实际取用该序列；`sequence()` 不负责创建序列，也不会替代数据库生成编号。

## 3. 使用 Model

已有 Model 可以继续使用。下例指定表名，并关闭示例表未定义的自动时间戳字段。独立使用时，先运行第 1 节的 `DbManager` 初始化，并将金仓设为默认连接；应用默认连接不是金仓时，可在对应 Model 上指定连接名称。

```php
class DemoUser extends \think\Model
{
    protected $table = 'kes_demo_user';
    protected $autoWriteTimestamp = false;
}

$user = DemoUser::create(['id' => 4, 'name' => '小周']);
$user->name = '周明';
$user->save();
```

## 4. 执行带参数的 SQL

把 SQL 文本和参数值分开传入，不需要把输入值拼接到 SQL 字符串中：

```php
$rows = $connection->query(
    'SELECT id, name FROM kes_demo_user WHERE id = :id',
    ['id' => [2, PDO::PARAM_INT]]
);

$affected = $connection->execute(
    'UPDATE kes_demo_user SET name = :name WHERE id = :id',
    ['name' => '王小五', 'id' => [2, PDO::PARAM_INT]]
);
```

`query()` 执行 SQL 并返回当前结果集；`execute()` 执行 SQL 并返回 PDO 报告的影响行数，不收集查询结果。

## 5. 事务

在事务回调内使用同一连接。回调正常结束时提交；抛出异常时回滚，并将异常交给调用方处理。

```php
$connection->transaction(function ($conn) {
    $conn->execute(
        'INSERT INTO kes_demo_user (id, name) VALUES (:id, :name)',
        ['id' => [5, PDO::PARAM_INT], 'name' => '陈晨']
    );
    $conn->execute(
        'UPDATE kes_demo_user SET name = :name WHERE id = :id',
        ['name' => '王五', 'id' => [2, PDO::PARAM_INT]]
    );
});
```

## 6. 存储过程与多语句

对于数据库中已创建的无参过程 `PROC_DEMO`，使用连接对象的 `execute()` 提交调用。调用语法由目标模式决定：

| 兼容模式 | 调用语句 |
| --- | --- |
| MySQL | `CALL PROC_DEMO()` |
| Oracle | `BEGIN PROC_DEMO(); END;` |
| SQL Server | `EXEC PROC_DEMO` |

`execute()` 的返回值不是过程内所有写入语句的累计行数。需要读取多组查询结果时，原框架可通过 `getPDOStatement()` 执行 SQL 并取得语句对象，但能否用 `nextRowset()` 切换结果集取决于驱动和数据库，不能将其视为三种模式都可用的接口。

一次提交多条独立 SQL 时，框架将整段 SQL 交给 PDO，不按分号拆分。需要依次完成多条业务写入时，建议在事务中逐条调用 `execute()`。

## 7. 使用注意事项

- Oracle 模式：字段名大小写应与业务模型保持一致。连接设置参见 [README 中的 Oracle 字段名称说明](../README.md#oracle-兼容模式的字段名称)。
- MySQL 模式：如果实例不识别 `utf8mb4_unicode_ci`，且业务不要求该排序规则，可省略 DDL 中的 `COLLATE utf8mb4_unicode_ci`，使用实例默认规则。若业务依赖该规则的比较和排序行为，应先验证替代规则是否符合要求。
- MySQL 模式：如果实例不提供 `CONNECTION_ID()`，可用 `SELECT pg_backend_pid() AS pid` 获取当前数据库连接的会话标识。框架不会自动替换原生 SQL 中的函数。
- SQL Server 模式：迁移包含 `DATETIMEOFFSET` 的表之前，先确认目标实例能否创建该类型的列。如果不支持，应先调整列定义；需要保留时区偏移时，可将日期时间和偏移量分别存储。
