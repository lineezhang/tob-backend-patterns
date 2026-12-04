<?php
declare(strict_types=1);

use Demo\Workflow\InMemoryStore;
use Demo\Workflow\WorkflowEngine;
use Demo\Workflow\WorkflowException;

require __DIR__ . '/src/Exceptions.php';
require __DIR__ . '/src/Store.php';
require __DIR__ . '/src/WorkflowEngine.php';

function line(string $text = ''): void
{
    echo $text, PHP_EOL;
}

function showTodo(array $rows): void
{
    if ($rows === []) {
        line('    （无待办）');

        return;
    }
    foreach ($rows as $row) {
        line(sprintf(
            '    单据#%d %s | 状态=%s | 当前节点=%s | 版本=%d',
            $row['id'],
            $row['business_key'],
            $row['status'],
            $row['current_node_name'],
            $row['version']
        ));
    }
}

$store  = new InMemoryStore();
$engine = new WorkflowEngine($store);

$engine->registerTemplate('payment_bill', [
    ['name' => '部门经理', 'verify_type' => 'any', 'users' => [101, 102]],
    ['name' => '财务复核', 'verify_type' => 'all', 'users' => [201, 202]],
    ['name' => '总经理',   'verify_type' => 'any', 'users' => [301]],
]);

// 回调：真实系统里这里是「回写业务单据状态 / 发消息 / 记埋点」
$engine->on('finish', function (array $row) {
    line("    [回调 finish] 单据#{$row['id']} 审批通过，通知业务模块回写状态");
});
$engine->on('reject', function (array $row) {
    line("    [回调 reject] 单据#{$row['id']} 被驳回，退回发起人");
});
$engine->on('node', function (array $row) {
    line("    [回调 node] 单据#{$row['id']} 流转到节点索引 {$row['current_node']}");
});

line(str_repeat('=', 78));
line('1. 发起审批');
$data = $engine->start('payment_bill', 'PAY-2026-0001', 1000);
line("   实例#{$data['id']} status={$data['status']} node={$data['current_node']} version={$data['version']}");

line();
line('2. 待办查询（只扫流程表，不 union 业务表）');
line('   用户101 的待办：');
showTodo($engine->todo(101));
line('   用户201 的待办（流程还没走到财务）：');
showTodo($engine->todo(201));

line();
line('3. 非当前节点审批人尝试审批（应被拒绝）');
try {
    $engine->approve($data['id'], 999, '我不是审批人');
} catch (WorkflowException $e) {
    line('   EXCEPTION: ' . $e->getMessage());
}

line();
line('4. 部门经理节点 verify_type=any，101 通过即流转');
$row = $engine->approve($data['id'], 101, '同意');
line("   status={$row['status']} node={$row['current_node']} version={$row['version']}");

line('   此时 102 的待办：');
showTodo($engine->todo(102));

line();
line('5. 财务复核节点 verify_type=all，必须 201 和 202 都通过');
$row = $engine->approve($data['id'], 201, '财务初审通过');
line("   201 审批后：status={$row['status']} node={$row['current_node']}");

line('   201 重复审批（幂等保护）：');
try {
    $engine->approve($data['id'], 201, '又点了一次');
} catch (WorkflowException $e) {
    line('   EXCEPTION: ' . $e->getMessage());
}

$row = $engine->approve($data['id'], 202, '财务复核通过');
line("   202 审批后：status={$row['status']} node={$row['current_node']}");

line();
line('6. 总经理节点');
$row = $engine->approve($data['id'], 301, '批准');
line("   最终：status={$row['status']}");

line();
line('7. 审批日志（追加写，可追溯）');
foreach ($engine->history($data['id']) as $log) {
    line(sprintf(
        '   #%d node=%d user=%d action=%-7s comment=%s',
        $log['id'],
        $log['node_index'],
        $log['user_id'],
        $log['action'],
        $log['comment'] === '' ? '-' : $log['comment']
    ));
}

line();
line('8. 驳回场景');
$data2 = $engine->start('payment_bill', 'PAY-2026-0002', 1000);
$row2  = $engine->reject($data2['id'], 101, '发票不全');
line("   status={$row2['status']}");

line();
line('9. 撤销场景（只有发起人可以）');
$data3 = $engine->start('payment_bill', 'PAY-2026-0003', 1000);
try {
    $engine->cancel($data3['id'], 101);
} catch (WorkflowException $e) {
    line('   EXCEPTION: ' . $e->getMessage());
}
$row3 = $engine->cancel($data3['id'], 1000, '填错了');
line("   status={$row3['status']}");

line();
line('10. 乐观锁：提交时带上旧版本号，被其他请求改过则失败');
$data4 = $engine->start('payment_bill', 'PAY-2026-0004', 1000);
try {
    $engine->approve($data4['id'], 101, '基于过期页面提交', 999);
} catch (WorkflowException $e) {
    line('   EXCEPTION: ' . get_class($e) . ' - ' . $e->getMessage());
}

line();
line(str_repeat('=', 78));
line('结论：');
line('  1) 审批与业务解耦后，「待我审批」只查一张流程表，新增单据类型零改动。');
line('  2) 幂等（重复审批）+ 乐观锁（并发覆盖）是审批流必须具备的两个保护。');
line('  3) 日志追加写 + 回调事件，让业务能感知流程，而流程不需要认识业务。');
