<?php
declare(strict_types=1);

use Demo\DataPerms\DataPermsGuard;
use Demo\DataPerms\PermissionDeniedException;

require __DIR__ . '/src/DataPermsGuard.php';

function line(string $text = ''): void
{
    echo $text, PHP_EOL;
}

function describeScope(array $scope): string
{
    if (!empty($scope['all'])) {
        return 'ALL（全部数据）';
    }

    $parts = [];
    if (!empty($scope['org_ids'])) {
        $parts[] = 'org=' . implode('|', $scope['org_ids']);
    }
    if (!empty($scope['user_ids'])) {
        $parts[] = 'user=' . implode('|', $scope['user_ids']);
    }
    if (!empty($scope['invalid'])) {
        $parts[] = 'invalid=' . implode('|', $scope['invalid']);
    }

    return $parts === [] ? 'NONE' : implode(' & ', $parts);
}

$claims = [
    'user_id'  => 101,
    'org_ids'  => [10, 11],
    'is_admin' => false,
];

$exemptPerms = [900 => true];
$exemptResolver = function (int $permsId) use ($exemptPerms): bool {
    return isset($exemptPerms[$permsId]);
};

$auditRecords = [];
$auditSink = function (array $batch) use (&$auditRecords): void {
    foreach ($batch as $record) {
        $auditRecords[] = $record;
    }
};

function runScenario(string $title, DataPermsGuard $guard, array $clientPerms): void
{
    line("【{$title}】");
    line('   客户端传入 : ' . (($clientPerms === []) ? '(空)' : implode(',', $clientPerms)));

    try {
        $scope = $guard->apply($clientPerms);
        line('   最终范围   : ' . describeScope($scope));
    } catch (PermissionDeniedException $e) {
        line('   被拦截     : ' . $e->getMessage());
    }

    $buffered = count($guard->buffered());
    $flushed  = $guard->flush();
    line("   待落审计   : {$buffered} 条（flush 落库 {$flushed} 条）");
    line();
}

line(str_repeat('=', 78));
line('场景 1：strict 模式，客户端没传 dataPerms');
$guard = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, $exemptResolver, $auditSink);
runScenario('默认拒绝：收紧为本人', $guard, []);

line('场景 2：strict 模式，客户端伪造 all');
runScenario('伪造 all → 直接拦截', $guard, ['all']);

line('场景 3：strict 模式，组织在授权范围内');
runScenario('org:10 合法', $guard, ['org:10']);
runScenario('org:99 越界', $guard, ['org:99']);

line('场景 4：strict 模式，用户范围');
runScenario('user:101 是本人，合法', $guard, ['user:101']);
runScenario('user:999 越界', $guard, ['user:999']);

line(str_repeat('=', 78));
line('场景 5：log 模式（影子模式）—— 只记录，不改变行为');
$logGuard = new DataPermsGuard(DataPermsGuard::MODE_LOG, $claims, $exemptResolver, $auditSink);
runScenario('伪造 all 仍然放行，但留痕', $logGuard, ['all']);
line('   注意：这说明影子模式下数据仍可能越权返回，所以它只能是短期状态。');
line();

line(str_repeat('=', 78));
line('场景 6：off 模式 —— 保留历史行为，用于回滚');
$offGuard = new DataPermsGuard(DataPermsGuard::MODE_OFF, $claims, $exemptResolver, $auditSink);
runScenario('伪造 all 完全放行，且不审计', $offGuard, ['all']);

line(str_repeat('=', 78));
line('场景 7：豁免清单（公共配置 / 跨公司汇总）');
$exemptGuard = (new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, $exemptResolver, $auditSink))->forPerms(900);
runScenario('豁免页面允许 all', $exemptGuard, ['all']);

line(str_repeat('=', 78));
line('场景 8：采样 + 请求内缓冲 + 批量落库');
$sampledGuard = new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, $exemptResolver, $auditSink, 0.0);
runScenario('采样率 0：不产生审计记录', $sampledGuard, ['all']);
$sampledGuard->flush();

$requestGuard = (new DataPermsGuard(DataPermsGuard::MODE_STRICT, $claims, $exemptResolver, $auditSink))->forPerms(100);
for ($i = 0; $i < 3; $i++) {
    try {
        // 一个请求里可能依次经过「列表 / 合计 / 导出」三处鉴权
        $requestGuard->apply(['all']);
    } catch (PermissionDeniedException $e) {
        // 每次违规各产生一条审计
    }
}
line('   单请求内 3 次违规，缓冲 ' . count($requestGuard->buffered()) . ' 条');
line('   flush() 一次批量落库条数：' . $requestGuard->flush());
line('   再次 flush()：' . $requestGuard->flush() . '（已清空，幂等）');

line();
line('审计记录汇总：');
foreach ($auditRecords as $record) {
    line(sprintf(
        '   perms_id=%d mode=%-6s user=%d reason=%s client=%s',
        $record['perms_id'],
        $record['mode'],
        $record['user_id'],
        $record['reason'],
        $record['client']
    ));
}

line();
line(str_repeat('=', 78));
line('结论：');
line('  1) 安全改造不是「加个 if」，而是改变信任模型：前端只表达意图，后端负责收敛。');
line('  2) 三档灰度（off/log/strict）让「会误杀谁」在拦截之前就能被观测到。');
line('  3) 鉴权是最高频路径：身份从令牌取（零查库）、豁免短缓存、审计批量落库。');
