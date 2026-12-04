<?php
declare(strict_types=1);

use Demo\RuleEngine\DivisionByZeroException;
use Demo\RuleEngine\EvaluationException;
use Demo\RuleEngine\Evaluator;
use Demo\RuleEngine\ExpressionParser;
use Demo\RuleEngine\ParseException;
use Demo\RuleEngine\RuleEngine;
use Demo\RuleEngine\RuleEngineException;
use Demo\RuleEngine\UnknownFieldException;

require __DIR__ . '/src/Exceptions.php';
require __DIR__ . '/src/ExpressionParser.php';
require __DIR__ . '/src/Evaluator.php';
require __DIR__ . '/src/RuleEngine.php';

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

function evalExpr(string $expression, array $data = [])
{
    $parser = new ExpressionParser();

    return Evaluator::evaluate($parser->parse($expression), $data);
}

// ---------- 运算与优先级 ----------

check('乘法优先于加法', evalExpr('1 + 2 * 3 == 7') === true);
check('括号改变优先级', evalExpr('(1 + 2) * 3 == 9') === true);
check('除法', evalExpr('10 / 4 > 2') === true);
check('一元负号', evalExpr('-5 < 0') === true);
check('单等号也当等于', evalExpr('1 = 1') === true);

// ---------- 比较 ----------

check('字符串相等', evalExpr('"abc" == "abc"') === true);
check('字符串不等', evalExpr('"abc" != "abd"') === true);
check('数字字符串按数值比较', evalExpr('"100" > "20"') === true);
check('同类型字符串比较', evalExpr('"b" > "a"') === true);
check('null 相等', evalExpr('x == null', ['x' => null]) === true);
check('bool 相等', evalExpr('flag == true', ['flag' => true]) === true);

// ---------- 逻辑 ----------

check('and 关键字', evalExpr('a >= 1 and b <= 2', ['a' => 1, 'b' => 2]) === true);
check('not 关键字', evalExpr('not (a == 1)', ['a' => 2]) === true);
check('or 关键字', evalExpr('a == 1 or b == 2', ['a' => 0, 'b' => 2]) === true);
check('&& 短路', evalExpr('false && missing_field > 1') === false);
check('|| 短路', evalExpr('true || missing_field > 1') === true);

// ---------- 字段解析 ----------

check('普通字段', evalExpr('amount > 100', ['amount' => 101]) === true);
check('嵌套字段', evalExpr('detail.amount > 100', ['detail' => ['amount' => 101]]) === true);
check('三层嵌套', evalExpr('a.b.c == 1', ['a' => ['b' => ['c' => 1]]]) === true);

// ---------- 求值期错误 ----------

expectException('除零被拦截', function () {
    evalExpr('1 / 0');
}, DivisionByZeroException::class, '除数');

expectException('字段不存在', function () {
    evalExpr('missing > 1', ['amount' => 1]);
}, UnknownFieldException::class, '字段不存在');

expectException('字符串参与算术', function () {
    evalExpr('name + 1 > 2', ['name' => 'abc']);
}, EvaluationException::class, '需要数字');

// ---------- 语法/注入防护 ----------

expectException('分号注入被拒绝', function () {
    evalExpr('amount > 1; DROP TABLE t');
}, ParseException::class, '无法识别');

expectException('反引号被拒绝', function () {
    evalExpr('`amount` > 1');
}, ParseException::class, '无法识别');

expectException('变量符号被拒绝', function () {
    evalExpr('$amount > 1');
}, ParseException::class, '无法识别');

expectException('函数调用被拒绝', function () {
    evalExpr('system("ls")');
}, ParseException::class);

expectException('字符串缺少结束引号', function () {
    evalExpr('name == "abc');
}, ParseException::class, '结束引号');

expectException('缺少右括号', function () {
    evalExpr('(1 + 2 > 2');
}, ParseException::class, '右括号');

