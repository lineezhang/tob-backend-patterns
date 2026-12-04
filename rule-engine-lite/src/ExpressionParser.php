<?php
declare(strict_types=1);

namespace Demo\RuleEngine;

/**
 * 表达式解析器：把业务配置的字符串解析成 AST。
 *
 * 为什么不用 eval()：
 *   eval 会把「配置」变成「代码」，业务方（或任何能改配置的人）就获得了执行任意 PHP 的能力。
 *   规则引擎的输入必须被当成数据处理，只能识别有限语法、有限字段。
 *
 * 支持的语法（刻意很小）：
 *   字面量  : 123 / 1.5 / "abc" / true / false / null
 *   字段    : amount / detail.amount（点号取嵌套）
 *   运算    : + - * /  以及一元负号
 *   比较    : > >= < <= == = !=
 *   逻辑    : && || !   以及 and / or / not
 *   分组    : ( )
 *
 * 不支持函数调用、变量、赋值、分号、反引号 —— 这些都会被词法分析直接拒绝。
 */
final class ExpressionParser
{
    private const MAX_LENGTH = 1000;

    // 递归下降每层括号会消耗约 7 个 PHP 调用栈帧，
    // 上限必须显著低于 xdebug.max_nesting_level(默认 256)，否则恶意配置会先把栈打爆。
    private const MAX_DEPTH  = 20;

    /** @var array<int, array> */
    private $tokens = [];

    /** @var int */
    private $pos = 0;

    /** @var int */
    private $depth = 0;

    public function parse(string $source): array
    {
        if (trim($source) === '') {
            throw new ParseException('表达式为空');
        }
        if (strlen($source) > self::MAX_LENGTH) {
            throw new ParseException('表达式过长（上限 ' . self::MAX_LENGTH . ' 字节）');
        }

        $this->tokens = $this->tokenize($source);
        $this->pos    = 0;
        $this->depth  = 0;

        $ast = $this->parseOr();

        if ($this->pos !== count($this->tokens)) {
            $token = $this->tokens[$this->pos];
            throw new ParseException('表达式存在无法解析的内容: ' . $token['value']);
        }

        return $ast;
    }

    /**
     * @return array<int, array{type:string, value:mixed}>
     */
    private function tokenize(string $source): array
    {
        $tokens = [];
        $length = strlen($source);
        $i      = 0;

        while ($i < $length) {
            $char = $source[$i];

            if (ctype_space($char)) {
                $i++;
                continue;
            }

            // 数字
            if (ctype_digit($char) || ($char === '.' && $i + 1 < $length && ctype_digit($source[$i + 1]))) {
                $start = $i;
                $dots  = 0;
                while ($i < $length && (ctype_digit($source[$i]) || $source[$i] === '.')) {
                    if ($source[$i] === '.') {
                        $dots++;
                    }
                    $i++;
                }
                if ($dots > 1) {
                    throw new ParseException('非法数字: ' . substr($source, $start, $i - $start));
                }
                $raw      = substr($source, $start, $i - $start);
                $tokens[] = [
                    'type'  => 'number',
                    'value' => $dots === 0 ? (int) $raw : (float) $raw,
                ];
                continue;
            }

            // 字符串
            if ($char === '"' || $char === "'") {
                $quote    = $char;
                $buffer   = '';
                $closed   = false;
                $i++;

                while ($i < $length) {
                    $current = $source[$i];

                    if ($current === '\\' && $i + 1 < $length) {
                        $escaped = $source[$i + 1];
                        $map     = [
                            'n'  => "\n",
                            't'  => "\t",
                            'r'  => "\r",
                            '\\' => '\\',
                            '"'  => '"',
                            "'"  => "'",
                        ];
                        $buffer .= $map[$escaped] ?? $escaped;
                        $i      += 2;
                        continue;
                    }

                    if ($current === $quote) {
                        $closed = true;
                        $i++;
                        break;
                    }

                    $buffer .= $current;
                    $i++;
                }

                if (!$closed) {
                    throw new ParseException('字符串缺少结束引号');
                }

                $tokens[] = ['type' => 'string', 'value' => $buffer];
                continue;
            }

            // 标识符 / 关键字 / 字段路径
            if (ctype_alpha($char) || $char === '_') {
                $start = $i;
                while ($i < $length && (ctype_alnum($source[$i]) || $source[$i] === '_' || $source[$i] === '.')) {
                    $i++;
                }
                $raw = substr($source, $start, $i - $start);

                // 字段路径只允许 a / a.b / a.b.c，杜绝任何拼接进 SQL/代码的可能
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $raw)) {
                    throw new ParseException('非法的字段或标识符: ' . $raw);
                }

                $lower = strtolower($raw);
                if (in_array($lower, ['and', 'or', 'not', 'true', 'false', 'null'], true)) {
                    $tokens[] = ['type' => 'keyword', 'value' => $lower];
                } else {
                    $tokens[] = ['type' => 'ident', 'value' => $raw];
                }
                continue;
            }

            // 双字符运算符必须先于单字符判断
            $two = substr($source, $i, 2);
            if (in_array($two, ['>=', '<=', '==', '!=', '&&', '||'], true)) {
                $tokens[] = ['type' => 'op', 'value' => $two];
                $i       += 2;
                continue;
            }

