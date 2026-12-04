<?php
declare(strict_types=1);

namespace Demo\DataPerms;

/**
 * 越权请求被拦截时抛出。
 */
class PermissionDeniedException extends \RuntimeException
{
}

/**
 * 数据权限后端收紧。
 *
 * 核心命题：前端传来的 dataPerms 只能当作「展示意图」，不能当作「授权依据」。
 *
 * 两条规则：
 *   A. 默认拒绝：客户端没传 dataPerms => 收紧为「本人」。任何模式下都生效（off 除外）。
 *   B. 越权识别：伪造 all / 组织越界 / 用户越界 => 按模式处理。
 *
 * 三档模式（灰度上线用）：
 *   off    —— 完全信任调用方，保留历史行为，仅用于回滚
 *   log    —— 影子模式：只记录，不改变行为。用来观测「切 strict 会误杀谁」
 *   strict —— 拦截，抛异常
 */
final class DataPermsGuard
{
    public const MODE_OFF    = 'off';
    public const MODE_LOG    = 'log';
    public const MODE_STRICT = 'strict';

    /** @var string */
    private $mode;

    /** @var array */
    private $claims;

    /** @var callable|null */
    private $exemptResolver;

    /** @var callable|null */
    private $auditSink;

    /** @var float */
    private $sampleRate;

    /** @var int */
    private $permsId = 0;

    /** @var array<int, array> */
    private $buffer = [];

    /** @var int */
    private $flushed = 0;

    /**
     * @param array         $claims         登录态声明（真实系统从 JWT 解出，不查库）
     * @param callable|null $exemptResolver fn(int $permsId): bool
     * @param callable|null $auditSink      fn(array $records): void
     */
    public function __construct(
        string $mode,
        array $claims,
        ?callable $exemptResolver = null,
        ?callable $auditSink = null,
        float $sampleRate = 1.0
    ) {
        if (!in_array($mode, [self::MODE_OFF, self::MODE_LOG, self::MODE_STRICT], true)) {
            throw new \InvalidArgumentException("非法的权限模式: {$mode}");
        }
        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \InvalidArgumentException('采样率必须在 0 ~ 1 之间');
        }

