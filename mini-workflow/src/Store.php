<?php
declare(strict_types=1);

namespace Demo\Workflow;

/**
 * 存储抽象。
 *
 * 面试讲解点：引擎只依赖这个接口，不依赖具体数据库。
 * 真实系统里换成 MySQL / Redis / 分库实现都不需要改引擎；
 * 单测里用内存实现，跑得快且不依赖环境。
 */
interface Store
{
    public function insert(string $collection, array $row): array;

    public function find(string $collection, int $id): ?array;

    /**
     * 带版本号的更新：只有当前版本等于 $expectedVersion 才写入。
     *
     * @return bool 是否写入成功（false = 版本冲突）
     */
    public function update(string $collection, int $id, int $expectedVersion, array $patch): bool;

    public function all(string $collection): array;
}

/**
 * 内存实现，仅用于演示与测试。
 */
final class InMemoryStore implements Store
{
    /** @var array<string, array<int, array>> */
    private $rows = [];

    /** @var array<string, int> */
    private $sequences = [];

    public function insert(string $collection, array $row): array
    {
        $next = ($this->sequences[$collection] ?? 0) + 1;
        $this->sequences[$collection] = $next;

        $row['id']      = $next;
        $row['version'] = 1;

        $this->rows[$collection][$next] = $row;

        return $row;
    }

    public function find(string $collection, int $id): ?array
    {
        return $this->rows[$collection][$id] ?? null;
    }

    public function update(string $collection, int $id, int $expectedVersion, array $patch): bool
    {
        if (!isset($this->rows[$collection][$id])) {
            return false;
        }

        $current = $this->rows[$collection][$id];
        if ((int) $current['version'] !== $expectedVersion) {
            return false;
        }

        $updated            = array_merge($current, $patch);
        $updated['version'] = $expectedVersion + 1;

        $this->rows[$collection][$id] = $updated;

        return true;
    }

    public function all(string $collection): array
    {
        return array_values($this->rows[$collection] ?? []);
    }
}
