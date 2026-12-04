<?php
declare(strict_types=1);

use Demo\Workflow\InMemoryStore;
use Demo\Workflow\StaleStateException;
use Demo\Workflow\WorkflowEngine;
use Demo\Workflow\WorkflowException;

require __DIR__ . '/src/Exceptions.php';
require __DIR__ . '/src/Store.php';
require __DIR__ . '/src/WorkflowEngine.php';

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

function expectException(string $name, callable $fn, string $expectedClass, string $messagePart = ''): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        $ok = $e instanceof $expectedClass
            && ($messagePart === '' || strpos($e->getMessage(), $messagePart) !== false);
        check($name, $ok, '实际 ' . get_class($e) . ': ' . $e->getMessage());

        return;
    }
    check($name, false, '没有抛出异常');
}

function makeEngine(array &$events = null): WorkflowEngine
{
    $engine = new WorkflowEngine(new InMemoryStore());
    $engine->registerTemplate('payment_bill', [
        ['name' => '部门经理', 'verify_type' => 'any', 'users' => [101, 102]],
        ['name' => '财务复核', 'verify_type' => 'all', 'users' => [201, 202]],
        ['name' => '总经理',   'verify_type' => 'any', 'users' => [301]],
    ]);

    $events = [];
    foreach (['start', 'node', 'finish', 'reject', 'cancel'] as $event) {
        $engine->on($event, function (array $row) use (&$events, $event) {
            $events[] = [$event, (int) $row['id']];
        });
    }

    return $engine;
}

// ---------- 模板校验 ----------

expectException('模板不能没有节点', function () {
    $engine = new WorkflowEngine(new InMemoryStore());
    $engine->registerTemplate('empty', []);
}, WorkflowException::class, '至少需要一个审批节点');

expectException('verify_type 必须合法', function () {
    $engine = new WorkflowEngine(new InMemoryStore());
    $engine->registerTemplate('bad', [['name' => 'X', 'verify_type' => 'some', 'users' => [1]]]);
}, WorkflowException::class, 'any 或 all');

expectException('未注册模板不能发起', function () {
    $engine = new WorkflowEngine(new InMemoryStore());
    $engine->start('not_exists', 'BIZ-1', 1000);
}, WorkflowException::class, '未注册');

// ---------- 发起与待办 ----------

$engine = makeEngine($events);
$data   = $engine->start('payment_bill', 'PAY-0001', 1000);

check('发起后状态为 running', $data['status'] === 'running', json_encode($data));
check('发起后停在第一个节点', (int) $data['current_node'] === 0, json_encode($data));
check('发起后版本为 1', (int) $data['version'] === 1, json_encode($data));

check('101 有待办', count($engine->todo(101)) === 1);
check('102 也有待办（any 节点）', count($engine->todo(102)) === 1);
check('201 暂无待办（流程未到达）', count($engine->todo(201)) === 0);
check('无关用户没有待办', count($engine->todo(999)) === 0);

// ---------- 审批权限与幂等 ----------

expectException('非节点审批人不能审批', function () use ($engine, $data) {
    $engine->approve((int) $data['id'], 999, '越权');
}, WorkflowException::class, '不是节点');

$row = $engine->approve((int) $data['id'], 101, '同意');
check('any 节点：一人通过即流转', (int) $row['current_node'] === 1, json_encode($row));
check('流转后 101 不再有待办', count($engine->todo(101)) === 0);
check('流转后 201 出现待办', count($engine->todo(201)) === 1);
check('node 回调被触发', in_array(['node', (int) $data['id']], $events, true), json_encode($events));

$row = $engine->approve((int) $data['id'], 201, '财务初审');
check('all 节点：一人通过不流转', (int) $row['current_node'] === 1, json_encode($row));

expectException('同一人重复审批被幂等拦截', function () use ($engine, $data) {
    $engine->approve((int) $data['id'], 201, '重复点击');
}, WorkflowException::class, '已审批过');

$row = $engine->approve((int) $data['id'], 202, '财务复核');
check('all 节点：全部通过后流转', (int) $row['current_node'] === 2, json_encode($row));

$row = $engine->approve((int) $data['id'], 301, '批准');
check('最后一个节点通过后状态为 approved', $row['status'] === 'approved', json_encode($row));
check('finish 回调被触发', in_array(['finish', (int) $data['id']], $events, true), json_encode($events));

expectException('已完成单据不能再审批', function () use ($engine, $data) {
    $engine->approve((int) $data['id'], 301, '再来一次');
}, WorkflowException::class, '不可审批');

// ---------- 日志 ----------

$history = $engine->history((int) $data['id']);
check('日志包含 start', $history[0]['action'] === 'start', json_encode($history[0]));
check('日志条数 = 发起1 + 审批4', count($history) === 5, '实际 ' . count($history));
check('日志按追加顺序记录', $history[4]['action'] === 'approve' && (int) $history[4]['user_id'] === 301);

// ---------- 驳回 ----------

$engine2 = makeEngine($events2);
$d2      = $engine2->start('payment_bill', 'PAY-0002', 1000);
$r2      = $engine2->reject((int) $d2['id'], 101, '发票不全');

check('驳回后状态为 rejected', $r2['status'] === 'rejected', json_encode($r2));
check('reject 回调被触发', in_array(['reject', (int) $d2['id']], $events2, true));

expectException('驳回后不可再审批', function () use ($engine2, $d2) {
    $engine2->approve((int) $d2['id'], 102);
}, WorkflowException::class, '不可审批');

// ---------- 撤销 ----------

$engine3 = makeEngine($events3);
$d3      = $engine3->start('payment_bill', 'PAY-0003', 1000);

expectException('非发起人不能撤销', function () use ($engine3, $d3) {
    $engine3->cancel((int) $d3['id'], 101);
}, WorkflowException::class, '只有发起人');

$r3 = $engine3->cancel((int) $d3['id'], 1000, '填错了');
check('发起人撤销成功', $r3['status'] === 'canceled', json_encode($r3));

// ---------- 乐观锁 ----------

$engine4 = makeEngine($events4);
$d4      = $engine4->start('payment_bill', 'PAY-0004', 1000);

expectException('版本号不匹配触发乐观锁', function () use ($engine4, $d4) {
    $engine4->approve((int) $d4['id'], 101, '基于过期页面提交', 999);
}, StaleStateException::class, '版本');

$after = $engine4->todo(101);
check('乐观锁失败后流程未被推进', count($after) === 1 && (int) $after[0]['current_node'] === 0);

echo str_repeat('-', 60), PHP_EOL;
echo "通过 {$passed} / 失败 {$failed}", PHP_EOL;

exit($failed === 0 ? 0 : 1);
