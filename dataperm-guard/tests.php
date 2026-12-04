<?php
declare(strict_types=1);

use Demo\DataPerms\DataPermsGuard;
use Demo\DataPerms\PermissionDeniedException;

require __DIR__ . '/src/DataPermsGuard.php';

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

function sink(array &$records): callable
{
    return function (array $batch) use (&$records): void {
        foreach ($batch as $record) {
            $records[] = $record;
        }
    };
}

$claims = ['user_id' => 101, 'org_ids' => [10, 11], 'is_admin' => false];
$adminClaims = ['user_id' => 1, 'org_ids' => [], 'is_admin' => true];

// ---------- 默认拒绝 ----------

$records = [];
$guard   = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, null, sink($records));
$scope   = $guard->apply([]);

check('未传 dataPerms 收紧为本人', $scope['all'] === false && $scope['user_ids'] === [101], json_encode($scope));
check('默认拒绝不产生审计', count($guard->buffered()) === 0);

// ---------- 越权识别 ----------

expectException('伪造 all 被拦截', function () use ($guard) {
    $guard->apply(['all']);
}, PermissionDeniedException::class, '全量');

expectException('组织越界被拦截', function () use ($guard) {
    $guard->apply(['org:99']);
}, PermissionDeniedException::class, '组织范围越界');

expectException('用户越界被拦截', function () use ($guard) {
    $guard->apply(['user:999']);
}, PermissionDeniedException::class, '用户范围越界');

expectException('非法标识被拦截', function () use ($guard) {
    $guard->apply(['garbage']);
}, PermissionDeniedException::class, '非法');

expectException('非字符串标识被拦截', function () use ($guard) {
    $guard->apply([['all']]);
}, PermissionDeniedException::class, '非法');

// ---------- 合法范围 ----------

$scope = $guard->apply(['org:10']);
check('授权组织放行', $scope['org_ids'] === [10], json_encode($scope));

$scope = $guard->apply(['self']);
check('self 展开为本人 id', $scope['user_ids'] === [101], json_encode($scope));

$scope = $guard->apply(['org:10', 'org:10', 'user:101']);
check('重复范围去重', $scope['org_ids'] === [10] && $scope['user_ids'] === [101], json_encode($scope));

$adminGuard = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $adminClaims);
$scope      = $adminGuard->apply(['all']);
check('管理员允许 all', $scope['all'] === true, json_encode($scope));

// ---------- 三档模式 ----------

$logRecords = [];
$logGuard   = new DataPermsGuard(DataPermsGuard::MODE_LOG, $claims, null, sink($logRecords));
$logScope   = $logGuard->apply(['all']);

check('log 模式不拦截', $logScope['all'] === true, json_encode($logScope));
check('log 模式产生审计', count($logGuard->buffered()) === 1);
$logGuard->flush();
check('log 模式审计落库', count($logRecords) === 1 && $logRecords[0]['mode'] === 'log', json_encode($logRecords));

$offRecords = [];
$offGuard   = new DataPermsGuard(DataPermsGuard::MODE_OFF, $claims, null, sink($offRecords));
$offScope   = $offGuard->apply(['all']);

check('off 模式完全放行', $offScope['all'] === true);
check('off 模式不产生审计', count($offGuard->buffered()) === 0);

// ---------- 豁免 ----------

$exemptGuard = (new DataPermsGuard(
    DataPermsGuard::MODE_STRICT,
    $claims,
    function (int $permsId): bool {
        return $permsId === 900;
    }
))->forPerms(900);

$exemptScope = $exemptGuard->apply(['all']);
check('豁免页面允许多范围', $exemptScope['all'] === true);

$normalGuard = (new DataPermsGuard(
    DataPermsGuard::MODE_STRICT,
    $claims,
    function (int $permsId): bool {
        return $permsId === 900;
    }
))->forPerms(901);

expectException('非豁免页面仍然拦截', function () use ($normalGuard) {
    $normalGuard->apply(['all']);
}, PermissionDeniedException::class);

// ---------- 采样与批量落库 ----------

$sampledRecords = [];
$sampledGuard   = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, null, sink($sampledRecords), 0.0);
try {
    $sampledGuard->apply(['all']);
} catch (PermissionDeniedException $e) {
}
check('采样率 0 不产生审计', count($sampledGuard->buffered()) === 0);

$batchRecords = [];
$batchGuard   = (new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, null, sink($batchRecords)))->forPerms(100);
for ($i = 0; $i < 3; $i++) {
    try {
        $batchGuard->apply(['all']);
    } catch (PermissionDeniedException $e) {
    }
}
check('请求内缓冲 3 条', count($batchGuard->buffered()) === 3);
check('flush 返回落库条数', $batchGuard->flush() === 3);
check('flush 后缓冲清空', count($batchGuard->buffered()) === 0);
check('重复 flush 返回 0', $batchGuard->flush() === 0);
check('审计 sink 收到 3 条', count($batchRecords) === 3);

// ---------- 状态隔离 ----------

$dummy = [];
$base  = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, null, sink($dummy));
try {
    $base->apply(['all']);
} catch (PermissionDeniedException $e) {
}
check('原始实例缓冲 1 条', count($base->buffered()) === 1);

$clone = $base->forPerms(900);
check('克隆实例缓冲独立', count($clone->buffered()) === 0);
check('克隆不影响原实例', count($base->buffered()) === 1);

// ---------- 配置校验 ----------

expectException('非法模式被拒绝', function () use ($claims) {
    new DataPermsGuard('yolo', $claims);
}, \InvalidArgumentException::class, '非法的权限模式');

expectException('非法采样率被拒绝', function () use ($claims) {
    new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, null, null, 1.5);
}, \InvalidArgumentException::class, '采样率');

echo str_repeat('-', 60), PHP_EOL;
echo "通过 {$passed} / 失败 {$failed}", PHP_EOL;

exit($failed === 0 ? 0 : 1);