        $this->mode           = $mode;
        $this->claims         = $claims;
        $this->exemptResolver = $exemptResolver;
        $this->auditSink      = $auditSink;
        $this->sampleRate     = $sampleRate;
    }

    /**
     * 绑定当前菜单/页面 id。返回克隆对象，避免共享实例上的可变状态
     * （真实实现里用了静态属性，导致单测必须额外提供 reset 钩子）。
     */
    public function forPerms(int $permsId): self
    {
        $clone          = clone $this;
        $clone->permsId = $permsId;
        $clone->buffer  = [];

        return $clone;
    }

    /**
     * @param string[] $clientDataPerms 形如 ['self'] / ['all'] / ['org:10','user:101']
     *
     * @return array{all:bool, org_ids:int[], user_ids:int[], invalid:string[]}
     */
    public function apply(array $clientDataPerms): array
    {
        $scope = $this->normalize($clientDataPerms);

        // off：历史行为，完全信任（只为平滑回滚保留，不应长期开启）
        if ($this->mode === self::MODE_OFF) {
            return $scope;
        }

        // 豁免清单：少数必须全局可见的场景（公共配置、跨公司汇总）
        if ($this->isExempt()) {
            return $scope;
        }

        $violation = $this->detectViolation($scope);
        if ($violation === null) {
            return $scope;
        }

        $this->audit($violation, $clientDataPerms);

        if ($this->mode === self::MODE_STRICT) {
            throw new PermissionDeniedException($violation);
        }

        // log 模式：影子模式，行为不变。
        // 注意这意味着「观测期内数据仍然可能越权返回」，所以它只能是短期状态。
        return $scope;
    }

    public function selfScope(): array
    {
        return ['all' => false, 'org_ids' => [], 'user_ids' => [$this->selfUserId()], 'invalid' => []];
    }

    /**
     * 请求内缓冲 + 一次性批量落库，降低鉴权路径上的写压力。
     */
    public function flush(): int
    {
        $count = count($this->buffer);
        if ($count === 0) {
            return 0;
        }

        if ($this->auditSink !== null) {
            // 真实实现是一条批量 upsert（INSERT ... ON DUPLICATE KEY UPDATE），不是逐条 insert
            ($this->auditSink)($this->buffer);
        }

        $this->buffer  = [];
        $this->flushed += $count;

        return $count;
    }

    public function buffered(): array
    {
        return $this->buffer;
    }

    public function flushedCount(): int
    {
        return $this->flushed;
    }

    /**
     * @param string[] $dataPerms
     */
    private function normalize(array $dataPerms): array
    {
        $scope = ['all' => false, 'org_ids' => [], 'user_ids' => [], 'invalid' => []];

        if ($dataPerms === []) {
            // 规则 A：没传就是「本人」，这是默认拒绝，不是越权
            return $this->selfScope();
        }

        foreach ($dataPerms as $item) {
            if (!is_string($item)) {
                $scope['invalid'][] = (string) json_encode($item);

                continue;
            }

            $item = trim($item);

            if ($item === 'all') {
                $scope['all'] = true;

                continue;
            }
            if ($item === 'self') {
                $scope['user_ids'][] = $this->selfUserId();

                continue;
            }
            if (strpos($item, 'org:') === 0) {
                $scope['org_ids'][] = (int) substr($item, 4);

                continue;
            }
            if (strpos($item, 'user:') === 0) {
                $scope['user_ids'][] = (int) substr($item, 5);

                continue;
            }

            $scope['invalid'][] = $item;
        }

        if ($scope['all']) {
            return ['all' => true, 'org_ids' => [], 'user_ids' => [], 'invalid' => $scope['invalid']];
        }

        $scope['org_ids']  = array_values(array_unique($scope['org_ids']));
        $scope['user_ids'] = array_values(array_unique($scope['user_ids']));

        if ($scope['org_ids'] === [] && $scope['user_ids'] === [] && $scope['invalid'] === []) {
            return $this->selfScope();
        }

        return $scope;
    }

    /**
     * @return string|null 违规原因；null 表示合法
     */
    private function detectViolation(array $scope): ?string
    {
        if ($scope['invalid'] !== []) {
            return '非法的范围标识: ' . implode(',', $scope['invalid']);
        }

        if ($this->isAdmin()) {
            return null;
        }

        if ($scope['all']) {
            return '越权请求全量数据范围(all)';
        }

        $allowedOrgs = $this->claims['org_ids'] ?? [];
        $outsideOrgs = array_diff($scope['org_ids'], $allowedOrgs);
        if ($outsideOrgs !== []) {
            return '组织范围越界: ' . implode(',', $outsideOrgs);
        }

        $outsideUsers = array_diff($scope['user_ids'], [$this->selfUserId()]);
        if ($outsideUsers !== []) {
            return '用户范围越界: ' . implode(',', $outsideUsers);
        }

        return null;
    }

    private function isExempt(): bool
    {
        if ($this->exemptResolver === null) {
            return false;
        }

        // 真实实现带 60s 缓存，避免每次鉴权都查豁免表
        return (bool) ($this->exemptResolver)($this->permsId);
    }

    private function audit(string $reason, array $clientDataPerms): void
    {
        if ($this->sampleRate <= 0.0) {
            return;
        }
        if ($this->sampleRate < 1.0) {
            $draw = mt_rand() / mt_getrandmax();
            if ($draw > $this->sampleRate) {
                return;
            }
        }

        $this->buffer[] = [
            'perms_id' => $this->permsId,
            'mode'     => $this->mode,
            'reason'   => $reason,
            'user_id'  => $this->selfUserId(),
            'client'   => implode(',', array_map('strval', $clientDataPerms)),
            'ts'       => date('Y-m-d H:i:s'),
        ];
    }

    private function isAdmin(): bool
    {
        return !empty($this->claims['is_admin']);
    }

    private function selfUserId(): int
    {
        return (int) ($this->claims['user_id'] ?? 0);
    }
}