            if (in_array($char, ['>', '<', '=', '!', '+', '-', '*', '/'], true)) {
                $tokens[] = ['type' => 'op', 'value' => $char];
                $i++;
                continue;
            }

            if ($char === '(') {
                $tokens[] = ['type' => 'lparen', 'value' => '('];
                $i++;
                continue;
            }

            if ($char === ')') {
                $tokens[] = ['type' => 'rparen', 'value' => ')'];
                $i++;
                continue;
            }

            // 分号、反引号、$ 等一律拒绝
            throw new ParseException('无法识别的字符: ' . $char);
        }

        if ($tokens === []) {
            throw new ParseException('表达式为空');
        }

        return $tokens;
    }

    private function parseOr(): array
    {
        $left = $this->parseAnd();

        while ($this->matchLogical(['or', '||'])) {
            $right = $this->parseAnd();
            $left  = ['type' => 'binary', 'op' => '||', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    private function parseAnd(): array
    {
        $left = $this->parseNot();

        while ($this->matchLogical(['and', '&&'])) {
            $right = $this->parseNot();
            $left  = ['type' => 'binary', 'op' => '&&', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    private function parseNot(): array
    {
        if ($this->matchLogical(['not', '!'])) {
            $this->enter();
            $operand = $this->parseNot();
            $this->leave();

            return ['type' => 'unary', 'op' => '!', 'operand' => $operand];
        }

        return $this->parseComparison();
    }

    private function parseComparison(): array
    {
        $left = $this->parseAdditive();

        foreach (['>=', '<=', '==', '!=', '>', '<', '='] as $operator) {
            if ($this->matchOperator($operator)) {
                $right = $this->parseAdditive();

                return ['type' => 'binary', 'op' => $operator, 'left' => $left, 'right' => $right];
            }
        }

        return $left;
    }

    private function parseAdditive(): array
    {
        $left = $this->parseMultiplicative();

        while (true) {
            if ($this->matchOperator('+')) {
                $left = ['type' => 'binary', 'op' => '+', 'left' => $left, 'right' => $this->parseMultiplicative()];
                continue;
            }
            if ($this->matchOperator('-')) {
                $left = ['type' => 'binary', 'op' => '-', 'left' => $left, 'right' => $this->parseMultiplicative()];
                continue;
            }
            break;
        }

        return $left;
    }

    private function parseMultiplicative(): array
    {
        $left = $this->parsePrimary();

        while (true) {
            if ($this->matchOperator('*')) {
                $left = ['type' => 'binary', 'op' => '*', 'left' => $left, 'right' => $this->parsePrimary()];
                continue;
            }
            if ($this->matchOperator('/')) {
                $left = ['type' => 'binary', 'op' => '/', 'left' => $left, 'right' => $this->parsePrimary()];
                continue;
            }
            break;
        }

        return $left;
    }

    private function parsePrimary(): array
    {
        $token = $this->peek();
        if ($token === null) {
            throw new ParseException('表达式意外结束');
        }

        if ($token['type'] === 'number' || $token['type'] === 'string') {
            $this->pos++;

            return ['type' => 'literal', 'value' => $token['value']];
        }

        if ($token['type'] === 'keyword') {
            $this->pos++;

            if ($token['value'] === 'true') {
                return ['type' => 'literal', 'value' => true];
            }
            if ($token['value'] === 'false') {
                return ['type' => 'literal', 'value' => false];
            }
            if ($token['value'] === 'null') {
                return ['type' => 'literal', 'value' => null];
            }

            throw new ParseException('关键字 ' . $token['value'] . ' 不能单独作为值');
        }

        if ($token['type'] === 'ident') {
            $this->pos++;

            return ['type' => 'field', 'path' => $token['value']];
        }

        if ($token['type'] === 'lparen') {
            $this->pos++;
            $this->enter();
            $expression = $this->parseOr();
            $this->leave();

            if (!$this->matchType('rparen')) {
                throw new ParseException('缺少右括号');
            }

            return $expression;
        }

        if ($token['type'] === 'op' && ($token['value'] === '-' || $token['value'] === '+')) {
            $this->pos++;
            $operand = $this->parsePrimary();

            return $token['value'] === '-'
                ? ['type' => 'unary', 'op' => '-', 'operand' => $operand]
                : $operand;
        }

        throw new ParseException('无法解析的标记: ' . $token['value']);
    }

    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function matchOperator(string $operator): bool
    {
        $token = $this->peek();
        if ($token !== null && $token['type'] === 'op' && $token['value'] === $operator) {
            $this->pos++;

            return true;
        }

        return false;
    }

    /**
     * @param string[] $values
     */
    private function matchLogical(array $values): bool
    {
        $token = $this->peek();
        if ($token === null) {
            return false;
        }
        if (($token['type'] === 'keyword' || $token['type'] === 'op')
            && in_array($token['value'], $values, true)
        ) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function matchType(string $type): bool
    {
        $token = $this->peek();
        if ($token !== null && $token['type'] === $type) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function enter(): void
    {
        $this->depth++;
        if ($this->depth > self::MAX_DEPTH) {
            throw new ParseException('表达式嵌套过深（上限 ' . self::MAX_DEPTH . ' 层）');
        }
    }

    private function leave(): void
    {
        $this->depth--;
    }
}
