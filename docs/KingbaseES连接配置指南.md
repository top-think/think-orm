# ThinkORM 4 KingbaseES 连接配置指南

金仓连接器已包含在本仓库的 `feat/kingbase` 分支中，无需另外安装适配包。准备好 PDO_KDB 后，在数据库连接配置中指定 `type => 'kingbase'`，即可通过 ThinkORM 原有接口访问金仓。

## 1. 准备 PHP 和 PDO_KDB

使用 PHP 8.0 或更高版本，以及对应的 PDO_KDB 扩展。PDO_KDB 必须与应用实际使用的 PHP 版本、操作系统、CPU 架构和线程安全模式（TS 或 NTS）匹配。本指南以 Linux 为例。

```bash
php -v
php --ini
php -i | grep -E 'Thread Safety|extension_dir'
uname -m
```

从[电科金仓下载中心](https://www.kingbase.com.cn/download.html#drive)获取匹配的驱动包。解压后，按驱动包的安装说明安装对应的客户端动态库（如 `libkci.so.5`），并将 `pdo_kdb.so` 安装到应用所用 PHP 的扩展目录。在 `php --ini` 显示的配置文件或扩展配置目录中启用扩展：

```ini
extension=pdo_kdb.so
```

确认 PDO 已加载，且可用驱动列表包含 `kdb`：

```bash
php --ri pdo_kdb
php -r 'print_r(PDO::getAvailableDrivers());'
```

如果应用通过 PHP-FPM 或 Apache 运行，还需在应用实际使用的 PHP 配置中启用驱动，并重启对应服务。命令行能看到 `kdb` 不代表 Web 进程也已加载该扩展。

## 2. 准备仓库和依赖

如果还没有适配代码，检出本仓库的 `feat/kingbase` 分支；已有适配代码时跳过这一步。

```bash
git clone --branch feat/kingbase https://github.com/Leec0nAn/think-orm-kingbase.git
cd think-orm-kingbase
```

如果仓库的 PHP 依赖尚未准备好，在仓库根目录执行：

```bash
composer install --no-dev
```

该命令准备 ThinkORM 的依赖和 `vendor/autoload.php`，不另外安装金仓适配，也不安装 PDO_KDB。如果依赖已经就绪，直接配置连接。

## 3. 配置连接

独立使用 ThinkORM 时，将以下配置保存为项目根目录下的 `database.php`。在 ThinkPHP 项目中，则把 `connections.kingbase` 合并到应用的 `config/database.php`，保留其他现有连接；只有需要把金仓设为默认连接时，才将 `default` 改为 `kingbase`。

```php
<?php

return [
    'default' => 'kingbase',
    'connections' => [
        'kingbase' => [
            'type'     => 'kingbase',
            'hostname' => getenv('KES_HOST') ?: '127.0.0.1',
            'hostport' => getenv('KES_PORT') ?: '54321',
            'database' => getenv('KES_DATABASE') ?: 'test',
            'username' => getenv('KES_USER') ?: 'app_user',
            'password' => getenv('KES_PASSWORD') ?: '',
        ],
    ],
];
```

`default` 指向 `connections` 中的连接名称；`type` 决定加载哪个连接器类。示例中的主机、端口、库名和账号应改为实际连接参数，口令通过环境变量或应用自己的密钥配置提供，不要提交到仓库。

### 选择兼容模式

| `type` | 对应行为 |
| --- | --- |
| `kingbase` | 读取实例的 `database_mode`，自动选择连接器类 |
| `kingbaseMysql` | 使用 MySQL 兼容模式连接器类 |
| `kingbaseOracle` | 使用 Oracle 兼容模式连接器类 |
| `kingbaseSqlsrv` | 使用 SQL Server 兼容模式连接器类 |

建议先使用 `type => 'kingbase'`。如需在自动识别时校验目标模式，可同时配置 `kingbase_mode => 'mysql'`、`'oracle'` 或 `'sqlserver'`；省略或设为 `'auto'` 时不加这项约束。使用专用连接器也会在建立实际连接时校验服务器模式。上述配置不会切换实例的兼容模式。

### 指定连接串或 Schema

未配置 `dsn` 时，框架使用主机、库名和端口生成 `kdb:` 连接串。需要设置会话选项时，可在连接配置中提供完整的 `dsn`。例如，指定会话优先查找的 Schema：

```php
'dsn' => "kdb:host=<主机>;port=<端口>;dbname=<数据库>;options='-c search_path=<Schema>'",
```

将占位值替换成目标库的连接信息和 Schema 名称。显式连接串仍使用 `kdb:` 前缀，账号和口令由各自的配置项传入。配置中的 `params` 用于传递 PDO 连接选项。只填写 `schema` 不会改变会话的搜索路径；访问某个明确的表时，也可用 `table('app_schema.demo_user')`。

## 4. 验证连接

独立使用 ThinkORM 时，在项目根目录新建 `check-kingbase.php`：

```php
<?php

require __DIR__ . '/vendor/autoload.php';

$db = new \think\DbManager();
$db->setConfig(require __DIR__ . '/database.php');
$connection = $db->connect('kingbase');

$mode = $connection->getKingbaseMode();
$sql = $mode === 'oracle' ? 'SELECT 1 AS connected FROM DUAL' : 'SELECT 1 AS connected';
$rows = $connection->query($sql);

echo '兼容模式：', $mode, PHP_EOL;
print_r($rows);
```

```bash
php check-kingbase.php
```

查询成功时，返回一条结果，值为 `1`。如果是在已初始化的 ThinkPHP 项目中，使用 `\think\facade\Db::connect('kingbase')` 取得连接对象，不需要再创建 `DbManager`。

## 5. 常见问题

| 现象 | 检查方法 |
| --- | --- |
| `could not find driver` | 用应用实际使用的 PHP 检查 `PDO::getAvailableDrivers()` 是否包含 `kdb`。在 Linux 上可用 `ldd` 检查 `pdo_kdb.so` 缺少哪些动态库。 |
| 找不到 `Kingbase` 连接器类 | 确认应用加载的是适配分支，并检查 `type` 的大小写是否与上表一致。 |
| 兼容模式不匹配 | 核对连接地址、端口和库名，再核对 `type` 及可选的 `kingbase_mode`。 |
| 查不到业务表 | 核对连接用户的权限及当前搜索路径，或使用 `schema.table` 明确指定表。Oracle 字段名大小写设置参见仓库 [README](../README.md#oracle-兼容模式的字段名称)。 |

连接成功后，可继续阅读 [KingbaseES 访问示例](KingbaseES访问示例.md)。

## 6. 已有 ThinkORM 4 项目如何接入 KingbaseES

如果项目已通过 Composer 使用 ThinkORM 4，可先将项目的 ThinkORM 依赖切换为金仓适配版，再按第 3 节配置金仓连接。直接使用本适配仓库的读者可跳过本节。切换依赖时，在已有项目的根目录执行：

```bash
composer config repositories.think-orm-kingbase vcs https://github.com/Leec0nAn/think-orm-kingbase.git
composer require 'topthink/think-orm:dev-feat/kingbase'
composer show topthink/think-orm
```

包名仍为 `topthink/think-orm`，安装后确认版本为 `dev-feat/kingbase`。如果项目已有版本约束，先确认与适配分支兼容。分支依赖的写法参见 [Composer VCS 仓库说明](https://getcomposer.org/doc/05-repositories.md#loading-a-package-from-a-vcs-repository)。