expectException('表达式意外结束', function () {
    evalExpr('1 +');
}, ParseException::class);

expectException('多余内容', function () {
    evalExpr('1 + 2 3');
}, ParseException::class, '无法解析');

expectException('表达式过长', function () {
    evalExpr(str_repeat('1', 1001));
}, ParseException::class, '过长');

expectException('嵌套过深', function () {
    evalExpr(str_repeat('(', 25) . '1' . str_repeat(')', 25));
}, ParseException::class, '嵌套过深');

// ---------- 引擎 ----------

expectException('规则缺少 code', function () {
    $engine = new RuleEngine();
    $engine->register('node', ['expr' => 'a > 1']);
}, RuleEngineException::class, 'code');

expectException('规则缺少 expr', function () {
    $engine = new RuleEngine();
    $engine->register('node', ['code' => 'R1']);
}, RuleEngineException::class, 'expr');

function buildEngine(): RuleEngine
{
    $engine = new RuleEngine();
    $engine->register('payment_submit', [
        'code'    => 'R001',
        'expr'    => 'amount > 100000 && supplier.type == "external"',
        'message' => '金额 {amount} 超限',
    ]);
    $engine->register('payment_submit', [
        'code'    => 'R002',
        'expr'    => 'credit_days > 60',
        'message' => '账期 {credit_days} 天超限',
    ]);
    $engine->register('payment_submit', [
        'code'    => 'R004',
        'expr'    => 'amount >>> 100',
        'message' => '坏规则',
    ]);
    $engine->register('payment_submit', [
        'code'    => 'R005',
        'expr'    => 'not_exists_field > 1',
        'message' => '字段不存在',
    ]);

    return $engine;
}

$engine = buildEngine();

$validateErrors = $engine->validateAll();
check('配置期只发现语法错误', count($validateErrors) === 1 && $validateErrors[0]['code'] === 'R004', json_encode($validateErrors));

$data = [
    'amount'      => 1200000,
    'credit_days' => 90,
    'supplier'    => ['type' => 'external'],
];

$result = $engine->run('payment_submit', $data, 'BILL-1');

check('命中两条规则', $result['result'] === 1 && count($result['hits']) === 2, json_encode($result));
check('提示语模板被渲染', $result['hits'][0]['message'] === '金额 1200000 超限', $result['hits'][0]['message']);
check('坏规则不影响其它规则', count($result['errors']) === 2, json_encode($result['errors']));
check('语法错误被记录', $result['errors'][0]['code'] === 'R004', json_encode($result['errors'][0]));
check('字段缺失被记录', $result['errors'][1]['code'] === 'R005', json_encode($result['errors'][1]));

$again = $engine->run('payment_submit', $data, 'BILL-1');
check('同一唯一键重复提交被幂等跳过', count($again['hits']) === 0 && count($again['skipped']) === 2, json_encode($again));

$other = $engine->run('payment_submit', $data, 'BILL-2');
check('换唯一键重新命中', count($other['hits']) === 2, json_encode($other));

$noUnique = $engine->run('payment_submit', $data);
$noUniqueAgain = $engine->run('payment_submit', $data);
check('未传唯一键则不做幂等', count($noUnique['hits']) === 2 && count($noUniqueAgain['hits']) === 2);

$clean = $engine->run('payment_submit', [
    'amount'      => 1000,
    'credit_days' => 30,
    'supplier'    => ['type' => 'internal'],
], 'BILL-3');
check('条件不满足时 result=0', $clean['result'] === 0 && $clean['hits'] === [], json_encode($clean));

$unknownNode = $engine->run('not_registered', $data);
check('未注册节点返回空结果', $unknownNode['result'] === 0 && $unknownNode['hits'] === []);

echo str_repeat('-', 60), PHP_EOL;
echo "通过 {$passed} / 失败 {$failed}", PHP_EOL;

exit($failed === 0 ? 0 : 1);
