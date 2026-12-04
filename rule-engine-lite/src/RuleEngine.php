<?php
declare(strict_types=1);

namespace Demo\RuleEngine;

/**
 * 规则引擎最小实现。
 *
 * 与真实系统的对应关系：
 *   register(nodeCode, rule)  -> RuleNode / RuleLibrary / RuleNodeRelation
 *   run(nodeCode, data)       -> RuleEngine::call()
 *   $seen[dataUnique|code]    -> RuleLogData 的去重键（防告警风暴）
 *   $logs                     -> RuleLog / RuleLogData / RuleNoticeLog
 *
 * 三条硬性原则（面试讲解重点）：
 *   1. 单条规则出错不影响其它规则，更不能把异常抛给业务主流程 —— 降级；
 *   2. 同一条数据的同一条规则只告警一次 —— 幂等；
 *   3. 规则表达式只能被"解析"，不能被"执行" —— 没有 eval。
 */
final class RuleEngine
{
    /** @var array<string, array<int, array>> */
    private $rules = [];

    /** @var array<string, array> */
    private $astCache = [];

    /** @var ExpressionParser */
    private $parser;

    /** @var array<string, bool> 幂等去重表 */
    private $seen = [];

    /** @var array<int, array> */
    private $logs = [];

    public function __construct(?ExpressionParser $parser = null)
    {
        $this->parser = $parser ?? new ExpressionParser();
    }

    public function register(string $nodeCode, array $rule): void
    {
        if ($nodeCode === '') {
            throw new RuleEngineException('节点标识不能为空');
        }
        if (!isset($rule['code']) || $rule['code'] === '') {
            throw new RuleEngineException('规则缺少 code');
        }
        if (!isset($rule['expr']) || trim((string) $rule['expr']) === '') {
            throw new RuleEngineException("规则 {$rule['code']} 缺少 expr");
        }

        $this->rules[$nodeCode][] = $rule;
    }

    /**
     * 配置期预校验：把所有规则解析一遍，把错误提前暴露给配置人员。
     * 运行期仍然会再解析一次（有缓存），这是双保险。
     *
     * @return array<int, array{code:string, error:string}>
     */
    public function validateAll(): array
    {
        $errors = [];

        foreach ($this->rules as $nodeCode => $rules) {
            foreach ($rules as $rule) {
                try {
                    $this->parse((string) $rule['expr']);
                } catch (\Throwable $e) {
                    $errors[] = ['code' => $rule['code'], 'error' => $e->getMessage()];
                }
            }
        }

        return $errors;
    }

    /**
     * @param string $dataUnique 业务唯一键（如 单据ID+明细行ID），为空则不做幂等
     */
    public function run(string $nodeCode, array $data, string $dataUnique = ''): array
    {
        $hits    = [];
        $errors  = [];
        $skipped = [];

        foreach ($this->rules[$nodeCode] ?? [] as $rule) {
            $code = (string) $rule['code'];

            try {
                $matched = (bool) Evaluator::evaluate($this->parse((string) $rule['expr']), $data);
            } catch (\Throwable $e) {
                // 降级：记录错误并跳过这条规则，其它规则照常执行
                $errors[] = ['code' => $code, 'error' => $e->getMessage()];
                $this->logs[] = ['level' => 'error', 'code' => $code, 'message' => $e->getMessage()];
                continue;
            }

            if (!$matched) {
                continue;
            }

            if ($dataUnique !== '') {
                $key = $dataUnique . '|' . $code;
                if (isset($this->seen[$key])) {
                    // 同一条数据的同一条规则已经告警过，不重复推送
                    $skipped[] = $code;
                    continue;
                }
                $this->seen[$key] = true;
            }

            $hits[] = [
                'code'    => $code,
                'message' => $this->render((string) ($rule['message'] ?? $code), $data),
            ];

            $this->logs[] = ['level' => 'hit', 'code' => $code];
        }

        return [
            'result'  => $hits === [] ? 0 : 1,
            'hits'    => $hits,
            'errors'  => $errors,
            'skipped' => $skipped,
        ];
    }

    public function logs(): array
    {
        return $this->logs;
    }

    private function parse(string $expression): array
    {
        if (!isset($this->astCache[$expression])) {
            $this->astCache[$expression] = $this->parser->parse($expression);
        }

        return $this->astCache[$expression];
    }

    private function render(string $template, array $data): string
    {
        return (string) preg_replace_callback(
            '/\{([A-Za-z_][A-Za-z0-9_.]*)\}/',
            function (array $matches) use ($data) {
                try {
                    $value = Evaluator::resolveField($data, $matches[1]);
                } catch (\Throwable $e) {
                    return $matches[0]; // 占位符保留原样，避免因为提示语而中断主流程
                }

                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }
                if ($value === null) {
                    return 'null';
                }
                if (is_array($value)) {
                    return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
                }

                return (string) $value;
            },
            $template
        );
    }
}
