<?php
declare(strict_types=1);

namespace Demo\QueryDsl;

use InvalidArgumentException;

/**
 * 把「声明式条件数组」编译成「SQL 片段 + 绑定参数」。
 *
 * 设计目标（面试讲解点）：
 * 1. 只产出 SQL 片段与参数，不执行 —— 便于单测、便于复用在不同 ORM/驱动上；
 * 2. 全部走参数绑定，杜绝字符串拼接注入；
 * 3. 空集合、括号优先级这类"看起来不会发生"的边界必须显式处理；
 * 4. 字段名做白名单校验，因为标识符无法用参数绑定，只能靠校验。
 */
final class ConditionBuilder
{
    /** 以 OR 连接的逻辑分组 */
    private const LOGIC_OR = ['OR', 'OR_WHERE'];

    /** 以 AND 连接的逻辑分组 */
    private const LOGIC_AND = ['AND_WHERE'];

    private const COMPARISON = ['=', '!=', '<>', '>', '>=', '<', '<='];

    private const OPERATORS = [
        '=', '!=', '<>', '>', '>=', '<', '<=',
        'LIKE', 'NOT_LIKE',
        'IN', 'NOT_IN', 'BETWEEN',
        'FIND_IN_SET', 'JSON_CONTAINS',
        'LIKE_ARRAY', 'NOT_LIKE_ARRAY',
        'IS_NULL', 'IS_NOT_NULL',
    ];

    /** @var string */
    private $table;

    /** @var string */
    private $primaryKey;

