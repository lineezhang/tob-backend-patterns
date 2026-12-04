<?php
declare(strict_types=1);

namespace Demo\Workflow;

/**
 * 迷你审批流引擎 —— 只保留「模板 / 数据 / 日志」三层，验证核心设计是否成立。
 *
 * 与真实系统的对应关系：
 *   templates[]        -> 流程模板（workflow_tpl）
 *   workflow_data      -> 流程实例（workflow_data）
 *   workflow_log       -> 审批日志（workflow_flow_log，追加写）
 *   listeners          -> 业务回调（审批通过/驳回后通知业务模块）
 *
 * 刻意不做的事（面试时要主动说明边界）：
 *   - 不做 BPMN 并行网关/子流程；
 *   - 不做审批人去重的组织计算（真实系统由单独的「审批人规则」服务负责）；
 *   - 不做多级委托/加签（属于扩展，不属于最小闭环）。
 */
final class WorkflowEngine
{
    /** @var Store */
    private $store;

    /** @var array<string, array> */
    private $templates = [];

    /** @var array<string, callable[]> */
    private $listeners = [];

    public function __construct(Store $store)
    {
        $this->store = $store;
    }

    /**
     * @param array $nodes 形如 [['name'=>'部门经理','verify_type'=>'any','users'=>[101,102]]]
     *                     verify_type: any=任一人通过, all=所有人都通过
     */
    public function registerTemplate(string $label, array $nodes): void
    {
        if ($label === '') {
            throw new WorkflowException('模板标识不能为空');
        }
        if ($nodes === []) {
            throw new WorkflowException("模板 {$label} 至少需要一个审批节点");
        }

        foreach ($nodes as $node) {
            if (!isset($node['name'], $node['verify_type'], $node['users'])) {
                throw new WorkflowException("模板 {$label} 的节点缺少 name/verify_type/users");
            }
            if (!in_array($node['verify_type'], ['any', 'all'], true)) {
                throw new WorkflowException("节点 {$node['name']} 的 verify_type 只能是 any 或 all");
            }
            if (!is_array($node['users']) || $node['users'] === []) {
                throw new WorkflowException("节点 {$node['name']} 至少需要一个审批人");
            }
        }

        $this->templates[$label] = ['label' => $label, 'nodes' => array_values($nodes)];
    }

