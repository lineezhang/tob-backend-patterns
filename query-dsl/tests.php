<?php
declare(strict_types=1);

use Demo\QueryDsl\ConditionBuilder;

require __DIR__ . '/src/ConditionBuilder.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS  {$name}", PHP_EOL;

        return;
    }
    $failed++;
    echo "FAIL  {$name}", PHP_EOL;
    if ($detail !== '') {
        echo "      {$detail}", PHP_EOL;
    }
}

function expectException(string $name, callable $fn, string $expectedClass): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        check($name . '（抛出 ' . $expectedClass . '）', $e instanceof $expectedClass, '实际抛出 ' . get_class($e) . ': ' . $e->getMessage());

        return;
    }
    check($name . '（抛出 ' . $expectedClass . '）', false, '没有抛出任何异常');
}

$b = new ConditionBuilder('t');

// 1. 空条件兜底
$r = $b->build([]);
check('空条件生成主键兜底', $r['sql'] === 't.id > ?' && $r['params'] === [0], json_encode($r));

// 2. 标量等值
$r = $b->build(['status' => 1]);
check('标量默认等值', $r['sql'] === 'status = ?' && $r['params'] === [1], json_encode($r));

// 3. 比较算子
$r = $b->build(['amount' => ['>=', 100]]);
check('比较算子', $r['sql'] === 'amount >= ?' && $r['params'] === [100], json_encode($r));

// 4. 空集合 IN / NOT IN
$r = $b->build(['id' => ['IN', []]]);
check('空 IN 降级为恒假', $r['sql'] === '1 = 0' && $r['params'] === [], json_encode($r));

$r = $b->build(['id' => ['NOT_IN', []]]);
check('空 NOT IN 降级为恒真', $r['sql'] === '1 = 1' && $r['params'] === [], json_encode($r));

// 5. 非空 IN 占位符数量
$r = $b->build(['id' => ['IN', [1, 2, 3]]]);
check('IN 占位符展开', $r['sql'] === 'id IN (?, ?, ?)' && $r['params'] === [1, 2, 3], json_encode($r));

// 6. BETWEEN 参数个数校验
expectException('BETWEEN 边界不足', function () use ($b) {
    $b->build(['created_at' => ['BETWEEN', ['2026-01-01']]]);
}, \InvalidArgumentException::class);

// 7. OR 分组优先级
$r = $b->build([
    'status'   => 1,
    'OR_WHERE' => [
        ['a' => 2],
        ['b' => 3, 'c' => 4],
    ],
]);
check(
    'OR_WHERE 分组带括号且内部 AND',
    $r['sql'] === 'status = ? AND (a = ? OR (b = ? AND c = ?))' && $r['params'] === [1, 2, 3, 4],
    json_encode($r)
);

// 8. LIKE_ARRAY 必须括起来
$r = $b->build([
    'status' => 1,
    'title'  => ['LIKE_ARRAY', ['付款', '结算']],
]);
check(
    'LIKE_ARRAY 多关键词 AND 成组',
    $r['sql'] === 'status = ? AND (title LIKE ? AND title LIKE ?)',
    $r['sql']
);
check('LIKE_ARRAY 参数原样透传', $r['params'] === [1, '付款', '结算'], json_encode($r['params']));

// 9. FIND_IN_SET 值走绑定
$r = $b->build(['category_ids' => ['FIND_IN_SET', '17']]);
check('FIND_IN_SET 值走占位符', $r['sql'] === 'FIND_IN_SET(?, category_ids)' && $r['params'] === ['17'], json_encode($r));

// 10. JSON_CONTAINS
$r = $b->build(['extra' => ['JSON_CONTAINS', '{"a":1}']]);
check('JSON_CONTAINS', $r['sql'] === 'JSON_CONTAINS(extra, ?)' && $r['params'] === ['{"a":1}'], json_encode($r));

// 11. 注入值只能是参数，不能进 SQL
$evil = '1; DROP TABLE t --';
$r = $b->build(['name' => $evil]);
check('注入值保持为参数', $r['sql'] === 'name = ?' && $r['params'] === [$evil], json_encode($r));

// 12. 非法标识符必须拒绝
expectException('非法字段名被拒绝', function () use ($b) {
    $b->build(['id; DROP TABLE t --' => 1]);
}, \InvalidArgumentException::class);

expectException('非法表名被拒绝', function () {
    new ConditionBuilder('t; DROP');
}, \InvalidArgumentException::class);

// 13. 未知算子必须 fail fast
expectException('未知算子被拒绝', function () use ($b) {
    $b->build(['amount' => ['REGEXP', '.*']]);
}, \InvalidArgumentException::class);

// 14. 逻辑分组结构错误
expectException('空 OR 分组被拒绝', function () use ($b) {
    $b->build(['OR_WHERE' => []]);
}, \InvalidArgumentException::class);

// 15. 调试 SQL 仅回填，不改变参数
$built = $b->build(['name' => "O'Reilly"]);
check('debug SQL 转义单引号', $b->toDebugSql($built) === "name = 'O''Reilly'", $b->toDebugSql($built));

echo str_repeat('-', 60), PHP_EOL;
echo "通过 {$passed} / 失败 {$failed}", PHP_EOL;

exit($failed === 0 ? 0 : 1);
