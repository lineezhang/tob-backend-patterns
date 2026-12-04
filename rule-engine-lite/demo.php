<?php
declare(strict_types=1);

use Demo\RuleEngine\ExpressionParser;
use Demo\RuleEngine\RuleEngine;

require __DIR__ . '/src/Exceptions.php';
require __DIR__ . '/src/ExpressionParser.php';
require __DIR__ . '/src/Evaluator.php';
require __DIR__ . '/src/RuleEngine.php';

function line(string $text = ''): void
{
    echo $text, PHP_EOL;
}

line(str_repeat('=', 78));
line('0. 表达式被解析成 AST，而不是交给 eval');
$parser = new ExpressionParser();
$ast    = $parser->parse('amount > 100000 && (supplier.type == "external" || credit_days > 60)');
line(json_encode($ast, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

line();
line(str_repeat('=', 78));
line('1. 注册规则（对应 RuleNode + RuleLibrary）');

$engine = new RuleEngine();

$engine->register('payment_submit', [
    'code'    => 'R001',
    'expr'    => 'amount > 100000 && supplier.type == "external"',
    'message' => '付款金额 {amount} 元超过 10 万，且供应商为外部供应商',
]);

$engine->register('payment_submit', [
    'code'    => 'R002',
    'expr'    => 'credit_days > 60',
    'message' => '账期 {credit_days} 天，超过 60 天上限',
]);

$engine->register('payment_submit', [
    'code'    => 'R003',
    'expr'    => '(amount - paid_amount) / amount > 0.3',
    'message' => '未付款比例过高：合同额 {amount}，已付 {paid_amount}',
]);

// 故意写错的规则：用来验证「单条规则出错不影响其它规则」
$engine->register('payment_submit', [
    'code'    => 'R004',
    'expr'    => 'amount >>> 100',
    'message' => '这条规则的语法是错的',
]);

// 语法正确但字段不存在：属于运行期错误
$engine->register('payment_submit', [
    'code'    => 'R005',
    'expr'    => 'not_exists_field > 1',
    'message' => '这条规则引用了不存在的字段',
]);

line('   已注册 5 条规则（其中 2 条是故意写错的）');

line();
line('2. 配置期预校验 validateAll()：只能发现语法错误');
foreach ($engine->validateAll() as $error) {
    line("   {$error['code']}: {$error['error']}");
}
line('   注意：R005 字段不存在无法在配置期发现 —— 真实系统需要把规则绑定到');
line('   表单字段元数据上，才能做「字段白名单」校验。');

line();
line(str_repeat('=', 78));
line('3. 业务提交时执行规则');

$data = [
    'amount'       => 1200000,
    'paid_amount'  => 600000,
    'credit_days'  => 90,
    'supplier'     => ['type' => 'external', 'name' => '某供应商'],
];

$result = $engine->run('payment_submit', $data, 'BILL-2026-0001');

line('   命中结果：');
foreach ($result['hits'] as $hit) {
    line("     [{$hit['code']}] {$hit['message']}");
}

line('   降级记录（不影响上面命中的规则）：');
foreach ($result['errors'] as $error) {
    line("     [{$error['code']}] {$error['error']}");
}

line();
line('4. 同一条数据重复提交：幂等去重');
$again = $engine->run('payment_submit', $data, 'BILL-2026-0001');
line('   本次命中：' . count($again['hits']) . ' 条');
line('   被幂等跳过：' . implode(', ', $again['skipped']));

line();
line('5. 换一张单据：重新告警');
$other = $engine->run('payment_submit', $data, 'BILL-2026-0002');
line('   本次命中：' . count($other['hits']) . ' 条');

line();
line('6. 条件不满足时不产生噪音');
$ok = $engine->run('payment_submit', [
    'amount'      => 10000,
    'paid_amount' => 10000,
    'credit_days' => 30,
    'supplier'    => ['type' => 'internal'],
], 'BILL-2026-0003');
line('   result=' . $ok['result'] . '，命中 ' . count($ok['hits']) . ' 条');

line();
line(str_repeat('=', 78));
line('结论：');
line('  1) 规则是配置不是代码：改规则不需要发版，但表达式必须是受限语法。');
line('  2) eval 永远不是选项 —— 解析成 AST 后只允许读白名单字段、只允许四则和比较。');
line('  3) 降级 + 幂等 是规则引擎能上生产的前提：前者防止一条坏规则拖垮单据提交，');
line('     后者防止同一条数据反复告警形成风暴。');