    /**
     * 注册业务回调。事件：start / node / finish / reject / cancel
     */
    public function on(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    public function start(string $label, string $businessKey, int $createdBy): array
    {
        $this->template($label);

        $row = $this->store->insert('workflow_data', [
            'tpl_label'    => $label,
            'business_key' => $businessKey,
            'status'       => 'running',
            'current_node' => 0,
            'approved'     => [], // node_index => [user_id, ...]
            'created_by'   => $createdBy,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->appendLog((int) $row['id'], 0, $createdBy, 'start', '');
        $this->emit('start', $row);

        return $row;
    }

    public function approve(int $dataId, int $userId, string $comment = '', ?int $expectedVersion = null): array
    {
        $row = $this->mustFind($dataId);

        if ($row['status'] !== 'running') {
            throw new WorkflowException("审批单状态为 {$row['status']}，不可审批");
        }

        $tpl   = $this->template($row['tpl_label']);
        $index = (int) $row['current_node'];
        $node  = $tpl['nodes'][$index];

        if (!in_array($userId, $node['users'], true)) {
            throw new WorkflowException("用户 {$userId} 不是节点「{$node['name']}」的审批人");
        }

        $approved     = $row['approved'];
        $nodeApproved = $approved[$index] ?? [];

        // 幂等保护：重复点击、消息重投都不能把流程推进两次
        if (in_array($userId, $nodeApproved, true)) {
            throw new WorkflowException("用户 {$userId} 已审批过节点「{$node['name']}」");
        }

        $nodeApproved[]   = $userId;
        $approved[$index] = $nodeApproved;

        $this->appendLog($dataId, $index, $userId, 'approve', $comment);

        $nodeDone = $node['verify_type'] === 'any'
            ? true
            : count(array_unique($nodeApproved)) >= count(array_unique($node['users']));

        $nextIndex = $index;
        $status    = 'running';

        if ($nodeDone) {
            if ($index + 1 >= count($tpl['nodes'])) {
                $status = 'approved';
            } else {
                $nextIndex = $index + 1;
            }
        }

        $this->persist($dataId, $expectedVersion ?? (int) $row['version'], [
            'approved'     => $approved,
            'current_node' => $nextIndex,
            'status'       => $status,
        ]);

        $updated = $this->mustFind($dataId);

        if ($nodeDone && $status === 'running') {
            $this->emit('node', $updated);
        }
        if ($status === 'approved') {
            $this->emit('finish', $updated);
        }

        return $updated;
    }

    public function reject(int $dataId, int $userId, string $comment = ''): array
    {
        $row = $this->mustFind($dataId);

        if ($row['status'] !== 'running') {
            throw new WorkflowException("审批单状态为 {$row['status']}，不可驳回");
        }

        $tpl   = $this->template($row['tpl_label']);
        $index = (int) $row['current_node'];
        $node  = $tpl['nodes'][$index];

        if (!in_array($userId, $node['users'], true)) {
            throw new WorkflowException("用户 {$userId} 不是节点「{$node['name']}」的审批人");
        }

        $this->appendLog($dataId, $index, $userId, 'reject', $comment);
        $this->persist($dataId, (int) $row['version'], ['status' => 'rejected']);

        $updated = $this->mustFind($dataId);
        $this->emit('reject', $updated);

        return $updated;
    }

    public function cancel(int $dataId, int $userId, string $comment = ''): array
    {
        $row = $this->mustFind($dataId);

        // 撤销是发起人的特权，不是审批人的
        if ((int) $row['created_by'] !== $userId) {
            throw new WorkflowException('只有发起人可以撤销');
        }
        if ($row['status'] !== 'running') {
            throw new WorkflowException("审批单状态为 {$row['status']}，不可撤销");
        }

        $this->appendLog($dataId, (int) $row['current_node'], $userId, 'cancel', $comment);
        $this->persist($dataId, (int) $row['version'], ['status' => 'canceled']);

        $updated = $this->mustFind($dataId);
        $this->emit('cancel', $updated);

        return $updated;
    }

    /**
     * 待办查询：只扫流程表，不 union 各业务表。
     * 这是「审批与业务解耦」最直接的收益。
     */
    public function todo(int $userId): array
    {
        $result = [];

        foreach ($this->store->all('workflow_data') as $row) {
            if ($row['status'] !== 'running') {
                continue;
            }

            $tpl   = $this->template($row['tpl_label']);
            $index = (int) $row['current_node'];
            $node  = $tpl['nodes'][$index];

            if (!in_array($userId, $node['users'], true)) {
                continue;
            }

            $done = $row['approved'][$index] ?? [];
            if (in_array($userId, $done, true)) {
                continue; // 该节点已由本人处理
            }

            $row['current_node_name'] = $node['name'];
            $result[]                 = $row;
        }

        return $result;
    }

    public function history(int $dataId): array
    {
        $logs = [];
        foreach ($this->store->all('workflow_log') as $log) {
            if ((int) $log['data_id'] === $dataId) {
                $logs[] = $log;
            }
        }

        return $logs;
    }

    private function mustFind(int $dataId): array
    {
        $row = $this->store->find('workflow_data', $dataId);
        if ($row === null) {
            throw new WorkflowException("审批单 {$dataId} 不存在");
        }

        return $row;
    }

    private function template(string $label): array
    {
        if (!isset($this->templates[$label])) {
            throw new WorkflowException("流程模板 {$label} 未注册");
        }

        return $this->templates[$label];
    }

    private function persist(int $dataId, int $expectedVersion, array $patch): void
    {
        if (!$this->store->update('workflow_data', $dataId, $expectedVersion, $patch)) {
            // 乐观锁：并发下宁可让用户重试，也不要覆盖别人的审批
            throw new StaleStateException('数据版本已变化，请刷新后重试');
        }
    }

    private function appendLog(int $dataId, int $nodeIndex, int $userId, string $action, string $comment): void
    {
        $this->store->insert('workflow_log', [
            'data_id'    => $dataId,
            'node_index' => $nodeIndex,
            'user_id'    => $userId,
            'action'     => $action,
            'comment'    => $comment,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function emit(string $event, array $payload): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($payload);
        }
    }
}
