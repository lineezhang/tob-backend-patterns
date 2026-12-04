<?php
declare(strict_types=1);

namespace Demo\RuleEngine;

/**
 * 规则引擎的基础异常。
 */
class RuleEngineException extends \RuntimeException
{
}

/**
 * 表达式词法/语法错误。配置期就应该被捕获，而不是等到业务提交时才炸。
 */
class ParseException extends RuleEngineException
{
}

/**
 * 求值期错误：字段缺失、类型不对、除零等。
 */
class EvaluationException extends RuleEngineException
{
}

class UnknownFieldException extends EvaluationException
{
}

class DivisionByZeroException extends EvaluationException
{
}
