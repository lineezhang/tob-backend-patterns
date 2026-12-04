<?php
declare(strict_types=1);

use Demo\QueryDsl\ConditionBuilder;

require __DIR__ . '/src/ConditionBuilder.php';

$builder = new ConditionBuilder('biz_bill');

$cases = [
    '空条件兜底' => [],

    '普通等值 + 比较' => [
        'status'     => 1,
        'amount'     => ['>', 10000],
        'created_at' => ['BETWEEN', ['2026-01-01', '2026-12-31']],
    ],

    '多关键词模糊搜索（必须括起来）' => [
        'status'   => 1,
        'OR_WHERE' => [
            ['bill_no' => ['LIKE_ARRAY', ['%合同%', '%编号%']]],
            ['title'   => ['LIKE_ARRAY', ['%付款%', '%结算%']]],
        ],
    ],

    '逗号分隔字段匹配（值必须绑定）' => [
        'category_ids' => ['FIND_IN_SET', '17'],
    ],

    'JSON 字段包含' => [
        'extra' => ['JSON_CONTAINS', '{"level":"A"}'],
    ],

    '数组默认当 IN' => [
        'org_id' => [10, 11, 12],
    ],

    '空集合必须显式降级' => [
        'id' => ['IN', []],
    ],

    '恶意字段名会被拒绝' => [
        'id; DROP TABLE biz_bill --' => 1,
    ],
];

foreach ($cases as $name => $conditions) {
    echo str_repeat('=', 78), PHP_EOL;
    echo "【{$name}】", PHP_EOL;

    try {
        $built = $builder->build($conditions);
    } catch (\Throwable $e) {
        echo '  EXCEPTION: ', get_class($e), ' - ', $e->getMessage(), PHP_EOL, PHP_EOL;
        continue;
    }

    echo '  SQL    : ', $built['sql'], PHP_EOL;
    echo '  PARAMS : ', json_encode($built['params'], JSON_UNESCAPED_UNICODE), PHP_EOL;
    // 仅用于人眼检查，线上禁止把 debug SQL 交给数据库执行
    echo '  DEBUG  : ', $builder->toDebugSql($built), PHP_EOL, PHP_EOL;
}

echo str_repeat('=', 78), PHP_EOL;
echo '结论：', PHP_EOL;
echo '  1) 条件数组是「声明」，SQL 是「编译产物」——编译过程可单测，不依赖数据库。', PHP_EOL;
echo '  2) 值全部走占位符，标识符走白名单，两条防线分别对应「数据」和「结构」。', PHP_EOL;
echo '  3) IN () / 空条件 / 多关键词优先级 是这类工具最容易翻车的三个边界。', PHP_EOL;
