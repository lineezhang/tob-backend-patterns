<?php
declare(strict_types=1);

namespace Demo\Workflow;

/**
 * 流程相关的业务异常：状态不对、无权限、重复操作。
 */
class WorkflowException extends \RuntimeException
{
}

/**
 * 乐观锁冲突：读取后到写入前，数据被其他请求改动。
 * 单独成类，便于上层决定「重试」还是「提示用户刷新」。
 */
class StaleStateException extends WorkflowException
{
}