    public function __construct(string $table, string $primaryKey = 'id')
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
            throw new InvalidArgumentException("非法的表名: {$table}");
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $primaryKey)) {
            throw new InvalidArgumentException("非法的主键名: {$primaryKey}");
        }

        $this->table = $table;
        $this->primaryKey = $primaryKey;
    }

    /**
     * @param array $conditions 声明式条件数组
     *
     * @return array{sql:string, params:array}
     */
    public function build(array $conditions): array
    {
        // 边界 1：空条件不能生成空 WHERE。
        // 加一个恒真但走主键索引的条件，既保证语义明确，也避免全表扫描的写法歧义。
        if ($conditions === []) {
            return [
                'sql'    => $this->column($this->table . '.' . $this->primaryKey) . ' > ?',
                'params' => [0],
            ];
        }

        $parts = [];
        $params = [];
        foreach ($conditions as $key => $value) {
            list($sql, $bound) = $this->compileEntry((string) $key, $value);
            $parts[]  = $sql;
            $params   = array_merge($params, $bound);
        }

        // 顶层条件之间一律 AND，且每一项都自带括号（分组在 compileLogic 中产生）
        return ['sql' => implode(' AND ', $parts), 'params' => $params];
    }

    /**
     * 调试用：把参数回填进 SQL，仅用于打印/日志，禁止用于执行。
     */
    public function toDebugSql(array $built): string
    {
        $sql = $built['sql'];
        foreach ($built['params'] as $param) {
            $pos = strpos($sql, '?');
            if ($pos === false) {
                break;
            }
            if (is_int($param) || is_float($param)) {
                $replacement = (string) $param;
            } elseif ($param === null) {
                $replacement = 'NULL';
            } else {
                $replacement = "'" . str_replace("'", "''", (string) $param) . "'";
            }
            $sql = substr_replace($sql, $replacement, $pos, 1);
        }

        return $sql;
    }

    /**
     * @param mixed $value
     *
     * @return array{0:string, 1:array}
     */
    private function compileEntry(string $key, $value): array
    {
        $upper = strtoupper($key);

        if (in_array($upper, self::LOGIC_OR, true) || in_array($upper, self::LOGIC_AND, true)) {
            return $this->compileLogic($upper, $value);
        }

        return $this->compileField($key, $value);
    }

    /**
     * 处理 OR / OR_WHERE / AND_WHERE 分组。
     * 结构形如：[['a' => 1], ['b' => 2]]，每个子数组内部按 AND 组合。
     *
     * @param mixed $value
     *
     * @return array{0:string, 1:array}
     */
    private function compileLogic(string $key, $value): array
    {
        if (!is_array($value) || $value === []) {
            throw new InvalidArgumentException("逻辑分组 {$key} 需要非空的条件数组");
        }

        $glue   = in_array($key, self::LOGIC_OR, true) ? ' OR ' : ' AND ';
        $parts  = [];
        $params = [];

        foreach ($value as $subConditions) {
            if (!is_array($subConditions) || $subConditions === []) {
                throw new InvalidArgumentException("逻辑分组 {$key} 的子项必须是非空条件数组");
            }

            $subParts = [];
            foreach ($subConditions as $subKey => $subValue) {
                list($sql, $bound) = $this->compileEntry((string) $subKey, $subValue);
                $subParts[] = $sql;
                $params     = array_merge($params, $bound);
            }

            // 单项条件本身可能已经带括号（如 LIKE_ARRAY），避免出现双重括号
            $parts[] = count($subParts) === 1
                ? $subParts[0]
                : '(' . implode(' AND ', $subParts) . ')';
        }

        return ['(' . implode($glue, $parts) . ')', $params];
    }

    /**
     * @param mixed $value
     *
     * @return array{0:string, 1:array}
     */
    private function compileField(string $key, $value): array
    {
        $column = $this->column($key);

        // 标量：默认等值
        if (!is_array($value)) {
            return ["{$column} = ?", [$value]];
        }

        // 边界 2：IN () 是非法 SQL，必须显式降级
        if ($value === []) {
            return ['1 = 0', []];
        }

        // 形如 ['IN', [...]] / ['>', 0]：带算子
        if (count($value) === 2 && is_string($value[0])) {
            $maybeOperator = strtoupper($value[0]);

            if (in_array($maybeOperator, self::OPERATORS, true)) {
                return $this->compileOperator($column, $maybeOperator, $value[1]);
            }

            // 形如全大写 token 的写法一定是想写算子。这里必须 fail fast：
            // 早期实现里未知算子会落进 switch 的默认分支并被静默丢弃，
            // 结果是「列表页看起来加了过滤，实际查了全量」——这类 bug 很难被发现。
            // 代价：全大写的枚举值列表必须显式写成 ['IN', [...]]，不能靠隐式约定。
            if (preg_match('/^[A-Z_]{2,}$/', $value[0]) === 1) {
                throw new InvalidArgumentException("不支持的算子: {$value[0]}");
            }
        }

        // 纯数组且无算子：等价于 IN
        return $this->compileOperator($column, 'IN', $value);
    }

    /**
     * @param mixed $operand
     *
     * @return array{0:string, 1:array}
     */
    private function compileOperator(string $column, string $op, $operand): array
    {
        if (in_array($op, self::COMPARISON, true)) {
            return ["{$column} {$op} ?", [$operand]];
        }

        switch ($op) {
            case 'LIKE':
            case 'NOT_LIKE':
                return ["{$column} {$op} ?", [$operand]];

            case 'IS_NULL':
                return ["{$column} IS NULL", []];

            case 'IS_NOT_NULL':
                return ["{$column} IS NOT NULL", []];

            case 'IN':
            case 'NOT_IN':
                if (!is_array($operand)) {
                    throw new InvalidArgumentException("算子 {$op} 的操作数必须是数组");
                }
                if ($operand === []) {
                    // 空集合：IN 恒假、NOT IN 恒真，语义必须显式写出来
                    return $op === 'IN' ? ['1 = 0', []] : ['1 = 1', []];
                }
                $placeholders = implode(', ', array_fill(0, count($operand), '?'));

                return ["{$column} " . ($op === 'IN' ? 'IN' : 'NOT IN') . " ({$placeholders})", array_values($operand)];

            case 'BETWEEN':
                if (!is_array($operand) || count($operand) !== 2) {
                    throw new InvalidArgumentException('BETWEEN 需要且仅需要两个边界值');
                }

                return ["{$column} BETWEEN ? AND ?", array_values($operand)];

            case 'FIND_IN_SET':
                // 关键：值用占位符绑定，不要用 PDO::quote 拼字符串
                return ["FIND_IN_SET(?, {$column})", [$operand]];

            case 'JSON_CONTAINS':
                return ["JSON_CONTAINS({$column}, ?)", [$operand]];

            case 'LIKE_ARRAY':
            case 'NOT_LIKE_ARRAY':
                if (!is_array($operand) || $operand === []) {
                    throw new InvalidArgumentException("算子 {$op} 需要非空数组");
                }
                $likeText = $op === 'LIKE_ARRAY' ? 'LIKE' : 'NOT LIKE';
                $parts    = [];
                $params   = [];
                foreach ($operand as $keyword) {
                    $parts[]  = "{$column} {$likeText} ?";
                    $params[] = $keyword;
                }

                // 关键：多关键词必须括起来，否则会和外层的 OR 串成错误的优先级
                return ['(' . implode(' AND ', $parts) . ')', $params];
        }

        throw new InvalidArgumentException("不支持的算子: {$op}");
    }

    /**
     * 标识符无法参数绑定，只能做白名单校验。
     */
    private function column(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name)) {
            throw new InvalidArgumentException("非法的字段名: {$name}");
        }

        return $name;
    }
}
