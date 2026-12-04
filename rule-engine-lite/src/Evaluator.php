<?php
declare(strict_types=1);

namespace Demo\RuleEngine;

/**
 * AST 求值器。
 *
 * 安全边界：
 *   - 只能读传入的 $data，不能读全局变量、常量、文件、类；
 *   - 没有函数调用节点，因此不存在 "调用任意函数" 的入口；
 *   - 字段缺失一律抛异常，由引擎降级处理，不做静默默认值。
 */
final class Evaluator
{
    /**
     * @param mixed $data
     *
     * @return mixed
     */
    public static function evaluate(array $ast, array $data)
    {
        switch ($ast['type']) {
            case 'literal':
                return $ast['value'];

            case 'field':
                return self::resolveField($data, $ast['path']);

            case 'unary':
                if ($ast['op'] === '!') {
                    return !self::truthy(self::evaluate($ast['operand'], $data));
                }

                return -1 * self::numeric(self::evaluate($ast['operand'], $data), '一元负号');

            case 'binary':
                return self::binary($ast['op'], $ast['left'], $ast['right'], $data);
        }

        throw new EvaluationException('未知的语法树节点类型: ' . $ast['type']);
    }

    /**
     * 供消息模板 {field} 取值使用。
     *
     * @return mixed
     */
    public static function resolveField(array $data, string $path)
    {
        $cursor = $data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                throw new UnknownFieldException("字段不存在: {$path}");
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * @param mixed $left
     * @param mixed $right
     *
     * @return mixed
     */
    private static function binary(string $operator, array $leftAst, array $rightAst, array $data)
    {
        // 短路求值：右侧不一定会被计算（避免无意义的异常）
        if ($operator === '&&') {
            return self::truthy(self::evaluate($leftAst, $data))
                && self::truthy(self::evaluate($rightAst, $data));
        }
        if ($operator === '||') {
            return self::truthy(self::evaluate($leftAst, $data))
                || self::truthy(self::evaluate($rightAst, $data));
        }

        $left  = self::evaluate($leftAst, $data);
        $right = self::evaluate($rightAst, $data);

        switch ($operator) {
            case '>':
            case '>=':
            case '<':
            case '<=':
                return self::compare($left, $right, $operator);

            case '==':
            case '=':
                return self::looseEquals($left, $right);

            case '!=':
                return !self::looseEquals($left, $right);

            case '+':
                return self::numeric($left, '+') + self::numeric($right, '+');

            case '-':
                return self::numeric($left, '-') - self::numeric($right, '-');

            case '*':
                return self::numeric($left, '*') * self::numeric($right, '*');

            case '/':
                $divisor = self::numeric($right, '/');
                if ((float) $divisor === 0.0) {
                    throw new DivisionByZeroException('除数不能为零');
                }

                return self::numeric($left, '/') / $divisor;
        }

        throw new EvaluationException("未知运算符: {$operator}");
    }

    /**
     * @param mixed $value
     */
    private static function truthy($value): bool
    {
        return (bool) $value;
    }

    /**
     * @param mixed $value
     *
     * @return float|int
     */
    private static function numeric($value, string $operator)
    {
        if (!is_numeric($value)) {
            throw new EvaluationException(
                "运算符 {$operator} 需要数字，实际为 " . gettype($value) . '（' . self::stringify($value) . '）'
            );
        }

        return $value + 0;
    }

    /**
     * 数字按数值比较，其它按字符串比较。
     *
     * @param mixed $left
     * @param mixed $right
     */
    private static function compare($left, $right, string $operator): bool
    {
        if (is_numeric($left) && is_numeric($right)) {
            $a = (float) $left;
            $b = (float) $right;
        } else {
            $a = self::stringify($left);
            $b = self::stringify($right);
        }

        switch ($operator) {
            case '>':
                return $a > $b;
            case '>=':
                return $a >= $b;
            case '<':
                return $a < $b;
            case '<=':
                return $a <= $b;
        }

        throw new EvaluationException("未知比较运算符: {$operator}");
    }

    /**
     * @param mixed $left
     * @param mixed $right
     */
    private static function looseEquals($left, $right): bool
    {
        if ($left === null && $right === null) {
            return true;
        }
        if ($left === null || $right === null) {
            return false;
        }
        if (is_bool($left) || is_bool($right)) {
            return (bool) $left === (bool) $right;
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left === (float) $right;
        }

        return self::stringify($left) === self::stringify($right);
    }

    /**
     * @param mixed $value
     */
    private static function stringify($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}
